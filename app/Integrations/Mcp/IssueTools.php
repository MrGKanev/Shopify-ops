<?php

namespace App\Integrations\Mcp;

use App\IssueStatus;
use App\Models\Store;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class IssueTools extends Tool
{
    protected string $description = 'List operational issues or read one case and its paginated case history and checklist. Use overdue to list active cases due before today. Results belong to the token store only.';

    public function handle(Request $request): Response
    {
        $input = $request->validate(['issue_id' => ['nullable', 'integer', 'min:1'], 'status' => ['nullable', Rule::enum(IssueStatus::class)], 'overdue' => ['nullable', 'boolean'], 'page' => ['nullable', 'integer', 'min:1', 'max:10000']]);
        $store = request()->attributes->get('activeStore');
        abort_unless($store instanceof Store, 401);
        if (isset($input['issue_id'])) {
            $issue = $store->operationalIssues()->whereKey($input['issue_id'])->firstOrFail();

            $entries = $issue->entries()->where('store_id', $store->id)->latest('id')
                ->simplePaginate(30, ['id', 'kind', 'body', 'metadata', 'author_user_id', 'duration_seconds', 'created_at'], 'page', $input['page'] ?? 1);

            return Response::json(['revision' => $issue->revision(), 'issue' => $issue->only(['id', 'title', 'reference', 'source_tool', 'status', 'priority', 'owner_user_id', 'due_date', 'waiting_reason', 'reminder_at', 'checklist', 'resolution_note', 'updated_at']), 'entries' => $entries->items(), 'page' => $entries->currentPage(), 'has_more' => $entries->hasMorePages()]);
        }
        $overdue = (bool) ($input['overdue'] ?? false);
        $issues = $store->operationalIssues()->when(isset($input['status']), fn ($query) => $query->where('status', $input['status']))
            ->when($overdue, fn ($query) => $query->whereIn('status', IssueStatus::active())
                ->whereDate('due_date', '<', today())->oldest('due_date'))
            ->latest('last_seen_at')->latest('id')->simplePaginate(50, ['id', 'title', 'reference', 'source_tool', 'status', 'priority', 'owner_user_id', 'due_date', 'updated_at'], 'page', $input['page'] ?? 1);

        return Response::json(['issues' => $issues->items(), 'page' => $issues->currentPage(), 'has_more' => $issues->hasMorePages()]);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['issue_id' => $schema->integer()->min(1), 'status' => $schema->string()->enum(['open', 'in_progress', 'resolved', 'ignored']), 'overdue' => $schema->boolean(), 'page' => $schema->integer()->min(1)->max(10000)];
    }
}
