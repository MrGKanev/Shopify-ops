<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Database\Factories\McpAccessTokenFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['store_id', 'user_id', 'name', 'token_hash', 'can_write', 'expires_at', 'last_used_at'])]
#[Hidden(['token_hash', 'credentials'])]
class McpAccessToken extends Model
{
    /** @use HasFactory<McpAccessTokenFactory> */
    use BelongsToStore, HasFactory;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return ['can_write' => 'boolean', 'expires_at' => 'datetime', 'last_used_at' => 'datetime'];
    }
}
