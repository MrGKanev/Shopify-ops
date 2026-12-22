<?php

namespace App\Domain\Reports\Concerns;

/**
 * Reads untrusted API values as trimmed text; anything that is not a scalar becomes empty.
 */
trait NormalizesText
{
    private function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function nullableText(mixed $value): ?string
    {
        $text = $this->text($value);

        return $text === '' ? null : $text;
    }
}
