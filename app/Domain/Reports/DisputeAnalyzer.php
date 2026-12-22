<?php

namespace App\Domain\Reports;

use App\Domain\Reports\Concerns\NormalizesText;

class DisputeAnalyzer
{
    use NormalizesText;

    /**
     * @param  list<array<string, mixed>>  $disputes
     * @return list<array<string, mixed>>
     */
    public function analyze(array $disputes, int $now): array
    {
        $rows = [];
        foreach ($disputes as $dispute) {
            $due = $this->text($dispute['evidence_due_by'] ?? null);
            $timestamp = $due === '' ? false : strtotime($due);
            $rows[] = $dispute + ['days_until_due' => $timestamp === false ? null : (int) ceil(($timestamp - $now) / 86400)];
        }
        usort($rows, fn (array $a, array $b): int => ($a['days_until_due'] ?? PHP_INT_MAX) <=> ($b['days_until_due'] ?? PHP_INT_MAX));

        return $rows;
    }
}
