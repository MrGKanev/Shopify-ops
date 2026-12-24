<?php

namespace Tests\Feature\Application\Operations;

use App\Application\Operations\SyncAuthorizationExposureIssues;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Models\OperationalIssue;
use App\Models\Store;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SyncAuthorizationExposureIssuesTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @return array<string, array{string, string, IssuePriority}> */
    public static function flaggedStates(): array
    {
        return [
            'expired' => ['expired', 'Payment authorization expired · #1001', IssuePriority::Urgent],
            'shipped without capture' => ['shipped_uncaptured', 'Fulfilled without a successful capture · #1001', IssuePriority::High],
            'expiring' => ['expiring', 'Payment authorization expiring · #1001', IssuePriority::High],
            'uncovered' => ['uncovered', 'Outstanding amount without a capturable authorization · #1001', IssuePriority::Normal],
        ];
    }

    #[DataProvider('flaggedStates')]
    public function test_a_flagged_authorization_opens_one_issue_with_its_title_and_priority(string $state, string $title, IssuePriority $priority): void
    {
        $store = Store::factory()->create();

        $this->sync($store, [$this->row('1001', $state)], complete: true);

        $issue = $store->operationalIssues()->sole();
        $this->assertSame('authorization_exposure', $issue->source_tool);
        $this->assertSame($title, $issue->title);
        $this->assertSame($priority, $issue->priority);
        $this->assertSame('#1001', $issue->reference);
        $this->assertSame(IssueStatus::Open, $issue->status);
        $this->assertSame($state, $issue->payload['state']);
    }

    public function test_an_unverified_finding_never_opens_an_issue(): void
    {
        $store = Store::factory()->create();

        $this->sync($store, [$this->row('1001', 'unverified')], complete: true);

        $this->assertSame(0, $store->operationalIssues()->count());
    }

    public function test_each_authorization_of_an_order_gets_its_own_issue_and_repeats_count_once_a_day(): void
    {
        $store = Store::factory()->create();
        $rows = [$this->row('1001', 'expired', 'txn-1'), $this->row('1001', 'expiring', 'txn-2')];

        $this->sync($store, $rows, complete: true);
        $this->sync($store, $rows, complete: true);

        $this->assertSame([1, 1], $store->operationalIssues()->orderBy('id')->pluck('occurrences')->all());
        $this->travel(25)->hours();
        $this->sync($store, $rows, complete: true);
        $this->assertSame([2, 2], $store->operationalIssues()->orderBy('id')->pluck('occurrences')->all());
    }

    public function test_a_complete_scan_resolves_findings_that_disappeared(): void
    {
        $store = Store::factory()->create();
        $this->sync($store, [$this->row('1001', 'expired'), $this->row('1002', 'expiring')], complete: true);

        $this->sync($store, [$this->row('1002', 'expiring')], complete: true);

        $this->assertSame(IssueStatus::Resolved, $this->issue($store, '#1001')->status);
        $this->assertSame(IssueStatus::Open, $this->issue($store, '#1002')->status);
    }

    public function test_an_incomplete_scan_never_resolves_an_issue(): void
    {
        $store = Store::factory()->create();
        $this->sync($store, [$this->row('1001', 'expired')], complete: true);

        $this->sync($store, [], complete: false);

        $this->assertSame(IssueStatus::Open, $this->issue($store, '#1001')->status);
    }

    public function test_a_complete_scan_with_no_findings_resolves_every_open_issue(): void
    {
        $store = Store::factory()->create();
        $this->sync($store, [$this->row('1001', 'expired'), $this->row('1002', 'uncovered')], complete: true);

        $this->sync($store, [], complete: true);

        $this->assertSame([IssueStatus::Resolved, IssueStatus::Resolved], $store->operationalIssues()->pluck('status')->all());
    }

    public function test_a_finding_that_became_unverified_keeps_its_issue_open(): void
    {
        $store = Store::factory()->create();
        $this->sync($store, [$this->row('1001', 'expired')], complete: true);

        $this->sync($store, [$this->row('1001', 'unverified')], complete: true);

        $this->assertSame(IssueStatus::Open, $this->issue($store, '#1001')->status);
    }

    public function test_a_finding_still_exposed_under_the_wider_window_keeps_its_issue_but_does_not_open_one(): void
    {
        $store = Store::factory()->create();
        $this->sync($store, [$this->row('1001', 'expiring')], complete: true);

        $this->sync($store, [], complete: true, stillExposed: [$this->row('1001', 'expiring'), $this->row('1003', 'expiring')]);

        $this->assertSame(IssueStatus::Open, $this->issue($store, '#1001')->status);
        $this->assertSame(1, $store->operationalIssues()->count());
    }

    public function test_an_ignored_issue_stays_ignored_when_seen_again(): void
    {
        $store = Store::factory()->create();
        $this->sync($store, [$this->row('1001', 'expired')], complete: true);
        $this->issue($store, '#1001')->update(['status' => IssueStatus::Ignored]);

        $this->sync($store, [$this->row('1001', 'expired')], complete: true);

        $this->assertSame(IssueStatus::Ignored, $this->issue($store, '#1001')->status);
    }

    public function test_a_resolved_issue_reopens_when_the_finding_returns(): void
    {
        $store = Store::factory()->create();
        $this->sync($store, [$this->row('1001', 'expired')], complete: true);
        $this->sync($store, [], complete: true);

        $this->sync($store, [$this->row('1001', 'expired')], complete: true);

        $this->assertSame(IssueStatus::Open, $this->issue($store, '#1001')->status);
    }

    public function test_another_stores_issues_are_never_resolved(): void
    {
        $store = Store::factory()->create();
        $other = Store::factory()->create();
        $this->sync($other, [$this->row('1001', 'expired')], complete: true);

        $this->sync($store, [], complete: true);

        $this->assertSame(IssueStatus::Open, $this->issue($other, '#1001')->status);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $stillExposed
     */
    private function sync(Store $store, array $rows, bool $complete, array $stillExposed = []): void
    {
        app(SyncAuthorizationExposureIssues::class)->handle($store, $rows, $complete, $stillExposed);
    }

    /** @return array<string, mixed> */
    private function row(string $number, string $state, string $transaction = 'txn-1'): array
    {
        return ['order_id' => 'gid://shopify/Order/'.$number, 'order_number' => '#'.$number, 'transaction_id' => $transaction, 'state' => $state];
    }

    private function issue(Store $store, string $reference): OperationalIssue
    {
        return $store->operationalIssues()->where('reference', $reference)->sole();
    }
}
