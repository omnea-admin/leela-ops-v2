# Suppliers move into leela-ops-v2

2026-12-13. Source: `omnea/leela-modules` (`leela-modules-v2` at `7c48fcf`), where the port already passed 6 tests on MySQL 8.0.46.

## What changed in the move

| Topic | In leela-modules-v2 | Here |
|---|---|---|
| Tables | `suppliers`, `supplier_products` | `leela_suppliers`, `leela_supplier_products` |
| Constraint, key and trigger names | unprefixed | `leela_` prefixed (these names are shared by the whole database) |
| Namespace | `Leela\Suppliers` | `Leela\Ops\Suppliers` |
| Quote product and variant | plain UUID columns | foreign keys to `leela_products` and `leela_product_variants` |
| Supplier on articles and cost evidence | plain UUID columns | foreign keys to `leela_suppliers` on `leela_articles`, `leela_article_cost_estimates`, `leela_article_receipts` |
| Deleting a supplier | blocked by live quotes | also blocked when it is the usual supplier of a live article |

Behaviour, rules and error messages are otherwise unchanged. The tests are the modules tests, with real products and variants seeded, plus two new tests for the new foreign keys and the new delete rule.

## Follow-up in leela-modules-v2 (not done here)

That repository still creates the unprefixed `suppliers` and `supplier_products` tables. Once this change is merged, its supplier migration, services and tests should be removed in their own reviewed change. Until then, running both packages' migrations on one database creates two separate sets of supplier tables.
