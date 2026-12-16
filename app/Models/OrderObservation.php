<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Database\Factories\OrderObservationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

#[Fillable(['store_id', 'order_number', 'shopify_id', 'source', 'source_key', 'first_observed_at', 'observed_at', 'summary'])]
class OrderObservation extends Model
{
    /** @use HasFactory<OrderObservationFactory> */
    use BelongsToStore, HasFactory;

    public $timestamps = false;

    /** @param Builder<self> $query */
    #[Scope]
    protected function latestPerShopifyOrder(Builder $query): void
    {
        $query->where('id', '=', function (QueryBuilder $latest): void {
            $latest->select('id')->from('order_observations as latest')
                ->whereColumn('latest.store_id', 'order_observations.store_id')
                ->whereColumn('latest.shopify_id', 'order_observations.shopify_id')
                ->latest('observed_at')->latest('id')->limit(1);
        });
    }

    protected function casts(): array
    {
        return ['first_observed_at' => 'datetime', 'observed_at' => 'datetime', 'summary' => 'encrypted:array'];
    }
}
