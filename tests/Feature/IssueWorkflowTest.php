<?php

namespace Tests\Feature;

use App\Application\Operations\RaiseOperationalIssue;
use App\IssuePriority;
use App\IssueStatus;
use App\Models\IssueWorkflowRule;
use App\Models\OperationalIssue;
use App\Models\User;
use App\Notifications\IssueAttention;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class IssueWorkflowTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_rules_assign_new_cases_and_escalate_once_without_resetting_manual_ownership(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $manager = User::factory()->admin()->create();
        $store->users()->attach($manager);
        IssueWorkflowRule::factory()->for($store)->create(['owner_user_id' => $operator->id, 'escalation_user_id' => $manager->id, 'enabled' => true, 'escalation_hours' => 2]);
        $attributes = ['source_tool' => 'run_audit', 'fingerprint' => RaiseOperationalIssue::fingerprint('run_audit', '1001'), 'title' => 'Missing order', 'priority' => 'normal'];
        $raiser = app(RaiseOperationalIssue::class);

        $issue = $raiser->handle($store, $attributes);

        $this->assertSame($operator->id, $issue->owner_user_id);
        $this->assertSame('2026-10-29', $issue->due_date->toDateString());
        $this->assertSame(1, $operator->unreadNotifications()->count());
        $issue->update(['owner_user_id' => $manager->id]);
        $this->travel(2)->hours();
        $this->artisan('operations:process-issue-workflows')->assertSuccessful();
        $this->artisan('operations:process-issue-workflows')->assertSuccessful();
        $issue = $raiser->handle($store, $attributes);

        $this->assertSame($manager->id, $issue->owner_user_id);
        $this->assertSame(IssuePriority::Urgent, $issue->priority);
        $this->assertSame(1, $issue->entries()->where('kind', 'escalated')->count());
        $this->assertSame(1, $manager->unreadNotifications()->count());
        $raiser->resolve($issue);
        $this->travel(1)->hour();
        $issue = $raiser->handle($store, $attributes);
        $this->assertNull($issue->escalated_at);
        $this->assertSame(IssueStatus::Open, $issue->status);
        $this->assertSame(1, $issue->entries()->where('kind', 'reopened')->count());
    }

    public function test_checklist_edits_removals_and_resolution_preserve_the_case_history(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $issue = OperationalIssue::factory()->for($store)->create(['checklist' => [['text' => 'Call', 'done' => false], ['text' => 'Obsolete', 'done' => false]]]);
        $input = ['expected_revision' => $issue->revision(), 'status' => 'in_progress', 'priority' => 'normal', 'owner_user_id' => $operator->id, 'checklist' => [
            ['text' => 'Called carrier', 'done' => 1], ['text' => 'Obsolete', 'done' => 0, 'remove' => 1],
        ]];

        $this->actingAs($operator)->put(route('operational-issues.work-card', $issue), $input)->assertSessionHasNoErrors();

        $this->assertSame([['text' => 'Called carrier', 'done' => true]], $issue->fresh()->checklist);
        $this->get(route('operational-issues.show', $issue))->assertSeeText('Called carrier');
        $this->put(route('operational-issues.work-card', $issue), ['expected_revision' => $issue->fresh()->revision(), 'status' => 'open', 'priority' => 'normal', 'reminder_at' => '2026-10-28 13:00:00'])->assertSessionHasErrors('reminder_at');
        $this->put(route('operational-issues.work-card', $issue), ['expected_revision' => $issue->fresh()->revision(), 'status' => 'resolved', 'priority' => 'normal', 'owner_user_id' => $operator->id, 'reminder_at' => '2026-10-28 13:00:00'])->assertSessionHasNoErrors();
        $this->travel(2)->hours();
        $this->artisan('operations:process-issue-workflows')->assertSuccessful();
        $this->assertNull($issue->fresh()->reminder_at);
        $this->assertSame(0, $operator->unreadNotifications()->count());
        $this->assertSame(1, $issue->entries()->where('kind', 'resolved')->count());
    }

    public function test_stale_case_forms_cannot_overwrite_another_operators_changes(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $issue = OperationalIssue::factory()->for($store)->create();
        $revision = $issue->revision();
        app(RaiseOperationalIssue::class)->update($issue, ['waiting_reason' => 'Waiting for warehouse', 'checklist' => [['text' => 'Check stock', 'done' => true]]]);

        $this->actingAs($operator)->put(route('operational-issues.work-card', $issue), [
            'expected_revision' => $revision, 'status' => 'open', 'priority' => 'normal',
            'waiting_reason' => 'Old reason', 'checklist' => [],
        ])->assertSessionHasErrors('expected_revision');
        $this->put(route('operational-issues.update', $issue), [
            'expected_revision' => $revision, 'status' => 'resolved', 'priority' => 'normal',
        ])->assertSessionHasErrors('expected_revision');

        $this->assertSame('Waiting for warehouse', $issue->fresh()->waiting_reason);
        $this->assertSame([['text' => 'Check stock', 'done' => true]], $issue->fresh()->checklist);
        $this->assertSame(IssueStatus::Open, $issue->fresh()->status);
    }

    public function test_manual_reopening_gets_a_new_deadline_and_does_not_escalate_before_the_threshold(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        IssueWorkflowRule::factory()->for($store)->create(['owner_user_id' => $operator->id, 'escalation_user_id' => $operator->id, 'enabled' => true, 'escalation_hours' => 2]);
        $issue = OperationalIssue::factory()->for($store)->create(['status' => 'resolved', 'due_date' => '2026-10-01']);

        $issue = app(RaiseOperationalIssue::class)->update($issue, ['status' => 'open']);
        $this->artisan('operations:process-issue-workflows')->assertSuccessful();

        $this->assertSame('2026-10-29', $issue->due_date->toDateString());
        $this->assertSame($operator->id, $issue->owner_user_id);
        $this->assertNull($issue->fresh()->escalated_at);
        $this->assertSame(1, $issue->entries()->where('kind', 'reopened')->count());
    }

    public function test_work_cards_comments_mentions_and_reminders_are_persisted(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $issue = OperationalIssue::factory()->for($store)->create();
        $this->actingAs($operator)->put(route('operational-issues.work-card', $issue), ['expected_revision' => $issue->fresh()->revision(),
            'status' => 'in_progress', 'priority' => 'high', 'owner_user_id' => $operator->id,
            'waiting_reason' => 'Waiting for carrier', 'reminder_at' => '2026-10-28 13:00:00', 'new_task' => 'Contact carrier',
        ])->assertSessionHasNoErrors();
        $this->assertSame([['text' => 'Contact carrier', 'done' => false]], $issue->fresh()->checklist);
        $this->actingAs($operator)->post(route('operational-issues.comments', $issue), ['body' => '<script>alert(1)</script>', 'mentions' => [$operator->id]])->assertSessionHasNoErrors();
        $this->get(route('operational-issues.show', $issue))->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertSee('value="Contact carrier"', false);
        $this->get(route('operational-issues.index'))->assertSeeText('Mentioned in a comment');
        $this->travel(1)->hour();
        $this->artisan('operations:process-issue-workflows')->assertSuccessful();
        $this->artisan('operations:process-issue-workflows')->assertSuccessful();
        $this->assertNull($issue->fresh()->reminder_at);
        $this->assertSame(1, $issue->entries()->where('kind', 'reminder')->count());
        $alert = $operator->unreadNotifications()->where('data->reason', 'Reminder')->firstOrFail();
        $this->post(route('operational-issues.alerts.read', $alert->id))->assertRedirect();
        $this->assertNotNull($alert->fresh()->read_at);
    }

    public function test_store_and_role_boundaries_and_invalid_mentions_are_enforced(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        [$outsider, $other] = $this->userWithStore(true);
        $issue = OperationalIssue::factory()->for($store)->create();
        $otherIssue = OperationalIssue::factory()->for($other)->create();
        $outsider->notify(new IssueAttention($otherIssue, 'Reminder'));
        $otherAlert = $outsider->unreadNotifications()->firstOrFail();
        $this->actingAs($operator)->get(route('operational-issues.show', $otherIssue))->assertNotFound();
        $this->post(route('operational-issues.comments', $otherIssue), ['body' => 'No'])->assertNotFound();
        $this->put(route('operational-issues.work-card', $otherIssue), ['expected_revision' => $otherIssue->revision(), 'status' => 'open', 'priority' => 'normal'])->assertNotFound();
        $this->post(route('operational-issues.comments', $issue), ['body' => 'No', 'mentions' => [$outsider->id]])->assertSessionHasErrors('mentions');
        $this->post(route('operational-issues.alerts.read', $otherAlert->id))->assertNotFound();
        $this->get(route('admin.issue-workflows.index'))->assertForbidden();
        $viewer = User::factory()->create();
        $viewer->stores()->attach($store);
        $this->actingAs($viewer)->get(route('operational-issues.show', $issue))->assertForbidden();
        $this->post(route('operational-issues.comments', $issue), ['body' => 'No'])->assertForbidden();
        $this->assertSame(0, $issue->entries()->count());
    }

    public function test_admin_can_manage_store_rules_and_cannot_assign_outsiders(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $admin = User::factory()->admin()->create();
        $store->users()->attach($admin);
        $input = ['source_tool' => 'run_audit', 'owner_user_id' => $operator->id, 'due_days' => 1, 'escalation_hours' => 4, 'escalation_user_id' => $admin->id, 'enabled' => 1];
        $this->actingAs($admin)->post(route('admin.issue-workflows.store'), $input)->assertSessionHasNoErrors();
        $this->get(route('admin.issue-workflows.index'))->assertSeeText('run_audit');
        $this->assertDatabaseHas('issue_workflow_rules', ['store_id' => $store->id, 'owner_user_id' => $operator->id]);
        $outsider = User::factory()->operator()->create();
        $this->post(route('admin.issue-workflows.store'), [...$input, 'owner_user_id' => $outsider->id])->assertSessionHasErrors('owner_user_id');
        $this->delete(route('admin.issue-workflows.destroy', $store->issueWorkflowRules()->firstOrFail()))->assertRedirect();
        $this->assertSame(0, $store->issueWorkflowRules()->count());
    }

    #[TestWith(['source_tool', 'run-audit', 'The source tool field format is invalid.'])]
    #[TestWith(['due_days', -1, 'The due days field must be between 0 and 365.'])]
    #[TestWith(['due_days', 366, 'The due days field must be between 0 and 365.'])]
    #[TestWith(['escalation_hours', 0, 'The escalation hours field must be between 1 and 8760.'])]
    #[TestWith(['escalation_hours', 8761, 'The escalation hours field must be between 1 and 8760.'])]
    #[TestWith(['escalation_user_id', null, 'The escalation user id field is required.'])]
    #[TestWith(['enabled', 'invalid', 'The enabled field must be true or false.'])]
    public function test_invalid_workflow_rules_are_rejected_without_saving(string $field, mixed $value, string $message): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $admin = User::factory()->admin()->create();
        $store->users()->attach($admin);
        $input = ['source_tool' => 'run_audit', 'owner_user_id' => $operator->id, 'due_days' => 1,
            'escalation_hours' => 4, 'escalation_user_id' => $admin->id, 'enabled' => 1];

        $this->actingAs($admin)->post(route('admin.issue-workflows.store'), [...$input, $field => $value])
            ->assertSessionHasErrors([$field => $message]);

        $this->assertDatabaseCount('issue_workflow_rules', 0);
    }

    public function test_disabled_rules_resolved_cases_and_removed_recipients_do_not_escalate(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        IssueWorkflowRule::factory()->for($store)->create(['escalation_user_id' => $operator->id, 'enabled' => false, 'escalation_hours' => 1]);
        $issue = OperationalIssue::factory()->for($store)->create();
        $this->travel(2)->hours();
        $this->artisan('operations:process-issue-workflows')->assertSuccessful();
        $this->assertNull($issue->fresh()->escalated_at);
        $store->issueWorkflowRules()->update(['enabled' => true]);
        $store->users()->detach($operator);
        $this->artisan('operations:process-issue-workflows')->assertSuccessful();
        $this->assertNull($issue->fresh()->escalated_at);
        $this->assertSame(0, $operator->unreadNotifications()->count());
    }
}
