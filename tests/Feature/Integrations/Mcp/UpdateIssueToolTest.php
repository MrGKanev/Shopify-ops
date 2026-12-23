<?php

namespace Tests\Feature\Integrations\Mcp;

use App\Models\McpAccessToken;
use App\Models\OperationalIssue;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class UpdateIssueToolTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string WRITE_TOKEN = 'ops_issue_write';

    /** @return array{0: User, 1: Store, 2: OperationalIssue} */
    private function issueWithWriteToken(): array
    {
        [$operator, $store] = $this->userWithStore(true);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', self::WRITE_TOKEN), 'can_write' => true]);

        return [$operator, $store, OperationalIssue::factory()->for($store)->create()];
    }

    /** @param array<string, mixed> $arguments */
    private function callTool(OperationalIssue $issue, array $arguments, string $token = self::WRITE_TOKEN): TestResponse
    {
        return $this->withToken($token)->postJson('/mcp/ops', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'update-issue-tool', 'arguments' => ['issue_id' => $issue->id, 'expected_revision' => $issue->revision(), ...$arguments]],
        ]);
    }

    public function test_read_only_tokens_cannot_see_or_use_the_tool(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_issue_read')]);
        $issue = OperationalIssue::factory()->for($store)->create();

        $this->withToken('ops_issue_read')->postJson('/mcp/ops', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertOk()->assertDontSee('update-issue-tool');
        $this->callTool($issue, ['status' => 'resolved', 'confirm' => true], 'ops_issue_read')
            ->assertStatus(400)->assertJsonPath('error.message', 'Tool [update-issue-tool] not found.');

        $this->assertSame('open', $issue->fresh()->status->value);
        $this->assertSame(0, $issue->entries()->count());
    }

    public function test_preview_echoes_only_the_requested_changes_and_leaves_the_case_untouched(): void
    {
        [, , $issue] = $this->issueWithWriteToken();
        $revision = $issue->revision();

        $response = $this->callTool($issue, ['priority' => 'urgent', 'due_date' => '2026-11-02', 'confirm' => false])->assertJsonPath('result.isError', false);

        $this->assertSame([
            'preview' => ['priority' => 'urgent', 'due_date' => '2026-11-02'], 'issue_id' => $issue->id,
            'expected_revision' => $revision, 'confirmation_required' => true,
        ], json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame($revision, $issue->fresh()->revision());
    }

    public function test_confirmation_assigns_an_operator_from_the_same_store_and_records_the_action(): void
    {
        [$operator, $store, $issue] = $this->issueWithWriteToken();
        $colleague = User::factory()->operator()->create();
        $colleague->stores()->attach($store);

        $this->callTool($issue, ['owner_user_id' => $colleague->id, 'confirm' => true])->assertJsonPath('result.isError', false);

        $this->assertSame($colleague->id, $issue->fresh()->owner_user_id);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'operator-actions', 'description' => 'mcp_update_operational_issue', 'causer_id' => $operator->id, 'subject_id' => $issue->id]);
    }

    public function test_viewers_and_operators_of_other_stores_cannot_be_assigned(): void
    {
        [, $store, $issue] = $this->issueWithWriteToken();
        $viewer = User::factory()->create();
        $viewer->stores()->attach($store);
        [$outsider] = $this->userWithStore(true);

        foreach ([$viewer, $outsider] as $candidate) {
            $this->callTool($issue, ['owner_user_id' => $candidate->id, 'confirm' => true])
                ->assertJsonPath('result.isError', true)->assertSee('Choose an operator or administrator from this store.');
        }

        $this->assertNull($issue->fresh()->owner_user_id);
    }

    public function test_an_unknown_status_is_rejected_without_changes(): void
    {
        [, , $issue] = $this->issueWithWriteToken();

        $this->callTool($issue, ['status' => 'deleted', 'confirm' => true])->assertJsonPath('result.isError', true);

        $this->assertSame('open', $issue->fresh()->status->value);
    }

    public function test_another_stores_case_is_never_changed_or_revealed(): void
    {
        $this->issueWithWriteToken();
        $foreign = OperationalIssue::factory()->create(['title' => 'Foreign store case']);

        $this->callTool($foreign, ['status' => 'resolved', 'confirm' => true])->assertDontSee('Foreign store case');

        $this->assertSame('open', $foreign->fresh()->status->value);
        $this->assertSame(0, $foreign->entries()->count());
    }
}
