<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Database\Factories\PackingSessionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

#[Fillable(['store_id', 'created_by', 'order_number', 'order_gid', 'fingerprint', 'lines', 'scan_tokens', 'status', 'verified_at', 'generation'])]
class PackingSession extends Model
{
    /** @use HasFactory<PackingSessionFactory> */
    use BelongsToStore, HasFactory;

    /** @return HasMany<PackageMeasurement, $this> */
    public function measurements(): HasMany
    {
        return $this->hasMany(PackageMeasurement::class);
    }

    public function ensureGeneration(int $generation): void
    {
        if ($generation !== $this->generation) {
            throw ValidationException::withMessages(['packing' => __('This packing session was restarted. Reload it before continuing.')]);
        }
    }

    public function scan(string $code, string $token, int $generation): void
    {
        $this->ensureGeneration($generation);
        $tokens = $this->scan_tokens ?? [];
        if (isset($tokens[$token])) {
            if ($tokens[$token] !== $code) {
                throw ValidationException::withMessages(['code' => __('This scan was already submitted with a different code.')]);
            }

            return;
        }
        if ($this->status !== 'packing') {
            throw ValidationException::withMessages(['code' => __('Restart the session before scanning a verified order.')]);
        }
        $lines = $this->lines;
        $matches = array_keys(array_filter($lines, fn (array $line): bool => $code === $line['sku'] || $code === $line['barcode']));
        if (count($matches) !== 1) {
            throw ValidationException::withMessages(['code' => __('This code does not identify exactly one expected item.')]);
        }
        $index = $matches[0];
        if ($lines[$index]['scanned'] >= $lines[$index]['quantity']) {
            throw ValidationException::withMessages(['code' => __('The required quantity of this item is already scanned.')]);
        }
        $lines[$index]['scanned']++;
        $tokens[$token] = $code;
        $this->update(['lines' => $lines, 'scan_tokens' => $tokens]);
    }

    public function complete(): bool
    {
        return $this->lines !== [] && collect($this->lines)->every(fn (array $line): bool => $line['scanned'] === $line['quantity']);
    }

    protected function casts(): array
    {
        return ['lines' => 'array', 'scan_tokens' => 'array', 'verified_at' => 'datetime', 'generation' => 'integer'];
    }
}
