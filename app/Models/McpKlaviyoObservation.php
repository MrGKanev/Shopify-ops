<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['mcp_connection_id', 'authorization_id', 'tool', 'scope_hash', 'version_hash', 'summary', 'first_observed_at', 'observed_at'])]
class McpKlaviyoObservation extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['summary' => 'encrypted:array', 'observed_at' => 'datetime', 'first_observed_at' => 'datetime'];
    }
}
