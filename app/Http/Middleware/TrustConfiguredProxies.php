<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies;

/**
 * Reads trusted proxies from config at request time so the list survives config:cache.
 * An empty list trusts none, "*" trusts the calling proxy, otherwise the listed IPs/CIDRs.
 */
class TrustConfiguredProxies extends TrustProxies
{
    /**
     * @return array<int, string>|string|null
     */
    protected function proxies(): array|string|null
    {
        /** @var array<int, string> $configured */
        $configured = array_values(array_filter(array_map(
            fn (mixed $proxy): string => trim((string) $proxy),
            (array) config('security.trusted_proxies', []),
        )));

        if (in_array('*', $configured, true)) {
            return '*';
        }

        return $configured !== [] ? $configured : parent::proxies();
    }
}
