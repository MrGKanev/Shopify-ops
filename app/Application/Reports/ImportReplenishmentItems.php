<?php

namespace App\Application\Reports;

use App\Models\ReplenishmentItem;
use App\Models\Store;
use App\Models\Supplier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use League\Csv\Reader;

class ImportReplenishmentItems
{
    public const array HEADERS = ['sku', 'supplier', 'minimum_quantity', 'case_pack', 'lead_time_days', 'safety_days', 'cover_days'];

    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'sku' => ['required', 'string', 'max:255', 'regex:/^[^\x00-\x1F\x7F]+$/u'],
            'minimum_quantity' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'case_pack' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:730'],
            'safety_days' => ['nullable', 'integer', 'min:0', 'max:730'],
            'cover_days' => ['nullable', 'integer', 'min:0', 'max:730'],
        ];
    }

    /** All rows are validated before any is saved. Returns the number of SKUs saved. */
    public function handle(Store $store, string $content): int
    {
        if (! mb_check_encoding($content, 'UTF-8')) {
            throw ValidationException::withMessages(['file' => __('Use a UTF-8 CSV file.')]);
        }
        $reader = Reader::fromString(str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content);
        $reader->setEscape('');
        $suppliers = $store->suppliers()->get()->keyBy('name_key');
        $header = null;
        $rows = [];
        foreach ($reader->getRecords() as $offset => $values) {
            if ($header === null) {
                $header = array_map(fn (?string $value): string => trim($value ?? ''), $values);
                if (array_diff($header, self::HEADERS) !== [] || array_diff(self::HEADERS, $header) !== [] || count($header) !== count(self::HEADERS)) {
                    throw ValidationException::withMessages(['file' => __('CSV columns must be exactly: :columns', ['columns' => implode(', ', self::HEADERS)])]);
                }

                continue;
            }
            if (count($values) !== count($header) || count($rows) >= 2000) {
                throw ValidationException::withMessages(['file' => __('Use at most 2000 complete rows with exactly the template columns.')]);
            }
            $row = array_combine($header, array_map(fn (?string $value): ?string => trim($value ?? '') === '' ? null : trim((string) $value), $values));
            $supplier = $suppliers->get(Supplier::nameKey((string) $row['supplier']));
            $validator = Validator::make($row, self::rules());
            $error = match (true) {
                $validator->fails() => (string) $validator->errors()->first(),
                $supplier === null => __('Unknown supplier. Add it first.'),
                isset($rows[ReplenishmentItem::skuKey((string) $row['sku'])]) => __('The SKU appears more than once.'),
                default => null,
            };
            if ($error !== null) {
                throw ValidationException::withMessages(['file' => __('CSV row :row: :message', ['row' => $offset + 1, 'message' => is_string($error) ? $error : ''])]);
            }
            unset($row['supplier']);
            $rows[ReplenishmentItem::skuKey((string) $row['sku'])] = $row + ['supplier_id' => $supplier->id];
        }
        if ($rows === []) {
            throw ValidationException::withMessages(['file' => __('The file contains no SKUs.')]);
        }

        DB::transaction(function () use ($store, $rows): void {
            foreach ($rows as $key => $row) {
                $store->replenishmentItems()->updateOrCreate(['sku_key' => $key], $row);
            }
        });

        return count($rows);
    }
}
