<?php

namespace App\Models;

use Database\Factories\McpCatalogObservationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['mcp_connection_id', 'shop', 'product_id', 'scope_hash', 'version_hash', 'summary', 'first_observed_at', 'observed_at'])]
class McpCatalogObservation extends Model
{
    /** @use HasFactory<McpCatalogObservationFactory> */
    use HasFactory;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['summary' => 'encrypted:array', 'observed_at' => 'datetime', 'first_observed_at' => 'datetime'];
    }
}
