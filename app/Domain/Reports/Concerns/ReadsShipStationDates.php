<?php

namespace App\Domain\Reports\Concerns;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * ShipStation V1 returns dates in Pacific time without an offset (date-only or local date-time); an explicit offset is kept.
 */
trait ReadsShipStationDates
{
    private function shipStationTimestamp(string $date): int|false
    {
        if ($date === '' || strtotime($date) === false) {
            return false;
        }

        try {
            return (new DateTimeImmutable($date, new DateTimeZone('America/Los_Angeles')))->getTimestamp();
        } catch (Throwable) {
            return false;
        }
    }
}
