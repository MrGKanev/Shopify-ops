<?php

namespace App\Models;

use App\Enums\UserRole;
use Database\Factories\AppSettingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

#[Fillable(['site_name', 'logo_path', 'login_image_path', 'custom_links'])]
class AppSetting extends Model
{
    /** @use HasFactory<AppSettingFactory> */
    use HasFactory;

    /** Before installation the table does not exist yet; the schema is only checked when the read fails, not on every request. */
    public static function current(): self
    {
        try {
            return self::query()->first() ?? new self(['site_name' => config('app.name')]);
        } catch (QueryException $exception) {
            if (Schema::hasTable((new self)->getTable())) {
                throw $exception;
            }

            return new self(['site_name' => config('app.name')]);
        }
    }

    public function displayName(): string
    {
        return trim((string) $this->site_name) ?: (string) config('app.name');
    }

    public function logoUrl(): ?string
    {
        return $this->assetUrl($this->logo_path);
    }

    public function loginImageUrl(): string
    {
        return $this->assetUrl($this->login_image_path) ?? asset('images/login-default.jpg');
    }

    /** @return list<array{label:string,url:string}> */
    public function linksFor(User $user): array
    {
        $allowedAudiences = match ($user->role) {
            UserRole::Admin => ['all', 'operator', 'admin'],
            UserRole::Operator => ['all', 'operator'],
            default => ['all'],
        };

        return array_values(collect($this->custom_links ?? [])
            ->filter(fn (mixed $link): bool => is_array($link)
                && filled($link['label'] ?? null)
                && in_array($link['audience'] ?? null, $allowedAudiences, true)
                && filter_var($link['url'] ?? null, FILTER_VALIDATE_URL)
                && in_array(parse_url((string) $link['url'], PHP_URL_SCHEME), ['http', 'https'], true))
            ->map(fn (array $link): array => ['label' => (string) $link['label'], 'url' => (string) $link['url']])
            ->values()
            ->all());
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['custom_links' => 'array'];
    }

    private function assetUrl(?string $path): ?string
    {
        return filled($path) ? Storage::disk('public')->url($path) : null;
    }
}
