<?php

namespace App\Domain\Reports;

/**
 * Deterministic reorder quantity from 30 days of sales. It suggests; it never orders.
 */
class ReplenishmentCalculator
{
    private const int SALES_WINDOW_DAYS = 30;

    /**
     * @param  array{lead_time_days: int, safety_days: int, cover_days: int, minimum_quantity: int|null, case_pack: int|null}  $settings
     * @param  list<array{quantity: int, expected_on: string}>  $inbound
     * @return array{needed: int, inbound_counted: int, inbound_later: int, inbound_overdue: int, quantity: int}
     */
    public function calculate(int $sold, int $stock, array $settings, array $inbound, string $today): array
    {
        $horizon = $settings['lead_time_days'] + $settings['safety_days'] + $settings['cover_days'];
        $needed = intdiv($sold * $horizon + self::SALES_WINDOW_DAYS - 1, self::SALES_WINDOW_DAYS);
        $arrivesBy = date('Y-m-d', (int) strtotime($today.' +'.($settings['lead_time_days'] + $settings['safety_days']).' days'));

        $counted = $later = $overdue = 0;
        foreach ($inbound as $delivery) {
            if ($delivery['expected_on'] < $today) {
                $overdue += $delivery['quantity'];
            } elseif ($delivery['expected_on'] <= $arrivesBy) {
                $counted += $delivery['quantity'];
            } else {
                $later += $delivery['quantity'];
            }
        }

        $quantity = max(0, $needed - $stock - $counted);
        if ($quantity > 0) {
            $quantity = max($quantity, $settings['minimum_quantity'] ?? 0);
            $pack = max(1, $settings['case_pack'] ?? 1);
            $quantity = intdiv($quantity + $pack - 1, $pack) * $pack;
        }

        return ['needed' => $needed, 'inbound_counted' => $counted, 'inbound_later' => $later, 'inbound_overdue' => $overdue, 'quantity' => $quantity];
    }
}
