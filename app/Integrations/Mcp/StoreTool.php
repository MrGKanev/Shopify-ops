<?php

namespace App\Integrations\Mcp;

use App\Models\McpAccessToken;
use App\Models\Store;
use App\Models\User;
use Laravel\Mcp\Server\Tool;

/**
 * A local MCP tool that answers for the store, operator and access token the MCP request was authenticated with.
 */
abstract class StoreTool extends Tool
{
    /** Validation rule for a 1-based result page. */
    protected const array PAGE_RULE = ['nullable', 'integer', 'min:1', 'max:10000'];

    /** Validation rule for a Shopify order number, with or without the leading #. */
    protected const array ORDER_NUMBER_RULE = ['string', 'max:100', 'regex:/\A#?[a-zA-Z0-9_-]+\z/'];

    /** JSON Schema pattern matching ORDER_NUMBER_RULE. */
    protected const string ORDER_NUMBER_PATTERN = '^#?[a-zA-Z0-9_-]+$';

    /** JSON Schema pattern for a numeric Shopify or ShipStation id. */
    protected const string NUMERIC_ID_PATTERN = '^[0-9]{1,32}$';

    protected function activeStore(): Store
    {
        $store = request()->attributes->get('activeStore');
        abort_unless($store instanceof Store, 401);

        return $store;
    }

    protected function operator(): User
    {
        $operator = request()->user();
        abort_unless($operator instanceof User, 401);

        return $operator;
    }

    protected function mcpToken(): McpAccessToken
    {
        $token = request()->attributes->get('mcpToken');
        abort_unless($token instanceof McpAccessToken, 401);

        return $token;
    }
}
