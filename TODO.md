# План за локален архив на MCP данни

Запазваме подбрани резултати от външни MCP инструменти, за да могат да се използват повторно без мрежова заявка.

[Разширен план за локални данни от MCP, API и webhooks](docs/mcp-local-data-roadmap.md) обхваща източници, полета, срокове за съхранение, практики от други системи и критерии за следващите PR-и.

1. **PR 1 · Shopify Catalog и локално четене.** Записваме избрани полета от успешно потвърден `search_catalog` за магазин с разрешение за архивиране. Пазим продукта, вариантите, контекста, източника, обхвата и времето на наблюдение. Същото съдържание обновява последното наблюдение, а промяната създава версия. Локалната справка следва магазина и собственика на MCP връзката. Проверяваме изолация, повторения, частични резултати и четене без външна заявка.
2. **PR 2 · Каталожни версии и връзки с поръчки.** Добавяме подходящите `lookup_catalog` и `get_product`, търсене по SKU и сравнение по пазар. Свързваме артикулите в поръчки по Shopify variant ID или еднозначен SKU в същия магазин. Липса в резултат от търсене не доказва сваляне на продукта.
3. **PR 3 · Klaviyo агрегати.** Запазваме данни за кампании и автоматизации и агрегирани показатели. Версираме по акаунт, период, часова зона, валута и настройки за атрибуция, когато са налични. Индивидуални профили и активност на получатели остават извън архива.
4. **PR 4 · Обновяване и срокове за съхранение.** След измерване на обема добавяме периодично обновяване за избрани справки, възстановяване на страницирането и срокове за историята. При грешка запазваме последния успешен резултат с неговата дата и показваме състоянието на обновяването.

**Активиране и проверка.** PR #38 съдържа четирите етапа. Каталогът се архивира за разрешените shop slugs в `SHOPIFY_CATALOG_ARCHIVE_STORES`. За вече записани продукти `php artisan mcp:refresh-archive --reindex` попълва индекса за SKU и variant ID. Klaviyo архивът е обвързан с конкретна OAuth авторизация. Връзки, създадени преди тази промяна, получават идентификатор при повторна авторизация или подновяване на токена.

Графикът се включва за избрани справки чрез `MCP_ARCHIVE_REFRESH_PROFILES`. Всеки запис съдържа `connection_id`, `target` (Shopify slug или Klaviyo account), `tool`, `arguments` и `interval_hours`. По подразбиране списъкът е празен. Каталожното търсене продължава по една страница на изпълнение. `php artisan mcp:refresh-archive --status` показва последен опит и последно успешно завършване. `MCP_ARCHIVE_RETENTION_DAYS` задава дневното изчистване, по подразбиране след 365 дни без ново потвърждение.

Остава live проверка на форматите и измерване на обема преди включване на график за реален акаунт.

Референции: [Shopify Catalog и условия за повторна употреба](https://shopify.dev/docs/agents/catalog), [Storefront Catalog MCP](https://shopify.dev/docs/agents/catalog/storefront-catalog), [Klaviyo MCP tools](https://developers.klaviyo.com/en/docs/klaviyo_mcp_server_available_tools) и [Klaviyo Reporting API](https://developers.klaviyo.com/en/reference/reporting).

# Community-backed opportunities

Research refreshed: 2026-12-03 (tasks #4 and #6 were last researched 2026-10-25). The December pass read the ShipStation API release notes, three pages (about 60 of 2,635 ideas, "recently active" order) of ShipStation ideas, and Shopify changelogs and selected threads; it is not a most-voted ranking, and Shopify like counts were not available. Replaces the completed reporting backlog; existing implementations remain in place.

Priority combines demonstrated demand, fit with this operations app, and work not already covered here. Counts come from publicly indexed community pages retrieved during research, not a live leaderboard. Votes, replies, post numbers and views are different signals; replies can include staff and vendors. This shortlist does not claim to rank every community request.

Every added feature must retain direct community-source links, its observed demand signal, the native-capability check and the concrete gap we intend to address. Keep these references with the task when it is implemented; do not replace them with a generic forum homepage.

| ID | New work | Demand signal | Priority |
| --- | --- | --- | --- |
| 4 | Independent receipt/restock reconciliation discovery | Repeated merchant requests through post #32 in April 2026 | P2 / independent evidence required |

## Repository coverage review — 2026-10-24

Reviewed routes, controllers, domain logic, Shopify queries, models/migrations, Blade screens and related tests in the current working tree, including uncommitted implementations. No task below is fully implemented end to end as specified. Most have substantial existing foundations; build only the remaining scope. This verifies local implementation, not production activation or live API access.

| ID | Already implemented here | Actual remaining scope / disposition |
| --- | --- | --- |
| 4 | [ShopifyReturns](app/Integrations/Shopify/ShopifyReturns.php) already fetches reverse lines, dispositions, quantities and locations; [ReturnExceptionAnalyzer](app/Domain/Reports/ReturnExceptionAnalyzer.php) checks approvals, received/unprocessed quantities and unfinished exchanges. | Discovery only: establish independent receipt evidence plus refund/restock joins. Current RESTOCKED dispositions count as receipt evidence, so they cannot independently prove a premature restock. Do not rebuild receipt collection or deadline checks. |


## 4. Independent receipt/restock reconciliation discovery

Deferred (2026-12-04): there is no independent receipt source yet. Revisit when one exists.

- [ ] Establish an independent receipt source and reliable refund/restock/variant/location joins before proposing a discrepancy detector. Extend existing Return/RMA only if that evidence can identify conflicting restock quantities or reviewed dispositions. Receipt/disposition collection and processing deadlines already exist.
  - Demand: [Disable default “restock item”](https://community.shopify.com/t/please-please-please-disable-default-restock-item-its-so-fustrating/45529?page=2): repeated merchant requests in February–April 2026, through **post #32**. Merchants describe overselling after accidental restocks. Post count is not a vote count.
  - Our app cannot change Shopify admin's checkbox default. Existing Return/RMA already treats valid PROCESSING_REQUIRED, RESTOCKED and NOT_RESTOCKED dispositions with a location as receipt evidence. A mistaken RESTOCKED event could therefore satisfy both sides of a naive check. This proposal needs evidence independent of that event, not another receipt flag derived from it.
  - The refund normalizers currently omit restock type/location details, while the return collector already fetches dispositions/locations. Verify the missing join and independent evidence rather than recollecting existing data. Missing evidence means “unverified”, not proof of error. Keep cancellation/unfulfilled restocks distinct from physical returns.
  - Done when findings link source events and staff can record a reviewed disposition. Start read-only; inventory corrections require a separately reviewed workflow.

#4 needs validated demand first.

Out of scope: customer-facing portals and other customer-facing pages. This is an internal operations app.

## Follow-up tasks from the 2026-12-04 test review

The review had no coverage tool; it went by test references and manual reading.

- [ ] Validation tests per Form Request: added targeted boundary and malformed-input tests across reports, settings, orders, claims, billing and inventory; individual rules and combinations are not yet exhaustively covered.
- [ ] Recover report digest claims after a process stops between claiming a day and dispatching its job, without duplicating partially queued notifications.
  - Replace the single `stores.report_digest_sent_on` claim with durable per-store, per-day execution state and a unique constraint. Preserve the existing daily suppression behavior during migration.
  - Persist the work to be dispatched together with the claim in one database transaction (transactional outbox); retry pending work with a scheduled recovery process. A process stopping before dispatch must leave recoverable work, including any operational report inputs and run identity.
  - Track each recipient separately with a stable store/day/recipient identity and the exact sections to send. Make concurrent dispatch and retries idempotent, including when some recipients have already been queued. Preserve the current behavior that a day with no matching recipients can be retried later.
  - Define how enqueueing and the durable state become consistent for every supported queue driver. An outbox alone does not make a database write and a Redis/SQS enqueue atomic; use an atomic same-database queue transaction or an explicitly designed idempotent consumer and reconciliation strategy. Never automatically resend an outcome whose enqueue or delivery is ambiguous without a documented duplicate-versus-missed-delivery policy.
  - Cover crashes before and after the claim, report creation, dispatch, and each recipient enqueue; test simultaneous command runs, partial recipient failure, retries, empty digests, day rollover, and database and Redis queue behavior. Verify that recovery does not regenerate an already completed operational report or duplicate notifications.
  - Document that acceptance into a queue and actual email delivery are different: exactly-once delivery cannot be guaranteed across an external mail provider without a provider-supported idempotency mechanism. Expose ambiguous and failed states for operator review rather than silently marking them successful.

## Open verification and follow-ups

Built features are recorded in [CHANGELOG.md](CHANGELOG.md). Still open:

- Missing package dimensions ([demand](https://community.shipstation.com/ideas/feature-request-add-package-dimensions-as-automation-rule-criteria-require-dimensions-before-label-creation-5914)): verify on a live account how unset dimensions are returned (the API documentation does not say). ShipStation's native automation and required-field settings were not checked. Orders awaiting payment are not read.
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
