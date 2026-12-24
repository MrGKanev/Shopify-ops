<?php

namespace Tests\Feature;

use App\Enums\IssueStatus;
use App\Integrations\Shopify\Contracts\ShopifyPayments;
use App\Integrations\Shopify\Exceptions\ShopifyGraphqlException;
use App\Integrations\Shopify\ShopifyPaymentsClient;
use App\Models\Store;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class AuthorizationExposureTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_only_operators_with_credentials_can_run_the_check(): void
    {
        $this->get(route('reports.authorization-exposure'))->assertRedirect(route('login'));
        [$viewer] = $this->userWithStore();
        $this->actingAs($viewer)->post(route('reports.authorization-exposure.store'))->assertForbidden();

        [$operator] = $this->userWithStore(true, ['shopify_access_token' => '']);
        $this->actingAs($operator)->post(route('reports.authorization-exposure.store'))->assertOk()->assertSeeText('credentials are incomplete');
        $this->actingAs($operator)->post(route('reports.authorization-exposure.store'), ['days' => 31])->assertSessionHasErrors('days');
    }

    public function test_worklist_shows_findings_and_keeps_triage_issues_in_step(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $gateway = Mockery::mock(ShopifyPayments::class);
        $gateway->shouldReceive('authorizationExposureCandidates')->times(3)->andReturn(
            $this->candidates([$this->order('#<script>', '2026-10-27T00:00:00Z')]),
            $this->candidates([], truncated: true),
            $this->candidates([]),
        );
        $this->app->instance(ShopifyPayments::class, $gateway);

        $this->actingAs($operator)->post(route('reports.authorization-exposure.store'), ['days' => 3])
            ->assertOk()->assertSeeText('1 findings from 1 orders')->assertSeeText('Expired')->assertDontSee('<script>', false);
        $issue = $store->operationalIssues()->where('source_tool', 'authorization_exposure')->sole();
        $this->assertSame(IssueStatus::Open, $issue->status);

        $this->actingAs($operator)->post(route('reports.authorization-exposure.store'), ['days' => 4])->assertOk()->assertSeeText('truncated');
        $this->assertSame(IssueStatus::Open, $issue->refresh()->status);

        $this->actingAs($operator)->post(route('reports.authorization-exposure.store'), ['days' => 5])->assertOk();
        $this->assertSame(IssueStatus::Resolved, $issue->refresh()->status);
    }

    public function test_a_narrower_window_does_not_resolve_an_issue_that_is_still_exposed(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $gateway = Mockery::mock(ShopifyPayments::class);
        $gateway->shouldReceive('authorizationExposureCandidates')->twice()->andReturn($this->candidates([$this->order('#1', '2026-11-10T00:00:00Z')]));
        $this->app->instance(ShopifyPayments::class, $gateway);

        $this->actingAs($operator)->post(route('reports.authorization-exposure.store'), ['days' => 30])->assertOk();
        $this->post(route('reports.authorization-exposure.store'), ['days' => 1])->assertOk();

        $this->assertSame(IssueStatus::Open, $store->operationalIssues()->where('source_tool', 'authorization_exposure')->sole()->status);
    }

    public function test_csv_export_neutralizes_formulas(): void
    {
        [$operator] = $this->userWithStore(true);
        $gateway = Mockery::mock(ShopifyPayments::class);
        $gateway->shouldReceive('authorizationExposureCandidates')->once()->andReturn($this->candidates([$this->order('=HYPERLINK("x")', '2026-10-29T00:00:00Z')]));
        $this->app->instance(ShopifyPayments::class, $gateway);

        $content = $this->actingAs($operator)->post(route('reports.authorization-exposure.export'), ['days' => 3])->assertOk()->streamedContent();

        $this->assertStringContainsString('"\'=HYPERLINK(""x"")",', $content);
        $this->assertStringContainsString('expiring,,100.00,USD,2026-10-29T00:00:00Z', $content);
    }

    public function test_candidates_are_read_without_payment_terms_when_the_scope_is_missing(): void
    {
        Http::fakeSequence()
            ->push(['errors' => [['message' => 'Access denied', 'extensions' => ['code' => 'ACCESS_DENIED']]]])
            ->push(['data' => ['orders' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'edges' => [['node' => $this->order('#1', null)]]]]]);

        $result = app(ShopifyPaymentsClient::class)->authorizationExposureCandidates(new Store(['shopify_store' => 'acme', 'shopify_access_token' => 'token']));

        $this->assertFalse($result['terms_available']);
        $this->assertCount(1, $result['orders']);
        Http::assertSent(fn (Request $request): bool => $request['variables']['withTerms'] === false && ! str_contains((string) $request['query'], 'mutation'));
    }

    public function test_other_shopify_errors_are_not_retried_without_payment_terms(): void
    {
        Http::fakeSequence()->push(['errors' => [['message' => 'Bad field', 'extensions' => ['code' => 'undefinedField']]]]);

        $this->expectException(ShopifyGraphqlException::class);
        app(ShopifyPaymentsClient::class)->authorizationExposureCandidates(new Store(['shopify_store' => 'acme', 'shopify_access_token' => 'token']));
    }

    /**
     * @param  list<array<string, mixed>>  $orders
     * @return array{orders: list<array<string, mixed>>, pages: int, truncated: bool, terms_available: bool}
     */
    private function candidates(array $orders, bool $truncated = false): array
    {
        return ['orders' => $orders, 'pages' => 1, 'truncated' => $truncated, 'terms_available' => true];
    }

    /** @return array<string, mixed> */
    private function order(string $name, ?string $expires): array
    {
        $money = ['presentmentMoney' => ['amount' => '100.00', 'currencyCode' => 'USD']];

        return ['legacyResourceId' => '1', 'name' => $name, 'createdAt' => '2026-10-20T00:00:00Z', 'displayFinancialStatus' => 'AUTHORIZED', 'displayFulfillmentStatus' => 'ON_HOLD', 'totalCapturableSet' => $money, 'totalOutstandingSet' => $money, 'transactions' => [['id' => 'gid://shopify/OrderTransaction/1', 'kind' => 'AUTHORIZATION', 'status' => 'SUCCESS', 'gateway' => 'shopify_payments', 'authorizationExpiresAt' => $expires, 'amountSet' => $money]]];
    }
}
