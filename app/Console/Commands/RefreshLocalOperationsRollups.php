<?php

namespace App\Console\Commands;

use App\Application\Reports\LocalOperationsRollups;
use App\Models\ShipmentMovementObservation;
use App\Models\ShippingBillingEntry;
use App\Models\Store;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class RefreshLocalOperationsRollups extends Command implements Isolatable
{
    protected $signature = 'ops:refresh-local-rollups {--store= : Limit to a store ID} {--start= : Inclusive store-local date} {--end= : Inclusive store-local date}';

    protected $description = 'Rebuild daily local shipment, package weight and return summaries';

    public function handle(LocalOperationsRollups $rollups): int
    {
        $input = ['store' => $this->option('store'), 'start' => $this->option('start'), 'end' => $this->option('end')];
        $validator = Validator::make($input, [
            'store' => ['nullable', 'integer', 'min:1'],
            'start' => ['nullable', 'required_with:end', 'date_format:Y-m-d'],
            'end' => ['nullable', 'required_with:start', 'date_format:Y-m-d', 'after_or_equal:start'],
        ]);
        if ($validator->fails() || ($input['start'] !== null && Carbon::parse($input['start'])->diffInDays(Carbon::parse($input['end'])) >= 31)) {
            $this->error('Provide valid dates spanning at most 31 days.');

            return self::INVALID;
        }
        $stores = Store::query()->when($input['store'] !== null, fn ($query) => $query->whereKey($input['store']));
        $count = 0;
        foreach ($stores->lazyById() as $store) {
            $timezone = $store->shopTimezone();
            $end = Carbon::parse($input['end'] ?? today($timezone)->toDateString(), $timezone)->startOfDay();
            $start = Carbon::parse($input['start'] ?? $end->copy()->subDays(13)->toDateString(), $timezone)->startOfDay();
            $dates = [];
            for ($day = $start; $day->lte($end); $day = $day->copy()->addDay()) {
                $dates[$day->toDateString()] = $day;
            }

            if ($input['start'] === null) {
                $account = ShippingBillingEntry::accountFingerprint($store);
                $changedDeclarations = DB::table('shipment_weight_declarations as declarations')
                    ->join('shipping_billing_entries as bills', function ($join): void {
                        $join->on('bills.store_id', '=', 'declarations.store_id')->on('bills.account_fingerprint', '=', 'declarations.account_fingerprint')
                            ->on('bills.shipment_id', '=', 'declarations.shipment_id')->on('bills.order_id', '=', 'declarations.order_id');
                    })
                    ->where('declarations.store_id', $store->id)->where('declarations.account_fingerprint', $account)
                    ->where('bills.updated_at', '>=', now()->subDays(2));
                $changedDeliveries = ShipmentMovementObservation::query()
                    ->where('store_id', $store->id)
                    ->where('account_fingerprint', ShipmentMovementObservation::accountFingerprint($store))
                    ->where('checked_at', '>=', now()->subDays(2))->toBase();
                $dates += $this->olderDays($changedDeclarations, 'declarations.first_observed_at', $start);
                $dates += $this->olderDays($changedDeliveries, 'delivered_at', $start);
            }

            foreach ($dates as $day) {
                $rollups->refresh($store, $day);
                $count++;
            }
        }
        $this->info("Refreshed {$count} store-day rollups.");

        return self::SUCCESS;
    }

    /** @return array<string, Carbon> */
    private function olderDays(Builder $records, string $timestamp, Carbon $start): array
    {
        $records->where($timestamp, '<', $start->copy()->utc())->oldest($timestamp);
        $dates = [];
        $nextDayStart = null;
        for ($count = 0; $count < 31; $count++) {
            $observedAt = (clone $records)
                ->when($nextDayStart !== null, fn ($query) => $query->where($timestamp, '>=', $nextDayStart))
                ->value($timestamp);
            if ($observedAt === null) {
                break;
            }

            $day = Carbon::parse($observedAt, 'UTC')->setTimezone($start->getTimezone())->startOfDay();
            $dates[$day->toDateString()] = $day;
            $nextDayStart = $day->copy()->addDay()->utc();
        }

        return $dates;
    }
}
