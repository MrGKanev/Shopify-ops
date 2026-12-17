# Local MCP data

See the [local MCP data documentation](docs/mcp-local-data-roadmap.md) for settings, limitations, and remaining live-account checks.

# Community-backed opportunities

Research refreshed: 2026-12-03 (tasks #4 and #6 were last researched 2026-10-25). The December pass read the ShipStation API release notes, three pages (about 60 of 2,635 ideas, "recently active" order) of ShipStation ideas, and Shopify changelogs and selected threads; it is not a most-voted ranking, and Shopify like counts were not available. Replaces the completed reporting backlog; existing implementations remain in place.

Priority combines demonstrated demand, fit with this operations app, and work not already covered here. Counts come from publicly indexed community pages retrieved during research, not a live leaderboard. Votes, replies, post numbers and views are different signals; replies can include staff and vendors. This shortlist does not claim to rank every community request.

Every added feature must retain direct community-source links, its observed demand signal, the native-capability check and the concrete gap we intend to address. Keep these references with the task when it is implemented; do not replace them with a generic forum homepage.

| ID | New work | Demand signal | Priority |
| --- | --- | --- | --- |
| 4 | Validate local receipt/restock reconciliation | Repeated merchant requests through post #32 in April 2026 | P2 / store pilot |

## 4. Validate local receipt/restock reconciliation

The local warehouse receipt register supplies physical evidence independent of Shopify. Return/RMA compares receipts with Shopify RESTOCKED dispositions by return line and location and can open a review case that links the evidence. Stores without local receipt evidence remain unverified.

- [ ] Validate the joins, location mapping and review workflow on a store that records local receipts. Keep cancellations and unfulfilled restocks distinct from physical returns. Evaluate refund-side joins if the pilot shows a gap.
- Demand comes from repeated February–April 2026 merchant reports of overselling after accidental restocks, through post #32. Shopify controls the default checkbox in its admin. [Disable default “restock item”](https://community.shopify.com/t/please-please-please-disable-default-restock-item-its-so-fustrating/45529?page=2)

Out of scope: customer-facing portals and other customer-facing pages. This is an internal operations app.

## Follow-up tasks from the 2026-12-04 test review

The review had no coverage tool; it went by test references and manual reading.

- [ ] Extend Form Request validation coverage for individual rules and input combinations. [Completed coverage and digest recovery](CHANGELOG.md#unreleased).

## Open verification and follow-ups

Built features are recorded in [CHANGELOG.md](CHANGELOG.md). Still open:

- Missing package dimensions ([demand](https://community.shipstation.com/ideas/feature-request-add-package-dimensions-as-automation-rule-criteria-require-dimensions-before-label-creation-5914)): verify on a live account how unset dimensions are returned (the API documentation does not say). ShipStation's native automation and required-field settings were not checked. Orders awaiting payment are not read.
- Sales to Payments Reconciliation ([demand](https://community.shopify.com/c/accounting-and-taxes/anyone-else-notice-that-the-new-returns-system-breaks-all-of/m-p/2497084)): verify on a live store (sale-record signs, store-credit and gift-card gateways, ledger date filter, permissions, query cost). Verify the bounded event-period report on a live store, including the updated-order candidate search and Payments event filters. Order Contribution costs and labels remain separate. The single-order view can miss ledger adjustments outside its payment windows.
- Authorization Exposure ([demand](https://community.shopify.com/t/hold-fulfillment-orders-when-a-payment-authorization-expires/584668)): verify on a live store. Shopify returns authorization expiry only to Plus stores; no scheduled runs or alerts; pending and partially refunded orders are not read; orders older than 60 days need `read_all_orders`.
- Packaging materials ([demand](https://community.shipstation.com/ideas/add-inventory-tracking-for-packaging-materials-4540/index2.html)): validate expected usage from package recipes against a warehouse that confirms label links. Estimates currently use confirmed single-package links and current recipes.
- ShipStation refresh status: implemented from documentation, not verified against a live account.
- Replenishment suggestions ([demand](https://community.shopify.com/t/stocky-alternative-recommendation/553677)): store totals only (no per-location view), inbound stock entered by hand, 30-day sales rate not corrected for out-of-stock days.
- Order consolidation savings use operator-entered cost assumptions, not live carrier rate quotes.
- Shipped-benchmark cohorts have no destination or unit-quantity data in the billing import.
- New fulfillment model ([announcement](https://community.shopify.dev/t/the-next-generation-of-fulfillment-is-coming-what-you-need-to-know/35960), default from July 2027): code was reviewed and adjusted, but nothing was run on a preview development store. Remediation fulfillment still requires exactly one fulfillable fulfillment order. Re-check [exclusive timestamp filters](https://shopify.dev/changelog/posts/exclusive-timestamp-filters) when moving past API version 2026-07.
- Customs declared value ([demand](https://community.shipstation.com/ideas/apply-item-discount-o-customs-value-fields-4258)): confirm against a live account whether ShipStation row values are per unit or per row. Comparison covers only a single item with a single USD declaration row.
- Shopify client credentials ([documentation](https://shopify.dev/docs/apps/build/authentication-authorization/client-credentials-grant)): not tried against a live Dev Dashboard app. They work only for stores in the app's organization. The first-install wizard still asks for an access token, and webhook signing still uses the separately entered secret.
