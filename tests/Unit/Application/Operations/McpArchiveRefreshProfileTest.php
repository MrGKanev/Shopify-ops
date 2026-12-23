<?php

namespace Tests\Unit\Application\Operations;

use App\Application\Operations\McpArchiveRefreshProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class McpArchiveRefreshProfileTest extends TestCase
{
    public function test_a_complete_profile_keeps_every_configured_value(): void
    {
        $profile = McpArchiveRefreshProfile::fromConfig([
            'connection_id' => 7, 'tool' => 'search_catalog', 'target' => 'example',
            'arguments' => ['catalog' => ['query' => 'shirt']], 'interval_hours' => 6,
        ]);

        $this->assertNotNull($profile);
        $this->assertSame(7, $profile->connectionId);
        $this->assertSame('search_catalog', $profile->tool);
        $this->assertSame('example', $profile->target);
        $this->assertSame(['catalog' => ['query' => 'shirt']], $profile->arguments);
        $this->assertSame(6, $profile->intervalHours);
    }

    public function test_missing_arguments_and_interval_default_to_none_and_daily(): void
    {
        $profile = McpArchiveRefreshProfile::fromConfig(['connection_id' => 7, 'tool' => 'get_flow_report', 'target' => 'acct']);

        $this->assertNotNull($profile);
        $this->assertSame([], $profile->arguments);
        $this->assertSame(24, $profile->intervalHours);
    }

    /** @return array<string, array{int}> */
    public static function intervalBounds(): array
    {
        return ['one hour' => [1], 'thirty days' => [720]];
    }

    #[DataProvider('intervalBounds')]
    public function test_intervals_at_the_bounds_are_accepted(int $hours): void
    {
        $this->assertSame($hours, McpArchiveRefreshProfile::fromConfig(self::valid(['interval_hours' => $hours]))?->intervalHours);
    }

    /** @return array<string, array{mixed}> */
    public static function invalidProfiles(): array
    {
        return [
            'not an array' => ['search_catalog'],
            'connection id as text' => [self::valid(['connection_id' => '7'])],
            'missing connection' => [self::valid(['connection_id' => null])],
            'missing tool' => [self::valid(['tool' => null])],
            'tool not text' => [self::valid(['tool' => ['search_catalog']])],
            'empty target' => [self::valid(['target' => ''])],
            'target not text' => [self::valid(['target' => 5])],
            'arguments not a map' => [self::valid(['arguments' => 'query=shirt'])],
            'zero interval' => [self::valid(['interval_hours' => 0])],
            'interval above thirty days' => [self::valid(['interval_hours' => 721])],
            'interval as text' => [self::valid(['interval_hours' => '24'])],
        ];
    }

    #[DataProvider('invalidProfiles')]
    public function test_an_incomplete_or_mistyped_profile_is_refused(mixed $configured): void
    {
        $this->assertNull(McpArchiveRefreshProfile::fromConfig($configured));
    }

    public function test_the_configured_cursor_is_read_from_the_catalog_pagination_argument(): void
    {
        $this->assertSame('page-2', McpArchiveRefreshProfile::fromConfig(self::valid(['arguments' => ['catalog' => ['pagination' => ['cursor' => 'page-2']]]]))?->configuredCursor());
        $this->assertNull(McpArchiveRefreshProfile::fromConfig(self::valid())?->configuredCursor());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function valid(array $overrides = []): array
    {
        return [...['connection_id' => 7, 'tool' => 'search_catalog', 'target' => 'example', 'arguments' => [], 'interval_hours' => 24], ...$overrides];
    }
}
