<?php

namespace App\Integrations\Mcp;

use App\Models\McpConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Client;
use Laravel\Mcp\Client\Exceptions\OAuthException;
use Laravel\Mcp\Client\OAuth\Enums\TokenEndpointAuthMethod;
use Laravel\Mcp\Client\OAuth\TokenSet;
use Laravel\Mcp\WebClient;
use stdClass;

class RemoteMcpClient
{
    public function client(McpConnection $connection): WebClient
    {
        $credentials = $connection->provider === 'klaviyo' ? $this->credentials($connection) : [];
        $client = ($connection->provider === 'shopify_catalog'
            ? new WebClient(new CatalogMcpTransport($connection->endpoint(), $this->profileUrl()))
            : Client::web($connection->endpoint()))->withTimeout(20);
        if ($connection->provider === 'klaviyo') {
            $client->withOAuth(redirectUri: $this->callbackUrl($connection));
            if (! empty($credentials['access_token'])) {
                $client->withToken($credentials['access_token']);
            }
        }

        return $client;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function arguments(McpConnection $connection, array $arguments): array
    {
        if ($connection->provider !== 'shopify_catalog') {
            return $arguments;
        }
        $meta = $arguments['meta'] ?? new stdClass;
        if (! $meta instanceof stdClass) {
            throw ValidationException::withMessages(['arguments' => __('Tool metadata must be a JSON object.')]);
        }
        $arguments['meta'] = [...get_object_vars($meta), 'ucp-agent' => ['profile' => $this->profileUrl()]];

        return $arguments;
    }

    private function profileUrl(): string
    {
        $root = rtrim((string) config('app.url'), '/');
        $host = parse_url($root, PHP_URL_HOST);
        if (parse_url($root, PHP_URL_SCHEME) !== 'https' || ! is_string($host) || $host === 'localhost'
            || preg_match('/\.(test|local|localhost|internal|invalid)$/', $host) === 1
            || (filter_var($host, FILTER_VALIDATE_IP) !== false && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false)) {
            throw ValidationException::withMessages(['mcp' => __('Shopify Catalog requires a public HTTPS application URL for its UCP profile.')]);
        }

        return $root.route('mcp.agent-profile', [], false);
    }

    public function authorizationClient(McpConnection $connection): WebClient
    {
        return Client::web($connection->endpoint())->withTimeout(20)->withOAuth(redirectUri: $this->callbackUrl($connection));
    }

    public function saveToken(McpConnection $connection, TokenSet $token, bool $refreshing = false): void
    {
        if ($token->tokenType !== 'Bearer' && strcasecmp($token->tokenType, 'bearer') !== 0) {
            throw new OAuthException('Unsupported token type.');
        }
        DB::transaction(function () use ($connection, $token, $refreshing): void {
            $current = McpConnection::query()->lockForUpdate()->findOrFail($connection->id);
            if ($current->only(['store_id', 'user_id', 'provider', 'account', 'allow_writes']) !== $connection->only(['store_id', 'user_id', 'provider', 'account', 'allow_writes'])
                || ($refreshing && $current->credentials !== $connection->credentials)) {
                throw new OAuthException('The connection changed during authorization. Reconnect before continuing.');
            }
            $previous = $refreshing ? ($current->credentials ?? []) : [];
            $current->update(['credentials' => [
                'authorization_id' => $previous['authorization_id'] ?? (string) Str::uuid(),
                'access_token' => $token->accessToken, 'refresh_token' => $token->refreshToken ?? ($previous['refresh_token'] ?? null),
                'expires_at' => $token->expiresAt, 'client_id' => $token->clientId ?? ($previous['client_id'] ?? null),
                'client_secret' => $token->clientSecret ?? ($previous['client_secret'] ?? null),
                'auth_method' => $token->tokenEndpointAuthMethod->value ?? ($previous['auth_method'] ?? null), 'scope' => $token->scope ?? ($previous['scope'] ?? null),
            ]]);
            $connection->refresh();
        });
    }

    /** @return array<string, mixed> */
    private function credentials(McpConnection $connection): array
    {
        return Cache::lock('mcp-refresh-'.$connection->id, 60)->block(5, function () use ($connection): array {
            $connection->refresh();
            $credentials = $connection->credentials ?? [];
            if (isset($credentials['expires_at']) && $credentials['expires_at'] <= now()->addMinute()->timestamp) {
                if (empty($credentials['refresh_token'])) {
                    throw new OAuthException('Reconnect to renew this account authorization.');
                }
                $token = $this->authorizationClient($connection)->oAuthClient()->refreshCredentials(
                    $credentials['refresh_token'], $credentials['client_id'] ?? null, $credentials['client_secret'] ?? null,
                    TokenEndpointAuthMethod::tryFrom($credentials['auth_method'] ?? ''),
                );
                $this->saveToken($connection, $token, refreshing: true);
                $credentials = $connection->credentials ?? [];
            }

            return $credentials;
        });
    }

    private function callbackUrl(McpConnection $connection): string
    {
        return rtrim((string) config('app.url'), '/').route('mcp-client.callback', $connection->id, false);
    }
}
