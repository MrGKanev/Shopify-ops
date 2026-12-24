<?php

namespace Tests\Feature;

use App\Models\McpAccessToken;
use App\Models\OperationalIssue;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class McpToolInputValidationTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @return array<string, array{string, array<string, mixed>, string}> */
    public static function invalidArguments(): array
    {
        return [
            'page below the minimum' => ['local-orders-tool', ['page' => 0], 'The page field must be at least 1.'],
            'page above the maximum' => ['stalled-shipments-tool', ['page' => 10001], 'The page field must not be greater than 10000.'],
            'impossible calendar date' => ['local-orders-tool', ['observed_since' => '2026-02-31'], 'The observed since field must match the format Y-m-d.'],
            'overlong order number' => ['local-orders-tool', ['order_number' => str_repeat('1', 101)], 'The order number field must not be greater than 100 characters.'],
            'unknown issue status' => ['issue-tools', ['status' => 'closed'], 'The selected status is invalid.'],
            'unknown klaviyo report' => ['local-klaviyo-tool', ['tool' => 'drop_tables'], 'The selected tool is invalid.'],
            'missing required order number' => ['order-lookup-tool', [], 'The order number field is required.'],
            'search syntax in a live order lookup' => ['order-lookup-tool', ['order_number' => '1001 OR name:*'], 'The order number field format is invalid.'],
            'relative date' => ['local-changes-tool', ['since' => 'yesterday'], 'The since field must match the format Y-m-d.'],
            'half of a period' => ['local-operations-trends-tool', ['start_date' => '2026-01-01'], 'The end date field is required when start date is present.'],
            'unknown evidence reason' => ['package-evidence-queue-tool', ['reason' => 'anything'], 'The selected reason is invalid.'],
            'foreign shopify gid' => ['local-catalog-tool', ['product_id' => 'gid://shopify/Order/1'], 'The product id field format is invalid.'],
            'malformed case revision' => ['update-issue-tool', ['issue_id' => 1, 'expected_revision' => 'stale', 'confirm' => false], 'The expected revision field must be 64 characters.'],
            'non-positive owner' => ['update-issue-tool', ['issue_id' => 1, 'expected_revision' => str_repeat('a', 64), 'confirm' => false, 'owner_user_id' => 0], 'The owner user id field must be at least 1.'],
            'overlong resolution note' => ['update-issue-tool', ['issue_id' => 1, 'expected_revision' => str_repeat('a', 64), 'confirm' => false, 'resolution_note' => str_repeat('x', 1001)], 'The resolution note field must not be greater than 1000 characters.'],
            'non-numeric measurement' => ['confirm-package-label-tool', ['order_number' => '1001', 'shipment_id' => '5', 'measurement_id' => 'abc', 'confirm' => false], 'The measurement id field must be an integer.'],
            'missing confirmation flag' => ['confirm-package-label-tool', ['order_number' => '1001', 'shipment_id' => '5', 'measurement_id' => 1], 'The confirm field is required.'],
        ];
    }

    /** @param  array<string, mixed>  $arguments */
    #[DataProvider('invalidArguments')]
    public function test_out_of_range_input_returns_a_validation_tool_error(string $tool, array $arguments, string $message): void
    {
        Exceptions::fake();
        [$operator, $store] = $this->userWithStore(true);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_bounds'), 'can_write' => true]);

        $response = $this->withToken('ops_bounds')->postJson('/mcp/ops', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments],
        ]);

        $response->assertOk()->assertJsonPath('result.isError', true)->assertJsonPath('result.content.0.text', $message);
        Exceptions::assertNothingReported();
    }

    public function test_updating_a_case_outside_the_token_store_returns_a_tool_error(): void
    {
        Exceptions::fake();
        [$operator, $store] = $this->userWithStore(true);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_missing'), 'can_write' => true]);
        $other = OperationalIssue::factory()->create();

        $response = $this->withToken('ops_missing')->postJson('/mcp/ops', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'update-issue-tool', 'arguments' => ['issue_id' => $other->id, 'expected_revision' => $other->revision(), 'confirm' => true, 'status' => 'resolved']],
        ]);

        $response->assertOk()->assertJsonPath('result.isError', true)->assertJsonPath('result.content.0.text', 'The case was not found in this store. Read it with issue-tools first.');
        $this->assertSame('open', $other->fresh()->status->value);
        Exceptions::assertNothingReported();
    }

    public function test_validation_errors_stay_in_english_when_the_interface_locale_is_bulgarian(): void
    {
        app()->setLocale('bg');
        [$operator, $store] = $this->userWithStore(true);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_locale')]);

        $response = $this->withToken('ops_locale')->postJson('/mcp/ops', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'local-orders-tool', 'arguments' => ['page' => 0]],
        ]);

        $response->assertOk()->assertJsonPath('result.content.0.text', 'The page field must be at least 1.');
    }
}
