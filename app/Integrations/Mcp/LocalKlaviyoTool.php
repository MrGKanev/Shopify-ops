<?php

namespace App\Integrations\Mcp;

use App\Models\McpKlaviyoObservation;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class LocalKlaviyoTool extends StoreTool
{
    protected string $description = 'Read local Klaviyo campaign and flow metadata or aggregate reports for your current authorized account. Compare results with matching report scope. No external request.';

    public function handle(Request $request): Response
    {
        $input = $request->validate([
            'tool' => ['nullable', Rule::in(ArchiveKlaviyoResult::TOOLS)],
            'scope_hash' => ['nullable', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'page' => self::PAGE_RULE,
        ]);
        $store = $this->activeStore();
        $token = $this->mcpToken();

        $connection = $store->mcpConnections()->where('user_id', $token->user_id)->where('provider', 'klaviyo')->first();
        $authorization = $connection->credentials['authorization_id'] ?? null;
        if ($connection === null || ! is_string($authorization)) {
            return Response::json(['observations' => [], 'has_more' => false]);
        }
        $rows = McpKlaviyoObservation::query()->where('mcp_connection_id', $connection->id)->where('authorization_id', $authorization)
            ->when(isset($input['tool']), fn ($query) => $query->where('tool', $input['tool']))
            ->when(isset($input['scope_hash']), fn ($query) => $query->where('scope_hash', $input['scope_hash']))
            ->latest('observed_at')->latest('id')
            ->simplePaginate(3, ['id', 'tool', 'scope_hash', 'summary', 'first_observed_at', 'observed_at'], 'page', $input['page'] ?? 1);

        return Response::json(['account' => $connection->account, 'observations' => $rows->items(), 'page' => $rows->currentPage(), 'has_more' => $rows->hasMorePages()]);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['tool' => $schema->string()->enum(ArchiveKlaviyoResult::TOOLS), 'scope_hash' => $schema->string()->pattern('^[a-f0-9]{64}$'), 'page' => $schema->integer()->min(1)->max(10000)];
    }
}
