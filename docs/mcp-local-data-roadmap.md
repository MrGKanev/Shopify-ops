# Local MCP data

## Archive and access

- **Shopify Catalog.** The archive stores selected product and variant observations for shops enabled through `SHOPIFY_CATALOG_ARCHIVE_STORES`. Local lookup supports SKU and variant ID. A product's absence from search results does not establish that it was removed. [Shopify Catalog](https://shopify.dev/docs/agents/catalog)
- **Klaviyo.** The archive stores campaign and flow metadata and aggregate metrics by OAuth authorization. Individual profiles and recipient activity stay out of the archive. Reports are comparable when their account, scope, grouping, period, currency, time zone, metric, and attribution are compatible. [Klaviyo Reporting API](https://developers.klaviyo.com/en/reference/reporting)
- **Operational history.** Local MCP tools show order timelines, data freshness, and catalog and shipment transitions. Transition history starts with the first recorded transition. Earlier catalog versions cannot reliably reconstruct intermediate changes.
- **Returns and packages.** Local warehouse receipts are reconciled with Shopify RESTOCKED dispositions by return line and location. Discrepancies with supporting evidence can be reviewed in an operational case. Where package evidence is sufficient, the reconciliation compares measured, declared, and billed weights.

## Refresh and retention

`MCP_ARCHIVE_REFRESH_PROFILES` is a JSON list with `connection_id`, `target` (Shopify shop slug or Klaviyo account), `tool`, `arguments`, and `interval_hours`. The list is empty by default. Catalog search refreshes process one page per run. Observations and the checkpoint are saved in one transaction. Invalid pagination metadata produces `schema_mismatch`. An account change or loss of access prevents the page from being saved.

| Command | Purpose |
| --- | --- |
| `php artisan mcp:refresh-archive --status` | Shows configured profile status and the last successful run. The `archive-refresh-status-tool` also shows recent attempts, pending pages, and the number of observations the operator can access. Its `observation_freshness` gives the oldest and newest last-observed timestamps for accessible catalog and current Klaviyo authorization records, or null when none are accessible. These bounds do not establish completeness or that all records are current. |
| `php artisan mcp:refresh-archive --backfill=0` | Restarts profile 0. Subsequent pages resume on the configured schedule. |
| `php artisan mcp:refresh-archive --reindex` | Populates the SKU and variant ID index for existing observations. |
| `php artisan mcp:refresh-archive --preview-retention` | Counts records directly eligible for deletion and separately counts additional catalog transitions that would be deleted along with their observations. |

`MCP_ARCHIVE_RETENTION_DAYS` defaults to 365 days from the last observation. `MCP_ARCHIVE_ATTEMPT_RETENTION_DAYS` can set a separate retention period for completed attempts. Pruning the attempt journal preserves the checkpoint and the last successful run.

`MCP_ARCHIVE_CATALOG_TRANSITION_RETENTION_DAYS`, `MCP_ARCHIVE_SHIPMENT_TRANSITION_RETENTION_DAYS`, and `MCP_ARCHIVE_DAILY_ROLLUP_RETENTION_DAYS` are optional. Deleting a linked catalog observation can also delete a transition. Preview the counts before enabling separate retention periods.

## Operational rollups

- `ops:refresh-local-rollups` refreshes the last 14 store-local calendar days. For billing entries updated within the last two days and deliveries observed in checks within that same window, it refreshes up to 31 distinct older days per store for each source. To rebuild an explicit range of up to 31 days, use `--store=ID --start=YYYY-MM-DD --end=YYYY-MM-DD`.
- `local-operations-trends-tool` compares two completed periods of equal length. Daily and weekly shipment summaries show local coverage. Checks are counted by label and day, observed deliveries by delivery date, and weights by the date the declaration was first observed locally.
- For each day, the rollup shows the latest completed and saved SLA report with its order date range, threshold, number of orders scanned, and number at or above the threshold. Reports with overlapping date ranges are shown separately.

## Open verification

- **Live-account pilot.** Confirm the Shopify Catalog and Klaviyo response formats and the completeness of ShipStation observations. Before expanding the refresh schedule, measure archive size, external request volume, freshness, incomplete scopes, and the share of requests served locally.
- **Ideas to evaluate after the pilot.** Assess whether tracking webhooks, inventory history by location, or additional rollups are needed. A WMS, 3PL, helpdesk, or billing connector is worth piloting when it supplies a missing fact, has a reliable key for matching records, and has confirmed access for the pilot store.
