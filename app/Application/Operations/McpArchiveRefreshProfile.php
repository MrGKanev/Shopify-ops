<?php

namespace App\Application\Operations;

/**
 * One configured MCP archive refresh profile (config mcp-archive.refresh_profiles).
 */
final readonly class McpArchiveRefreshProfile
{
    /**
     * @param  array<mixed>  $arguments
     */
    public function __construct(
        public int $connectionId,
        public string $tool,
        public array $arguments,
        public string $target,
        public int $intervalHours,
    ) {}

    /**
     * The profile, or null when a field is missing, mistyped or the interval is outside 1–720 hours.
     */
    public static function fromConfig(mixed $profile): ?self
    {
        $connectionId = data_get($profile, 'connection_id');
        $tool = data_get($profile, 'tool');
        $arguments = data_get($profile, 'arguments', []);
        $target = data_get($profile, 'target');
        $interval = data_get($profile, 'interval_hours', 24);
        if (! is_int($connectionId) || ! is_string($target) || $target === '' || ! is_string($tool) || ! is_array($arguments) || ! is_int($interval) || $interval < 1 || $interval > 720) {
            return null;
        }

        return new self($connectionId, $tool, $arguments, $target, $interval);
    }

    /**
     * The catalog cursor the profile itself starts from, so a provider repeating it is detected.
     */
    public function configuredCursor(): mixed
    {
        return data_get($this->arguments, 'catalog.pagination.cursor');
    }
}
