<?php

namespace App\Application\Operations;

use App\Models\Store;

/**
 * Keeps one operational issue per flagged authorization, so staff can set an owner and due date in issue triage.
 * Unverified rows never open an issue, and never resolve an existing one.
 */
class SyncAuthorizationExposureIssues
{
    private const SOURCE = 'authorization_exposure';

    /** @var array<string, array{string, string}> State => issue title and priority. */
    private const ISSUES = [
        'expired' => ['Payment authorization expired', 'urgent'],
        'shipped_uncaptured' => ['Fulfilled without a successful capture', 'high'],
        'expiring' => ['Payment authorization expiring', 'high'],
        'uncovered' => ['Outstanding amount without a capturable authorization', 'normal'],
    ];

    public function __construct(private readonly RaiseOperationalIssue $issues) {}

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  bool  $complete  Whether every candidate order was read; only then are missing findings resolved.
     * @param  list<array<string, mixed>>  $stillExposed  Findings under the widest warning window. They keep an existing issue open but never create one.
     */
    public function handle(Store $store, array $rows, bool $complete, array $stillExposed = []): void
    {
        $active = [];
        $unverifiedOrders = [];
        foreach ($rows as $row) {
            if (! isset(self::ISSUES[$row['state']])) {
                $unverifiedOrders[] = $row['order_number'];

                continue;
            }
            [$title, $priority] = self::ISSUES[$row['state']];
            $fingerprint = RaiseOperationalIssue::fingerprint(self::SOURCE, $row['order_id'].'|'.$row['transaction_id']);
            $active[] = $fingerprint;
            $this->issues->handle($store, [
                'source_tool' => self::SOURCE, 'fingerprint' => $fingerprint, 'reference' => $row['order_number'],
                'title' => $title.' · '.$row['order_number'], 'priority' => $priority, 'payload' => $row,
            ], reopenIgnored: false, countOncePerDay: true);
        }
        if (! $complete) {
            return;
        }
        foreach ($stillExposed as $row) {
            $active[] = RaiseOperationalIssue::fingerprint(self::SOURCE, $row['order_id'].'|'.$row['transaction_id']);
        }
        foreach ($store->operationalIssues()->where('source_tool', self::SOURCE)->whereIn('reference', $unverifiedOrders)->pluck('fingerprint') as $fingerprint) {
            $active[] = (string) $fingerprint;
        }
        $this->issues->resolveStale($store, self::SOURCE, $active);
    }
}
