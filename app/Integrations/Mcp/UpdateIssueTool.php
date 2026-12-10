<?php

namespace App\Integrations\Mcp;

use App\Application\Operations\RaiseOperationalIssue;
use App\IssuePriority;
use App\IssueStatus;
use App\Models\McpAccessToken;
use App\Models\Store;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

class UpdateIssueTool extends Tool
{
    protected string $description = 'Preview or explicitly confirm changes to a local operational case. Supply revision from issue-tools as expected_revision. confirm=false previews; confirm=true writes. Requires a write-enabled token.';

    public function shouldRegister(): bool
    {
        $token = request()->attributes->get('mcpToken');

        return $token instanceof McpAccessToken && $token->can_write;
    }

    public function handle(Request $request): Response
    {
        abort_unless($this->shouldRegister(), 403);
        $input = $request->validate([
            'issue_id' => ['required', 'integer', 'min:1'], 'expected_revision' => ['required', 'string'], 'confirm' => ['required', 'boolean'],
            'status' => ['sometimes', Rule::enum(IssueStatus::class)], 'priority' => ['sometimes', Rule::enum(IssuePriority::class)],
            'owner_user_id' => ['sometimes', 'nullable', 'integer'], 'due_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'resolution_note' => ['sometimes', 'nullable', 'string', 'max:1000'], 'waiting_reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        $store = request()->attributes->get('activeStore');
        $user = request()->user();
        abort_unless($store instanceof Store && $user instanceof User, 401);
        if (isset($input['owner_user_id']) && ! $store->users()->whereKey($input['owner_user_id'])->whereIn('role', ['operator', 'admin'])->exists()) {
            return Response::error('Choose an operator or administrator from this store.');
        }

        return DB::transaction(function () use ($store, $user, $input): Response {
            $issue = $store->operationalIssues()->lockForUpdate()->whereKey($input['issue_id'])->firstOrFail();
            if ($issue->revision() !== $input['expected_revision']) {
                return Response::error('The case changed. Read it again before applying changes.');
            }
            $changes = array_diff_key($input, array_flip(['issue_id', 'expected_revision', 'confirm']));
            if (! $input['confirm']) {
                return Response::json(['preview' => $changes, 'issue_id' => $issue->id, 'expected_revision' => $issue->revision(), 'confirmation_required' => true]);
            }
            $issue = app(RaiseOperationalIssue::class)->update($issue, $changes, $user);
            activity('operator-actions')->causedBy($user)->performedOn($issue)->withProperties(['changes' => array_keys($changes)])->log('mcp_update_operational_issue');

            return Response::json(['issue_id' => $issue->id, 'status' => $issue->status->value, 'updated_at' => $issue->updated_at?->toISOString()]);
        });
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'issue_id' => $schema->integer()->min(1)->required(), 'expected_revision' => $schema->string()->required(), 'confirm' => $schema->boolean()->required(),
            'status' => $schema->string()->enum(['open', 'in_progress', 'resolved', 'ignored']), 'priority' => $schema->string()->enum(['low', 'normal', 'high', 'urgent']),
            'owner_user_id' => $schema->integer()->nullable(), 'due_date' => $schema->string()->nullable(), 'resolution_note' => $schema->string()->nullable(), 'waiting_reason' => $schema->string()->nullable(),
        ];
    }
}
