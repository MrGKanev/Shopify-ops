<?php

namespace App\Models;

use App\Domain\Reports\DuplicateAddressAnalyzer;
use App\Models\Concerns\BelongsToStore;
use Database\Factories\WebhookEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['store_id', 'webhook_id', 'topic', 'shop_domain', 'api_version', 'subject_id', 'status', 'payload', 'occurred_at', 'processed_at', 'error_category', 'payload_pruned_at'])]
class WebhookEvent extends Model
{
    /** @use HasFactory<WebhookEventFactory> */
    use BelongsToStore, HasFactory;

    protected static function booted(): void
    {
        static::saving(function (WebhookEvent $event): void {
            if ($event->isDirty('payload')) {
                $event->shipping_address_hash = self::shippingAddressHash($event->payload);
            }
        });
    }

    /**
     * Keyed hash of the order's normalized shipping address; an empty string when the payload has no usable address.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function shippingAddressHash(array $payload): string
    {
        $addressKey = app(DuplicateAddressAnalyzer::class)->addressKey($payload);

        return $addressKey === null ? '' : hash_hmac('sha256', $addressKey, (string) config('app.key'));
    }

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'occurred_at' => 'datetime',
            'processed_at' => 'datetime',
            'payload_pruned_at' => 'datetime',
        ];
    }
}
