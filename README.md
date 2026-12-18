# leela-ops (v2)

Leela Ops on Laravel + MySQL: the admin and back-office side of Leela. It replaces the Node/Prisma/PostgreSQL
`leela-ops` Shopify app (read-only reference, never push to it) and has no Shopify dependency.

This package **owns every migration of the shared Leela database**. `omnea/leela-modules` (storefront side)
never runs migrations; it reads the shared `leela_` tables. Sign-in, users and roles come from `omnea-api`:
there are no staff tables here.

## Status

| Phase | Content | State |
|---|---|---|
| 2a | Articles: raw and packaging items, packaging specs and jobs, cost evidence (estimates, inbound trips, receipts) | done, tests pass on MySQL |
| 2b | Products: products, variants, pack formats (header) | done, tests pass on MySQL |
| 2c | People: customers, customer types, service providers | done, tests pass on MySQL |
| 2c (rest) | Suppliers and supplier quotes, moved from `omnea/leela-modules` with the `leela_` prefix; supplier foreign keys added | done, tests pass on MySQL |
| 3a | Costing masters and price evidence: cost components, pack format lines, variant costings, component prices, channel terms, outbound freight rates | done, tests pass on MySQL |
| 3b | Costing engine, term and freight lookups, cost sheet (`CostingEngine`, `CostSheetService`) | done, tests pass on MySQL (75 tests) |
| 3c | Discount rules: policy, targets, evaluator, application log (`Leela\Ops\Discounts`), see `docs/discount-rules.md` | code and tests written (branch `feature/discount-rules`), awaiting a MySQL run |
| 3 (rest) | Finance and GST (receivables, payments, GST periods, donations) | not started |
| 4a | Shopify mirror: orders, order lines, draft orders, webhook inbox, outbox (`Leela\Ops\Shopify`), see `docs/phase-4a-shopify-mirror.md` | code and tests written (branch `feature/phase-4a-shopify-mirror`), awaiting a MySQL run |
| 4 (rest) | 4b stock ledger, 4c draft orders with discounts and reservations, 4d deliveries, 4e invoices | not started |
| 5 | Seed reference data, Shopify import, shadow run, go live | not started |

See `docs/phase-2-inventory-stock.md` for the table list, what changed from the Node version and what was not ported.

## Layout

```
src/Articles/    ArticleService (raw and packaging articles)
src/Packaging/   PackagingSpecService, PackagingJobService
src/Discounts/   DiscountRuleService, DiscountService, DiscountEvaluator
src/Costing/     CostEvidenceService, CostComponentService, VariantCostingService, TermsEvidenceService, CostingEngine, CostSheetService
src/Catalog/     ProductService, VariantService, PackFormatService
src/People/      CustomerService, ServiceProviderService
src/Shopify/     ShopifyMirror, WebhookInbox, ShopifyOutbox, AdminApiClient, AdminApiFetcher
src/Support/     DecodesJsonColumns (the shared record service, values and audit come from omnea/leela-modules)
database/migrations/
tests/           PHPUnit, run against a real MySQL database
```

## Rules every module follows

Same as `omnea/leela-modules`: every write is one transaction with its `audit_log` row; updates and deletes name
the `version` they loaded (stale = refused); deletes are soft; the database enforces the business rules too
(CHECK constraints, unique keys, triggers); every table is prefixed `leela_`.

## Running the tests

Needs PHP 8.2+, MySQL 8.0.16+ (8.4 LTS recommended), and a disposable database whose name ends in `_test`
(the tests drop every table in it). Connection settings are the `LEELA_TEST_DB_*` values in `phpunit.xml`.
Creating triggers needs `log_bin_trust_function_creators = 1` when binary logging is on.

```bash
composer install        # needs access to the private omnea-admin/leela-modules-v2 repository
vendor/bin/phpunit
```
