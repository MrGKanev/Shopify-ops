<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Keeps the indexed digits-only copy of order_number in sync so global search can match
 * order numbers that contain separators or prefixes (for example "SO-10-01").
 */
trait HasOrderNumberDigits
{
    public const ORDER_NUMBER_DIGITS_LENGTH = 64;

    public static function bootHasOrderNumberDigits(): void
    {
        static::saving(function (Model $model): void {
            $model->setAttribute('order_number_digits', static::orderNumberDigits($model->getAttribute('order_number')));
        });
    }

    public static function orderNumberDigits(mixed $orderNumber): string
    {
        $digits = preg_replace('/\D+/', '', is_scalar($orderNumber) ? (string) $orderNumber : '') ?? '';

        return substr($digits, 0, self::ORDER_NUMBER_DIGITS_LENGTH);
    }

    /**
     * Rows whose order-number digits contain the searched digits, or are contained in them.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function whereOrderNumberDigitsOverlap(Builder $query, string $digits): void
    {
        $contains = match ($query->getModel()->getConnection()->getDriverName()) {
            'pgsql' => 'strpos(?, order_number_digits) > 0',
            'sqlsrv' => 'charindex(order_number_digits, ?) > 0',
            default => 'instr(?, order_number_digits) > 0',
        };

        $query->where(fn (Builder $inner) => $inner
            ->where('order_number_digits', 'like', '%'.$digits.'%')
            ->orWhere(fn (Builder $reverse) => $reverse->where('order_number_digits', '!=', '')->whereRaw($contains, [$digits])));
    }
}
