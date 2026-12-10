<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Database\Factories\McpConnectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['store_id', 'user_id', 'provider', 'account', 'allow_writes', 'credentials'])]
#[Hidden(['token_hash', 'credentials'])]
class McpConnection extends Model
{
    /** @use HasFactory<McpConnectionFactory> */
    use BelongsToStore, HasFactory;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function endpoint(): string
    {
        if ($this->provider === 'klaviyo') {
            return 'https://mcp.klaviyo.com/mcp?'.http_build_query(array_filter([
                'company' => $this->account,
                'read-only' => $this->allow_writes ? 'false' : 'true',
                'core-tools-only' => 'true',
            ], fn (mixed $value): bool => $value !== null && $value !== ''));
        }
        if ($this->provider !== 'shopify_catalog') {
            throw new \LogicException('Unsupported MCP provider.');
        }
        $slug = $this->store()->firstOrFail()->shopify_store;
        if (preg_match('/\A[a-z0-9][a-z0-9-]*\z/', $slug) !== 1) {
            throw new \LogicException('A valid Shopify store is required.');
        }

        return 'https://'.$slug.'.myshopify.com/api/ucp/mcp';
    }

    protected function casts(): array
    {
        return ['allow_writes' => 'boolean', 'credentials' => 'encrypted:array'];
    }
}
