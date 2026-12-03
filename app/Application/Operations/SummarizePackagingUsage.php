<?php

namespace App\Application\Operations;

use App\Models\PackagingEntry;
use App\Models\Store;
use Illuminate\Support\Carbon;

class SummarizePackagingUsage
{
    /**
     * Reconciliation per material and location: start + opening + received - used + adjusted + count difference = end.
     * A reversal counts against the type of the entry it cancels.
     *
     * @return list<array{material: string, unit: string, location: string, start: int, opening: int, received: int, used: int, adjusted: int, count_difference: int, end: int}>
     */
    public function handle(Store $store, Carbon $from, Carbon $to, ?int $materialId = null, ?string $location = null): array
    {
        $entries = $store->packagingEntries()->with(['material', 'reversedEntry'])
            ->when($materialId !== null, fn ($query) => $query->where('packaging_material_id', $materialId))
            ->when($location !== null, fn ($query) => $query->where('location', $location))
            ->whereDate('occurred_on', '<=', $to)
            ->lazyById(500);

        $rows = [];
        foreach ($entries as $entry) {
            $key = $entry->packaging_material_id.'|'.$entry->location;
            $row = $rows[$key] ?? ['material' => $entry->material->name, 'unit' => $entry->material->unit, 'location' => $entry->location, 'start' => 0, 'opening' => 0, 'received' => 0, 'used' => 0, 'adjusted' => 0, 'count_difference' => 0, 'end' => 0];
            $row['end'] += $entry->quantity;
            if ($entry->occurred_on->lt($from)) {
                $row['start'] += $entry->quantity;
            } else {
                match ($entry->reversedEntry->type ?? $entry->type) {
                    PackagingEntry::OPENING => $row['opening'] += $entry->quantity,
                    PackagingEntry::RECEIPT => $row['received'] += $entry->quantity,
                    PackagingEntry::USAGE => $row['used'] -= $entry->quantity,
                    PackagingEntry::COUNT => $row['count_difference'] += $entry->quantity,
                    default => $row['adjusted'] += $entry->quantity,
                };
            }
            $rows[$key] = $row;
        }
        $rows = array_values($rows);
        usort($rows, fn (array $a, array $b): int => [$a['material'], $a['location']] <=> [$b['material'], $b['location']]);

        return $rows;
    }
}
