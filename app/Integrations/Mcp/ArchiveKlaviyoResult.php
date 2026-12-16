<?php

namespace App\Integrations\Mcp;

use App\Models\McpConnection;
use App\Models\McpKlaviyoObservation;
use Illuminate\Support\Arr;
use Laravel\Mcp\Client\Schema\ToolResult;

class ArchiveKlaviyoResult
{
    public const TOOLS = ['get_campaigns', 'get_campaign', 'get_flows', 'get_flow', 'get_campaign_report', 'get_flow_report'];

    private const STATISTICS = ['recipients', 'delivered', 'opens', 'opens_unique', 'open_rate', 'clicks', 'clicks_unique',
        'click_rate', 'conversion_value', 'conversions', 'conversion_rate', 'revenue_per_recipient', 'unsubscribes',
        'bounced', 'bounced_rate', 'spam_complaints', 'spam_complaint_rate'];

    /** @param array<string, mixed> $arguments */
    public function handle(McpConnection $connection, string $tool, array $arguments, ToolResult $result): int
    {
        $authorization = $connection->credentials['authorization_id'] ?? null;
        if ($connection->provider !== 'klaviyo' || ! is_string($authorization) || $result->isError || ! in_array($tool, self::TOOLS, true)) {
            return 0;
        }
        $response = $result->structuredContent ?? json_decode($result->text(), true, 32);
        $kind = str_contains($tool, 'campaign') ? 'campaign' : 'flow';
        $report = str_ends_with($tool, '_report');
        $rows = $report
            ? (data_get($response, 'data.attributes.results') ?? data_get($response, 'results'))
            : (data_get($response, 'data') ?? data_get($response, $kind.'s') ?? data_get($response, $kind));
        if (! is_array($rows)) {
            return 0;
        }
        if (! $report && isset($rows['id'])) {
            $rows = [$rows];
        }
        $selected = [];
        foreach (array_slice($rows, 0, 250) as $row) {
            if (! is_array($row)) {
                continue;
            }

            if ($report) {
                $group = array_filter(Arr::only((array) ($row['groupings'] ?? []), [
                    'campaign_id', 'campaign_message_id', 'flow_id', 'flow_message_id', 'send_channel', 'variation', 'group', 'tag_id', 'text_message_format',
                ]), fn (mixed $value): bool => is_string($value) && strlen($value) <= 100);
                $statistics = array_filter(Arr::only((array) ($row['statistics'] ?? []), self::STATISTICS),
                    fn (mixed $value): bool => is_int($value) || is_float($value));
                if (isset($group[$kind.'_id']) && $statistics !== []) {
                    ksort($group);
                    ksort($statistics);
                    $selected[] = ['groupings' => $group, 'statistics' => $statistics];
                }

                continue;
            }

            if (is_string($row['id'] ?? null) && strlen($row['id']) <= 100 && ($row['type'] ?? $kind) === $kind) {
                $fields = Arr::only((array) ($row['attributes'] ?? $row), ['name', 'status', 'archived', 'created_at', 'updated_at', 'send_time']);
                $selected[] = ['id' => $row['id'], ...array_filter($fields, fn (mixed $value): bool => is_bool($value) || (is_string($value) && strlen($value) <= 255))];
            }
        }
        if ($selected === []) {
            return 0;
        }
        $context = [];
        foreach (['timeframe.start', 'timeframe.end', 'timeframe.key', 'timezone', 'currency', 'conversion_metric_id', 'attribution_window'] as $field) {
            $value = data_get($arguments, $field) ?? data_get($arguments, 'data.attributes.'.$field)
                ?? data_get($response, 'data.attributes.'.$field);
            if ((is_string($value) && strlen($value) <= 100) || is_int($value)) {
                $context[$field] = $value;
            }
        }
        if ($report && (! isset($context['timeframe.start']) || ! isset($context['timeframe.end']))) {
            $context['relative_window_observed_on'] = now()->toDateString();
        }
        usort($selected, fn (array $left, array $right): int => json_encode($left, JSON_THROW_ON_ERROR) <=> json_encode($right, JSON_THROW_ON_ERROR));
        $summary = ['kind' => $kind, 'context' => $context, 'rows' => $selected, 'coverage' => 'observed_rows'];
        if ($report && isset($context['timeframe.start'], $context['timeframe.end'])) {
            $scope = json_decode(json_encode($arguments, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
            Arr::forget($scope, ['timeframe.start', 'timeframe.end', 'data.attributes.timeframe.start', 'data.attributes.timeframe.end']);
            $summary['comparison_scope'] = hash('sha256', json_encode($scope, JSON_THROW_ON_ERROR));
        }
        $now = now();
        $identity = [
            'mcp_connection_id' => $connection->id,
            'authorization_id' => $authorization,
            'tool' => $tool,
            'scope_hash' => hash('sha256', json_encode([$arguments, $context], JSON_THROW_ON_ERROR)),
            'version_hash' => hash('sha256', json_encode($summary, JSON_THROW_ON_ERROR)),
        ];
        $saved = McpKlaviyoObservation::query()->firstOrCreate($identity, [
            'summary' => $summary, 'first_observed_at' => $now, 'observed_at' => $now,
        ]);
        if (! $saved->wasRecentlyCreated) {
            McpKlaviyoObservation::query()->whereKey($saved->id)->where('observed_at', '<', $now)->update(['observed_at' => $now]);
        }

        return count($selected);
    }
}
