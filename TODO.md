# Community-backed opportunities

Research refreshed: 2026-12-03 (tasks #4 and #6 were last researched 2026-10-25). The December pass read the ShipStation API release notes, three pages (about 60 of 2,635 ideas, "recently active" order) of ShipStation ideas, and Shopify changelogs and selected threads; it is not a most-voted ranking, and Shopify like counts were not available. Replaces the completed reporting backlog; existing implementations remain in place.

Priority combines demonstrated demand, fit with this operations app, and work not already covered here. Counts come from publicly indexed community pages retrieved during research, not a live leaderboard. Votes, replies, post numbers and views are different signals; replies can include staff and vendors. This shortlist does not claim to rank every community request.

Every added feature must retain direct community-source links, its observed demand signal, the native-capability check and the concrete gap we intend to address. Keep these references with the task when it is implemented; do not replace them with a generic forum homepage.

| ID | New work | Demand signal | Priority |
| --- | --- | --- | --- |
| 18 | Missing package dimensions before label creation | [2 votes / 4 replies](https://community.shipstation.com/ideas/feature-request-add-package-dimensions-as-automation-rule-criteria-require-dimensions-before-label-creation-5914) | P3 / weak demand |
| 4 | Independent receipt/restock reconciliation discovery | Repeated merchant requests through post #32 in April 2026 | P2 / independent evidence required |

## Repository coverage review — 2026-10-24

Reviewed routes, controllers, domain logic, Shopify queries, models/migrations, Blade screens and related tests in the current working tree, including uncommitted implementations. No task below is fully implemented end to end as specified. Most have substantial existing foundations; build only the remaining scope. This verifies local implementation, not production activation or live API access.

| ID | Already implemented here | Actual remaining scope / disposition |
| --- | --- | --- |
| 18 | Package weight comparison and the print queue exist. | No missing-dimension worklist. |
| 4 | [ShopifyReturns](app/Integrations/Shopify/ShopifyReturns.php) already fetches reverse lines, dispositions, quantities and locations; [ReturnExceptionAnalyzer](app/Domain/Reports/ReturnExceptionAnalyzer.php) checks approvals, received/unprocessed quantities and unfinished exchanges. | Discovery only: establish independent receipt evidence plus refund/restock joins. Current RESTOCKED dispositions count as receipt evidence, so they cannot independently prove a premature restock. Do not rebuild receipt collection or deadline checks. |


## 18. Missing package dimensions before labels

- [ ] Validate need, then list open ShipStation orders with missing or zero dimensions in the print queue.
  - Demand: [Package dimensions as automation criteria](https://community.shipstation.com/ideas/feature-request-add-package-dimensions-as-automation-rule-criteria-require-dimensions-before-label-creation-5914), 2 votes / 4 replies, Under Review.
  - Native check: confirm current automation criteria and required-field settings. This app cannot block label creation.

## 4. Independent receipt/restock reconciliation discovery

Deferred (2026-12-04): there is no independent receipt source yet. Revisit when one exists.

- [ ] Establish an independent receipt source and reliable refund/restock/variant/location joins before proposing a discrepancy detector. Extend existing Return/RMA only if that evidence can identify conflicting restock quantities or reviewed dispositions. Receipt/disposition collection and processing deadlines already exist.
  - Demand: [Disable default “restock item”](https://community.shopify.com/t/please-please-please-disable-default-restock-item-its-so-fustrating/45529?page=2): repeated merchant requests in February–April 2026, through **post #32**. Merchants describe overselling after accidental restocks. Post count is not a vote count.
  - Our app cannot change Shopify admin's checkbox default. Existing Return/RMA already treats valid PROCESSING_REQUIRED, RESTOCKED and NOT_RESTOCKED dispositions with a location as receipt evidence. A mistaken RESTOCKED event could therefore satisfy both sides of a naive check. This proposal needs evidence independent of that event, not another receipt flag derived from it.
  - The refund normalizers currently omit restock type/location details, while the return collector already fetches dispositions/locations. Verify the missing join and independent evidence rather than recollecting existing data. Missing evidence means “unverified”, not proof of error. Keep cancellation/unfulfilled restocks distinct from physical returns.
  - Done when findings link source events and staff can record a reviewed disposition. Start read-only; inventory corrections require a separately reviewed workflow.

#4 and #18 need validated demand first.

Out of scope: customer-facing portals and other customer-facing pages. This is an internal operations app.

## Follow-up tasks from the 2026-12-04 test review

The review had no coverage tool; it went by test references and manual reading.

- [ ] Validation tests per Form Request: added targeted boundary and malformed-input tests across reports, settings, orders, claims, billing and inventory; individual rules and combinations are not yet exhaustively covered.
- [x] Review health checks (`app/Application/Health`) for failure paths.
- [x] Review backup, restore and verify commands. SQLite restore must run with other database processes stopped; a later file-write failure can still leave a partially restored backup.
- [x] Review the installer (`InitialApplicationInstaller`, `ops:install`, `/install`).
- [x] Review middleware (active store, installation authorization, session revocation, security headers).
- [x] Deepen tests for sales reconciliation, authorization exposure and customs declared value; live integration verification remains open below.
- [x] ShipStation reads reject missing lists or page counts for order lookup, order shipments, and unscoped shipment and voided-shipment reads; live API verification remains open.
- [ ] Recover report digest claims after a process stops between claiming a day and dispatching its job, without duplicating partially queued notifications.

## Open verification and follow-ups

Built features are recorded in [CHANGELOG.md](CHANGELOG.md). Still open:

- Sales to Payments Reconciliation ([demand](https://community.shopify.com/c/accounting-and-taxes/anyone-else-notice-that-the-new-returns-system-breaks-all-of/m-p/2497084)): verify on a live store (sale-record signs, store-credit and gift-card gateways, ledger date filter, permissions, query cost). No date-range or bulk run, saved review state, or Order Contribution costs and labels; disputes or adjustments dated outside the payment windows can be missed.
- Authorization Exposure ([demand](https://community.shopify.com/t/hold-fulfillment-orders-when-a-payment-authorization-expires/584668)): verify on a live store. Shopify returns authorization expiry only to Plus stores; no scheduled runs or alerts; pending and partially refunded orders are not read; orders older than 60 days need `read_all_orders`.
- Packaging materials ([demand](https://community.shipstation.com/ideas/add-inventory-tracking-for-packaging-materials-4540/index2.html)): no package-to-material recipes or shipment-derived usage estimates.
- ShipStation refresh status: implemented from documentation, not verified against a live account.
- Replenishment suggestions ([demand](https://community.shopify.com/t/stocky-alternative-recommendation/553677)): store totals only (no per-location view), inbound stock entered by hand, 30-day sales rate not corrected for out-of-stock days.
- Order consolidation savings use operator-entered cost assumptions, not live carrier rate quotes.
- The pre-shipment drift check covers one batch of 50 open orders per run.
- Shipped-benchmark cohorts have no destination or unit-quantity data in the billing import.
- New fulfillment model ([announcement](https://community.shopify.dev/t/the-next-generation-of-fulfillment-is-coming-what-you-need-to-know/35960), default from July 2027): code was reviewed and adjusted, but nothing was run on a preview development store. Remediation fulfillment still requires exactly one fulfillable fulfillment order. Re-check [exclusive timestamp filters](https://shopify.dev/changelog/posts/exclusive-timestamp-filters) when moving past API version 2026-07.
- Customs declared value ([demand](https://community.shipstation.com/ideas/apply-item-discount-o-customs-value-fields-4258)): confirm against a live account whether ShipStation row values are per unit or per row. Comparison covers only a single item with a single USD declaration row.
- Shopify client credentials ([documentation](https://shopify.dev/docs/apps/build/authentication-authorization/client-credentials-grant)): not tried against a live Dev Dashboard app. They work only for stores in the app's organization. The first-install wizard still asks for an access token, and webhook signing still uses the separately entered secret.
