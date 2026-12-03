# Community-backed opportunities

Research refreshed: 2026-10-25. Replaces the completed reporting backlog; existing implementations remain in place.

Priority combines demonstrated demand, fit with this operations app, and work not already covered here. Counts come from publicly indexed community pages retrieved during research, not a live leaderboard. Votes, replies, post numbers and views are different signals; replies can include staff and vendors. This shortlist does not claim to rank every community request.

Every added feature must retain direct community-source links, its observed demand signal, the native-capability check and the concrete gap we intend to address. Keep these references with the task when it is implemented; do not replace them with a generic forum homepage.

| ID | New work | Demand signal | Priority |
| --- | --- | --- | --- |
| 4 | Independent receipt/restock reconciliation discovery | Repeated merchant requests through post #32 in April 2026 | P2 / independent evidence required |
| 6 | Supplier-aware replenishment quantities | Active Stocky discussion, but many promotional replies | P2 / validate first |
| 9 | Business-rule shipment-split planner | [188 votes / 135 replies](https://community.shipstation.com/ideas/automatically-split-items-into-shipments-based-on-rules-4750) for the broader request; some cases now native | P2 / validate residual gap |

## Repository coverage review — 2026-10-24

Reviewed routes, controllers, domain logic, Shopify queries, models/migrations, Blade screens and related tests in the current working tree, including uncommitted implementations. No task below is fully implemented end to end as specified. Most have substantial existing foundations; build only the remaining scope. This verifies local implementation, not production activation or live API access.

| ID | Already implemented here | Actual remaining scope / disposition |
| --- | --- | --- |
| 4 | [ShopifyReturns](app/Integrations/Shopify/ShopifyReturns.php) already fetches reverse lines, dispositions, quantities and locations; [ReturnExceptionAnalyzer](app/Domain/Reports/ReturnExceptionAnalyzer.php) checks approvals, received/unprocessed quantities and unfinished exchanges. | Discovery only: establish independent receipt evidence plus refund/restock joins. Current RESTOCKED dispositions count as receipt evidence, so they cannot independently prove a premature restock. Do not rebuild receipt collection or deadline checks. |
| 6 | [InventoryForecastAnalyzer](app/Domain/Reports/InventoryForecastAnalyzer.php) calculates 30-day SKU velocity, stock cover, severity and alias-aware demand. | Extend this report with location/supplier inputs, lead time, inbound stock, safety stock and MOQ/pack rounding. No supplier purchasing model or those calculations exists. Do not add another days-to-zero report. |
| 9 | [Partial/on-hold reports](config/reports.php) and [remaining Shopify quantities](app/Domain/Reports/ShopifyBacklogAnalyzer.php) exist; current package checks warn about ambiguous split mappings. | Discovery only: there is no business-rule split-plan generator, but first confirm an actual rule unmet by native routing. Do not rebuild partial-fulfillment alerts or start an automatic split integration from this task. |

Verification: **129 existing tests / 567 assertions passed** across packing slips, print queue, customer lookup/LTV, metafields, returns/dispositions, inventory forecast, billing, payout exceptions, contribution and order comparison. Representative evidence: [ReturnExceptionsTest](tests/Feature/ReturnExceptionsTest.php), [OrderLookupControllerTest](tests/Feature/OrderLookupControllerTest.php), [ShippingBillingTest](tests/Feature/ShippingBillingTest.php), [PrintQueueControllerTest](tests/Feature/PrintQueueControllerTest.php). Passing existing tests verifies covered behavior; it does not establish that unimplemented extensions work. No application code was changed in this review.

## 4. Independent receipt/restock reconciliation discovery

- [ ] Establish an independent receipt source and reliable refund/restock/variant/location joins before proposing a discrepancy detector. Extend existing Return/RMA only if that evidence can identify conflicting restock quantities or reviewed dispositions. Receipt/disposition collection and processing deadlines already exist.
  - Demand: [Disable default “restock item”](https://community.shopify.com/t/please-please-please-disable-default-restock-item-its-so-fustrating/45529?page=2): repeated merchant requests in February–April 2026, through **post #32**. Merchants describe overselling after accidental restocks. Post count is not a vote count.
  - Our app cannot change Shopify admin's checkbox default. Existing Return/RMA already treats valid PROCESSING_REQUIRED, RESTOCKED and NOT_RESTOCKED dispositions with a location as receipt evidence. A mistaken RESTOCKED event could therefore satisfy both sides of a naive check. This proposal needs evidence independent of that event, not another receipt flag derived from it.
  - The refund normalizers currently omit restock type/location details, while the return collector already fetches dispositions/locations. Verify the missing join and independent evidence rather than recollecting existing data. Missing evidence means “unverified”, not proof of error. Keep cancellation/unfulfilled restocks distinct from physical returns.
  - Done when findings link source events and staff can record a reviewed disposition. Start read-only; inventory corrections require a separately reviewed workflow.

## 6. Supplier-aware replenishment quantities

- [ ] Validate demand for extending Inventory Forecast into deterministic variant/location reorder suggestions using supplier lead time, safety stock, target cover, confirmed inbound quantities, MOQ and case-pack rounding. Proceed beyond discovery only if these inputs are available for our stores.
  - Demand: [Stocky alternative discussion](https://community.shopify.com/t/stocky-alternative-recommendation/553677), continuing through October 2026. Merchants seek affordable purchasing/inventory workflows, but many later replies promote apps; **75 posts does not mean 75 merchant requests**. Evidence is weaker than items 1–5.
  - Native check: [Shopify's Stocky migration guide](https://help.shopify.com/en/manual/products/inventory/transitioning-from-stocky) already covers purchase orders, replenishment assistance and inventory workflows. Supplier metafields such as MOQ, lead time and case packs are reference data independent of ordering/receiving calculations. Target that calculation gap, not a replacement ERP or a claim that Shopify lacks purchase orders.
  - Reuse the current 30-day Inventory Forecast and SKU aliases. Expose assumptions, unknown supplier inputs and stockout-biased demand; never infer historical availability from current stock. Recommendations remain exportable drafts without automatic purchasing or inventory writes.
  - Done when a merchant can inspect why a quantity was recommended, how inbound stock reduced it and how MOQ/pack size changed it. Missing inputs must prevent false precision.

## 9. Business-rule shipment-split planner

- [ ] Validate an actual store rule unmet by native splitting/routing before prototyping. Only then extend existing remaining-quantity and partial/on-hold data into a read-only split plan for explicit preorder/SKU/tag/quantity/handling rules, with group allocation and cost assumptions. There is no implementation commitment until the residual need is demonstrated.
  - Demand: [Automatically split items into shipments based on rules](https://community.shipstation.com/ideas/automatically-split-items-into-shipments-based-on-rules-4750), **188 votes / 135 replies**, In Consideration. Examples include preorders, different handling methods and quantities exceeding a package. The vote count covers the whole request, not just our proposed subset.
  - Native check: [Order Routing](https://help.shipstation.com/hc/en-us/articles/19061848728347-Introduction-to-Order-Routing) already splits by inventory/location, and [Shopify order-import changes](https://help.shipstation.com/hc/en-us/articles/47307773375387-Shopify-Changes-to-Order-Import) support true split fulfillments. A narrower [multi-carton automation request from April 2026](https://community.shipstation.com/ideas/automation-rules-for-multi-carton-shipments-6012) has **2 votes / 1 reply**. Validate an unmet business rule in our stores; do not rebuild native location routing.
  - Reuse partial/on-hold reports and remaining-quantity data. The new output is a proposed plan, not another stale-order alert. Preserve fulfillment-order/location permissions, item identities and total quantities. Treat packing limits and preorder dates as configured facts, not guesses. Flag conflicting rules and missing stock evidence.
  - Done when a mixed preorder example and a SKU/quantity example produce inspectable plans with no lost or duplicated units. Any later external action must use a verified compatible API and revalidate the current order. [Split/merge API documentation](https://docs.shipstation.com/apis/shipengine/docs/shipping/shipments-split-merge) is not proof that our existing integration/key supports it.

## Excluded after checking

- Previously completed app work: backlog/activity history, billing/void-credit reconciliation, movement monitoring, saved report schedules and SKU aliases. Removed from the active checklist; implementations retained.
- [ShipStation bundles](https://community.shipstation.com/ideas/support-for-bundled-products-update-inventory-for-bundles-3510/index9.html): **309 votes / 202 replies**, but marked Completed. High votes alone do not make a new gap.
- The old Shopify 90/180-day inventory-history request: [native history reports extend beyond the previous cap going forward](https://changelog.shopify.com/posts/track-inventory-changes-with-new-adjustment-history-reports-model). Do not promise retroactive history.
- [Delivery confirmation back to store](https://community.shipstation.com/ideas/post-delivery-confirmation-details-back-to-store-3521): **10 votes / 13 replies**, including renewed 2026 requests. Worth revisiting, but weaker demand than the main ShipStation candidates and overlaps our tracking work; not promoted into the active queue.
- UPS scannable end-of-day forms: [39 votes / 38 replies](https://community.shipstation.com/ideas/we-need-an-end-of-day-report-for-ups-that-is-scannable-5161), but [staff explicitly declined the related request](https://community.shipstation.com/ideas/ups-eod-scan-form-4862) in January 2026, citing carrier availability. [Official UPS integration notes](https://help.shipstation.com/hc/en-us/articles/360025856172-UPS) distinguish a generic record-keeping manifest from a UPS EOD form. Do not promise a locally generated barcode proves carrier pickup.
- Shopify [line-item fulfillment filtering request](https://community.shopify.com/t/feature-request-line-item-fulfillment-status-filter-in-reports/628442): useful May 2026 corroboration for remaining-item detail in pick lists, but weaker demand evidence and overlaps existing Shopify remaining-quantity work. Reuse that data in task #1 instead of creating a duplicate backlog report.
- Generic mobile scan-to-verify picking: the [2025 request](https://community.shipstation.com/ideas/scan-to-verify-on-mobile-app-please-add-4669) already received a native picking-beta response; [pick-list scanning](https://community.shipstation.com/ideas/scan-to-verify-pick-list-3711) was marked Completed in July 2026. Do not build another picking system without first checking native availability and a specific unmet workflow.
- Generic auto-splitting: [a related request with 25 votes / 23 replies](https://community.shipstation.com/ideas/auto-split-shipments-3759) is Completed. Task #9 remains a validation task only for business rules not covered by native routing/splitting.
- A separate Shopify report solely for physical return quantity/rate/reasons: [current native sales reports already expose these metrics](https://help.shopify.com/en/manual/reports-and-analytics/shopify-reports/report-types/default-reports/sales-report). Our existing refund-item totals must not be presented as physical-return counts; improve source/grain clarity within existing reports if needed, rather than adding a duplicate native report to this backlog.
- [Customize Branded Returns](https://community.shipstation.com/ideas/customize-branded-returns-page-3541) has **121 votes / 72 replies**, but requests a customer-facing portal with configurable reasons, notes and product eligibility. Do not assign those votes to our internal RMA discrepancy report or add a new customer portal without a demonstrated need for our stores.

No remaining task is ready to build: #4, #6 and #9 need validated demand first.

Completed items #1, #2, #3 and #14 (3.0.0) and #7, #10, #11 and #13 (3.1.0) moved to [CHANGELOG.md](CHANGELOG.md). Remaining scope from them: free-form pick-list image sizes are intentionally not offered; operational-field worklists cover only the print queue and open orders.

Remaining scope from the 3.1.0 items: consolidation savings use operator-entered cost assumptions, not live carrier rate quotes (the existing rate-shopping capture is not wired in); the drift check covers one batch of 50 open orders per run; the ShipStation refresh status endpoint is implemented from its documentation and has not been verified against a live account; shipped-benchmark cohorts have no destination or unit-quantity data in the billing import.

Items #5, #8 and #12 are built (unreleased) and moved to [CHANGELOG.md](CHANGELOG.md). Remaining scope:

- #5 ([demand](https://community.shopify.com/c/accounting-and-taxes/anyone-else-notice-that-the-new-returns-system-breaks-all-of/m-p/2497084)): not verified on a live store (sale-record signs, store-credit and gift-card gateways, ledger date filter, permissions, query cost); no date-range or bulk reconciliation, no saved review state, no Order Contribution costs or labels; disputes or adjustments dated outside the payment windows can be missed.
- #8 ([demand](https://community.shipstation.com/ideas/add-inventory-tracking-for-packaging-materials-4540/index2.html)): no package-to-material recipes or shipment-derived usage estimates.
- #12 ([demand](https://community.shopify.com/t/hold-fulfillment-orders-when-a-payment-authorization-expires/584668)): not verified on a live store; Shopify returns authorization expiry only to Plus stores; no scheduled runs or alerts; pending and partially refunded orders are not read; orders older than 60 days need `read_all_orders`.
