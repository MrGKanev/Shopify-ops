# Changelog

All notable changes to this project are documented here. Versions match the git tags.

## [Unreleased]

- **Missing package dimensions** (print queue): a read-only list of the store's open ShipStation orders (awaiting shipment or on hold) whose length, width or height is not entered, zero or unreadable, naming each one. If the orders cannot be read completely, no list is shown. It does not block label creation. Not yet verified against a live account. [ShipStation request for required package dimensions](https://community.shipstation.com/ideas/feature-request-add-package-dimensions-as-automation-rule-criteria-require-dimensions-before-label-creation-5914)

- Inventory Forecast can suggest order quantities from supplier, SKU and inbound stock settings (Settings → Replenishment, with CSV import for SKUs). [Shopify discussion on Stocky alternatives](https://community.shopify.com/t/stocky-alternative-recommendation/553677)

### Added

- **MCP archive freshness.** The archive refresh status tool reports the oldest and newest last-observed timestamps for accessible catalog and current Klaviyo authorization records, helping operators evaluate freshness during the local archive pilot. [MCP local data operating guide](docs/mcp-local-data-roadmap.md).
- **Financial finding reviews.** Operators can mark individual Sales to Payments Reconciliation findings as reviewed. A changed evidence fingerprint makes the finding open on a subsequent run. [Shopify discussion on reconciling returns](https://community.shopify.com/c/accounting-and-taxes/anyone-else-notice-that-the-new-returns-system-breaks-all-of/m-p/2497084).
- **Financial event period.** Review up to 31 store-local days by event date. Accessible order candidates, Shopify Payments balance movements, and payouts have separate coverage and currency totals. Shopify Payments events are discovered independently of order creation dates. Verify coverage on a live store. [Shopify Payments date filters](https://shopify.dev/docs/api/admin-graphql/2026-07/objects/ShopifyPaymentsAccount).
- **Packaging recipes.** Set material quantities per package type and estimate usage from confirmed, unambiguous single-package label links. The stock ledger continues to show confirmed movements. [ShipStation packaging inventory request](https://community.shipstation.com/ideas/add-inventory-tracking-for-packaging-materials-4540/index2.html).

- **Local MCP archive and operational history.** Archive approved Shopify Catalog observations and Klaviyo aggregates, resume refreshes from saved checkpoints, and show local order timelines and catalog and shipment changes. [Catalog and Klaviyo archive PR #38](https://github.com/MrGKanev/Shopify-ops/pull/38), [local timelines and refresh recovery PR #39](https://github.com/MrGKanev/Shopify-ops/pull/39).
- **Warehouse receipt and package evidence.** Return/RMA compares independently recorded physical receipts with Shopify restocks by return line and location. Package weight reconciliation compares measured, declared, and billed values where evidence is available. [Warehouse receipts PR #39](https://github.com/MrGKanev/Shopify-ops/pull/39), [package reconciliation PR #40](https://github.com/MrGKanev/Shopify-ops/pull/40), [merchant reports of accidental restocks](https://community.shopify.com/t/please-please-please-disable-default-restock-item-its-so-fustrating/45529?page=2).
- **MCP rollups and archive maintenance.** Show daily and weekly local shipment coverage, delivery counts, daily SLA snapshots, and archive coverage. Rebuild affected older days when recent billing updates or shipment checks supply late evidence. Configure separate retention periods and preview direct and cascading expiry before pruning. [MCP local data audit and operating guide](docs/mcp-local-data-roadmap.md).
- Stores can connect with a Dev Dashboard app's client ID and secret: short-lived Shopify tokens are requested and renewed automatically. Existing access tokens keep working. Run `php artisan migrate` when deploying.
- The drift check reads all fulfillment orders of heavily split orders (up to about 100) instead of reporting them as unknown.
- Customs readiness shows the price paid after discounts next to the original price and flags a declared value that matches neither the unit price nor the line total paid. [ShipStation request for discounted declared values](https://community.shipstation.com/ideas/apply-item-discount-o-customs-value-fields-4258)
- Split-shipping preparation: the drift check ignores parts the customer collects or buys in store; orders with several shipping methods list all of them in the SLA report and in the ShipStation requested service.
- **Packaging materials** (Manage): a per-store list of boxes, mailers and other consumables with a ledger per location (opening count, receipts, confirmed usage, adjustments, physical counts, reversals), a low-stock threshold and reorder suggestion, and a usage and reconciliation report with CSV export. Stock changes only through confirmed entries; Shopify inventory is never touched. Run `php artisan migrate` when deploying. [ShipStation packaging inventory request](https://community.shipstation.com/ideas/add-inventory-tracking-for-packaging-materials-4540/index2.html)
- Packaging low-stock thresholds and reorder targets are judged per location; the material values are defaults that a location can replace.
- Static analysis now covers all of `app/`.
- **Sales to Payments Reconciliation** report: a read-only bridge for one order between sales and sale reversals, returns and exchanges, store credit and gift cards, payments, refunds, Shopify Payments fees and payouts, each on its own event date and currency, with pending, unmatched and unsupported records listed separately and a formula-safe CSV export. Differences are review findings; nothing is corrected. Needs order, return and Shopify Payments read permissions. Not yet verified against a live store. [Shopify discussion on reconciling returns](https://community.shopify.com/c/accounting-and-taxes/anyone-else-notice-that-the-new-returns-system-breaks-all-of/m-p/2497084)
- **Pre-shipment drift check**: operators can mark a difference as reviewed. It stays out of "Orders that need review" until the difference changes; unknown results cannot be marked. Run `php artisan migrate` when deploying.
- The drift check can continue past the oldest 50 open orders, one batch of 50 at a time.
- **Authorization Exposure** report (Fulfillment): a read-only worklist of payment authorizations that expired or near the expiry Shopify records on the transaction, fulfilled orders without a successful capture and outstanding amounts with no capturable authorization. Renewals and partial captures are accounted for, currencies stay separate, unknown data shows as unverified, and manual payments, payment terms and gift cards are not blanket-flagged. Verified findings appear in issue triage; CSV export included. Nothing is captured, cancelled or held. Optional `read_payment_terms` Shopify scope. [Shopify request for expiring authorization alerts](https://community.shopify.com/t/hold-fulfillment-orders-when-a-payment-authorization-expires/584668)

### Changed

- **Automatic audits run from Report schedules.** The per-store "Run the core audit automatically every day" setting and its separate job table are replaced by a Run Audit report schedule. The migration creates a daily UTC schedule at the stored time, covering the last 31 days through today, owned by the store's first administrator; stores without an administrator get a paused schedule. Manually queued audits and the Job Queue page use report runs. The missed-audit alert now watches enabled Run Audit schedules. Run `php artisan migrate` when deploying.
- Internal clean-up: report runs use a status enum, report controllers share date-range and CSV export handling, reports without input share one request class, local MCP tools share store, operator and token checks, and text normalization uses one helper. `brick/math`, already used for exact amounts, is now a direct dependency.

### Fixed

- A broken ShipStation response to the date-range, awaiting-shipment and active order reads (Run Audit and other reports) is now an error instead of fewer or no orders.
- **Daily report digest recovery.** A database outbox records each store day and recipient before dispatch. Scheduled recovery resumes unfinished work, duplicate jobs cannot send again once delivery starts, and ambiguous deliveries are surfaced for review. Existing daily markers still suppress repeat sends. Verified with database and Redis queues. Run `php artisan migrate` when deploying. [December 4 test review follow-ups](TODO.md#follow-up-tasks-from-the-2026-12-04-test-review), [digest recovery guide](docs/operations.md#daily-report-digest-recovery).
- A direct push to ShipStation that is answered without an order ID is now recorded as failed and reported to the operator, not as a success.
- Bulk ignore rejects malformed order numbers with a validation error instead of failing with a server error.

### Tests

- Added regression coverage for carrier claim payment precision and evidence fields, and for duplicate columns or unsupported sorting in pick-list templates. Rejected requests leave payments and saved templates intact. [December 4 test review follow-ups](TODO.md#follow-up-tasks-from-the-2026-12-04-test-review).

- Added regression coverage for duplicate order numbers after remediation input normalization, rejected remediation confirmations, and billing review updates that omit a refund due date. Rejected requests leave drafts and billing records intact and dispatch no remediation work. [December 4 test review follow-ups](TODO.md#follow-up-tasks-from-the-2026-12-04-test-review).

- Added rejection coverage for package measurements, rate quote conditions and selection, workflow deadlines and escalation, stock movement quantities, ignored-order CSV uploads, and inbound stock quantities and dates. The tests verify that rejected requests leave records and dispatch state intact. [December 4 test review follow-ups](TODO.md#follow-up-tasks-from-the-2026-12-04-test-review).

## [3.1.0] - 2026-10-28

### Added

- **Pre-shipment drift check** (print queue): compares the oldest 50 open ShipStation orders with the quantities Shopify still needs shipped, read from fulfillment orders per SKU. Open ShipStation orders sharing a number are summed, so valid partial and split orders are not compared with the whole original order. Reports items ShipStation would still ship that Shopify no longer needs, items Shopify still needs that ShipStation lacks, cancelled orders, and shipping address differences (formatting changes are separated from substantive ones such as a dropped second address line). Re-check flags for weight/package and customs appear when items differ. Orders that cannot be read completely, are ambiguous or lack SKUs are shown as unknown, never as a match.
- **Order consolidation review** (print queue): lists open orders from the same customer, recipient and full destination that could ship together, with per-order allocations, a configurable waiting window, ship-from/service/confirmation matching, and explicit reasons for every excluded order. Orders with paid shipping, customs data, insurance, gift or special handling stay out until marked reviewed; operators can also exclude an order (saved per store). Optional savings use two operator-entered cost assumptions, never guessed package sizes. CSV export included. Nothing is merged, held or delayed.
- **Import freshness** (issue triage): ages the expected-but-absent orders found by Run Audit against a per-store grace window (default 6 hours, 1-720), shows the latest and last successful audit, and can read the ShipStation refresh status on request, displayed as reported and never used to label a connection failed. A single alert per store is raised through the existing operational alerts while orders stay absent beyond the window; quiet stores never alert.
- **Billing cost benchmarks** on the Shipping Billing Audit: observed cost per SKU set and service in each currency with label count, sample size and coverage, median, mean, min and max, a small-sample marker and the source shipment IDs. Only single-charge, single-identity labels are sampled, and a mixed basket's postage is never attributed to one SKU.

### Changed

- `OrderChannelComparator` gained `addressDifferences()`, reused by the drift check.
- The admin appearance test reads the expected version from `package.json` instead of a hard-coded number.

### Fixed

- Import-freshness ages are never negative when a first-seen time is ahead of the clock.

## [3.0.0] - 2026-10-27

The legacy PHP system was replaced by a Laravel application (cutover on 2026-09-15). Everything below is new since 2.2.0.

### Added

- **Pick lists** for ShipStation batches in the print queue: saved column, sort and size templates (including an extra-large preset), SKU and variant aggregation, per-order allocations, natural bin sorting, printable output and CSV. Saved snapshots keep a pick list as generated (no customer data, at most 50 per store) and can be reprinted, exported or deleted without asking ShipStation again.
- **Customer context** during fulfillment: verified first/repeat status, prior order count, VIP and milestone tiers, prior purchases of the order's SKUs, saved per-store filters, matching-rule explanations, and an optional line on the packing slip and pick list. Incomplete history shows "unknown", never "first".
- **Operational fields**: per-store aliases for Shopify order metafields and ShipStation customField1-3, required flags, a worklist with missing/unreadable states, saved filters, findings, line-item CSV export, and opt-in columns in the no-tracking, on-hold and shipped-unfulfilled CSVs.
- **Carrier claims** register: unique provider and reference per store, manually verified dates, evidence links and uploaded documents (PDF/JPG/PNG/WebP), communication notes, follow-up reminders, separate goods and postage amounts (requested, approved, received), links to billing credits and existing issues, deadline policies, and CSV export. The weekly `claims:prune-orphan-files` command (with `--dry-run`) removes orphaned evidence files.
- Store reporting workflows, financial and product sync audit reports, delivery exception monitoring and retries, order remediation and webhook tooling, opt-in ShipStation V1 synchronization monitoring, and Shopify/ShipStation API health checks.
- Queued report runs with persisted results, shared API throttling, and bulk ignore in report views.
- Fortify two-factor authentication, password reset, an expanded command palette, and configurable branding with dashboard insights.
- Queued admin backup restore, an installer, operational health and issue triage, and consolidated admin diagnostics and notifications.
- Date-range filter for run logs and composite `push_logs` indexes; cached ShipStation customs reference data and Shopify metafield definitions.
- Complete Bulgarian UI translation, including validation attributes, plural flash messages and number/date formatting.

### Changed

- Reports share one queued `ReportController` base and one `ScanResult` DTO; duplicated request, authorization and store-resolution code was consolidated.
- PHPStan raised to level 8; tests can run in parallel.
- Dependencies updated, including PHPUnit 13 and patched Vite audit advisories.
- Documentation restructured for the Laravel app.

### Fixed

- Carrier claim evidence files are now removed when a claim or store is deleted.
- Pick list CSV export no longer relies on an untyped default column that could return an array.
- Two audit false-negative/false-positive bugs.
- The dashboard 7-day audit chart.

### Security

- Application security hardening, `dev-login` restricted to loopback requests, and login throttling.

## [2.2.0] - 2026-09-04

Google login, security hardening, SQLite state, and static analysis.

## [2.1.0] - 2026-08-25

Audit table in `docs/tools.md` is generated from `ToolRegistry`.

## [1.9.0] - 2026-07-23

## [1.8.0] - 2026-06-27

Login page redesign; dashboard 7-day audit trend chart, cache status panel with flush, and push statistics.

## [1.5.0] - 2026-06-09

Date-range partial and search input.

## [1.4.0] - 2026-06-03

Cache and page loader update.
