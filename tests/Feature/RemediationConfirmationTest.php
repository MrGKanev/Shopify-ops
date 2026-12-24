<?php

namespace Tests\Feature;

use App\Application\Operations\RaiseOperationalIssue;
use App\Application\Orders\BuildRemediationPlan;
use App\Application\Orders\ExecuteRemediation;
use App\Domain\Orders\RemediationUnavailable;
use App\Jobs\ExecuteOrderRemediation;
use App\Models\OperationalIssue;
use App\Models\RemediationRun;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ShipStationFixtures;
use Tests\TestCase;

class RemediationConfirmationTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @param list<array<string, mixed>> $steps */
    private function approvedRun(array $steps, array $attributes = []): RemediationRun
    {
        $plan = ['fingerprint' => 'approved', 'options' => [], 'steps' => $steps];
        $plans = Mockery::mock(BuildRemediationPlan::class);
        $plans->shouldReceive('preview')->andReturn($plan);
        $this->app->instance(BuildRemediationPlan::class, $plans);
        [$operator, $store] = $this->userWithStore(true);

        return RemediationRun::factory()->for($store)->for($operator, 'user')->create($attributes + ['status' => 'queued', 'plan' => $plan]);
    }

    /** @return array<string, array{array<string, mixed>, string, array<string, mixed>}> */
    public static function unconfirmedWrites(): array
    {
        return [
            'hold not applied' => [['type' => 'ss_hold', 'order_id' => 7, 'hold_until' => '2026-11-01'], 'holdOrder', ['orderStatus' => 'awaiting_shipment']],
            'release not applied' => [['type' => 'ss_restore', 'order_id' => 7], 'restoreOrder', ['orderStatus' => 'on_hold']],
            'tag not applied' => [['type' => 'ss_tag', 'order_id' => 7, 'tag_id' => 3], 'addOrderTag', ['tagIds' => [9]]],
        ];
    }

    /**
     * @param  array<string, mixed>  $step
     * @param  array<string, mixed>  $readBack
     */
    #[DataProvider('unconfirmedWrites')]
    public function test_a_write_the_read_back_does_not_confirm_stops_the_remaining_steps(array $step, string $write, array $readBack): void
    {
        $run = $this->approvedRun([$step, ['type' => 'ss_refresh', 'store_id' => 42]]);
        $client = ShipStationFixtures::bindClient();
        $client->shouldReceive($write)->once();
        $client->shouldReceive('getOrder')->once()->andReturn($readBack);
        $client->shouldNotReceive('refreshStore');

        try {
            app(ExecuteRemediation::class)->handle($run);
            $this->fail('An unconfirmed write was accepted.');
        } catch (RemediationUnavailable) {
            $this->assertSame(0, (int) $run->fresh()->completed_steps);
        }
    }

    public function test_an_update_answered_with_another_order_is_not_accepted(): void
    {
        $run = $this->approvedRun([['type' => 'ss_update', 'payload' => ['orderId' => 7, 'orderKey' => 'k', 'orderStatus' => 'awaiting_shipment']]]);
        $client = ShipStationFixtures::bindClient();
        $client->shouldReceive('updateOrder')->once()->andReturn(['orderId' => 8]);
        $client->shouldNotReceive('getOrder');

        $this->expectException(RemediationUnavailable::class);

        app(ExecuteRemediation::class)->handle($run);
    }

    public function test_an_expired_approval_writes_nothing(): void
    {
        $run = $this->approvedRun([['type' => 'ss_refresh', 'store_id' => 42]], ['expires_at' => now()->subSecond()]);
        ShipStationFixtures::bindClient()->shouldNotReceive('refreshStore');

        $this->expectException(RemediationUnavailable::class);

        app(ExecuteRemediation::class)->handle($run);
    }

    public function test_a_failed_run_is_not_written_again_when_the_job_is_redelivered(): void
    {
        $run = $this->approvedRun([['type' => 'ss_hold', 'order_id' => 7, 'hold_until' => '2026-11-01']]);
        $client = ShipStationFixtures::bindClient();
        $client->shouldReceive('holdOrder')->once();
        $client->shouldReceive('getOrder')->once()->andReturn(['orderStatus' => 'awaiting_shipment']);

        app()->call([new ExecuteOrderRemediation($run->id), 'handle']);
        app()->call([new ExecuteOrderRemediation($run->id), 'handle']);

        $this->assertSame('failed', $run->fresh()->status);
    }

    public function test_a_created_missing_order_is_recorded_as_pushed_and_resolves_its_audit_issue(): void
    {
        $payload = $this->shipStationPayload();
        $run = $this->approvedRun([['type' => 'ss_create', 'payload' => $payload]], ['action' => 'push_missing', 'shopify_id' => '555']);
        $issue = OperationalIssue::factory()->for($run->store)->create(['fingerprint' => RaiseOperationalIssue::fingerprint('run_audit', '1001')]);
        $client = ShipStationFixtures::bindClient();
        $client->shouldReceive('updateOrder')->once()->with($payload)->andReturn(['orderId' => 901]);
        $client->shouldReceive('getOrder')->once()->with(901)->andReturn([...$payload, 'orderId' => 901]);

        app(ExecuteRemediation::class)->handle($run);

        $this->assertSame(1, $run->fresh()->completed_steps);
        $push = $run->store->pushLogs()->sole();
        $this->assertSame(['1001', '555', 901, 'success'], [$push->order_number, $push->shopify_id, (int) $push->shipstation_order_id, $push->status]);
        $this->assertNotNull($push->payload_hash);
        $this->assertSame('resolved', $issue->fresh()->status->value);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function unconfirmedUpdates(): array
    {
        return [
            'status changed' => [['orderStatus' => 'shipped']],
            'order key changed' => [['orderKey' => 'another-order']],
            'address not saved' => [['shipTo' => ['name' => 'Jane Doe', 'street1' => 'Old Street 1', 'city' => 'Sofia', 'postalCode' => '1000', 'country' => 'BG']]],
            'items not saved' => [['items' => [['lineItemKey' => '1', 'sku' => 'SKU-1', 'quantity' => 1]]]],
        ];
    }

    /** @param array<string, mixed> $readBack */
    #[DataProvider('unconfirmedUpdates')]
    public function test_an_update_the_read_back_does_not_match_is_not_recorded_as_done(array $readBack): void
    {
        $payload = $this->shipStationPayload(['orderId' => 7]);
        $run = $this->approvedRun([['type' => 'ss_update', 'payload' => $payload]], ['action' => 'push_missing']);
        $issue = OperationalIssue::factory()->for($run->store)->create(['fingerprint' => RaiseOperationalIssue::fingerprint('run_audit', '1001')]);
        $client = ShipStationFixtures::bindClient();
        $client->shouldReceive('updateOrder')->once()->andReturn(['orderId' => 7]);
        $client->shouldReceive('getOrder')->once()->with(7)->andReturn([...$payload, ...$readBack]);

        try {
            app(ExecuteRemediation::class)->handle($run);
            $this->fail('An unconfirmed update was accepted.');
        } catch (RemediationUnavailable) {
            $this->assertSame(0, (int) $run->fresh()->completed_steps);
        }

        $this->assertSame(0, $run->store->pushLogs()->count());
        $this->assertSame('open', $issue->fresh()->status->value);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function shipStationPayload(array $overrides = []): array
    {
        return [
            'orderNumber' => '1001', 'orderKey' => 'gid://shopify/Order/555', 'orderStatus' => 'awaiting_shipment',
            'shipTo' => ['name' => 'Jane Doe', 'street1' => 'Vitosha 1', 'city' => 'Sofia', 'postalCode' => '1000', 'country' => 'BG'],
            'items' => [['lineItemKey' => '1', 'sku' => 'SKU-1', 'quantity' => 2]],
            'requestedShippingService' => 'Standard',
            ...$overrides,
        ];
    }
}
