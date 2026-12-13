# Phase 2: Inventory & stock (Articles, Products, People)

2026-12-12. Source: `leela-ops` at `2e700c7` (read only). Written without access to a MySQL server, so the
migrations and tests have **not been run yet** (see "Checked and not yet checked").

## Tables (all prefixed `leela_`)

| Group | New table | Replaces (old table) |
|---|---|---|
| 2a Articles | `leela_articles` (master, `kind` = raw or packaging) | `materials` and `packaging_items` (shared columns) |
| | `leela_raw_articles` (fill unit, density, fill loss) | `materials` |
| | `leela_packaging_articles` (type, material, size, cost, MOQ, stock, reorder, lead time) | `packaging_items` |
| | `leela_packaging_specs`, `leela_packaging_spec_components` | `packaging_specs`, `packaging_spec_components` (components now point at articles) |
| | `leela_packaging_jobs` | `packaging_jobs` |
| | `leela_article_cost_estimates` | `material_cost_estimates` |
| | `leela_inbound_trips`, `leela_article_receipts` | `inbound_trips`, `material_receipts` |
| 2b Products | `leela_products`, `leela_product_variants` | `shopify_products`, `shopify_variants` |
| | `leela_pack_formats` (header only) | `pack_formats` |
| 2c People | `leela_customers` | `shopify_customers` and `customer_ops_profiles` (merged) |
| | `leela_customer_types` (seeded with the 7 old types) | `customer_types` |
| | `leela_service_providers` (new) | none |

## Behaviour kept

| Rule | How it is enforced |
|---|---|
| Names, codes, SKUs, handles unique among live rows, ignoring case | generated `*_key` column (NULL once deleted) + unique key; friendly check in the service |
| One active packaging spec per variant, and per product without a variant | generated `active_*_key` columns + unique keys |
| One component per role in a spec; only `other` may repeat | generated `slot_key` + unique key |
| Density required for items filled by ml | CHECK `leela_raw_articles_density_required_ck` |
| End time not before start time on a packaging job | CHECK + service rule |
| Cost evidence is append-only: rows are voided once with who and why, receipt lines never change | triggers (`SIGNAL`), voiding goes through the service |
| Stale edits refused, every change audited, deletes are soft | `RecordService` from `omnea/leela-modules` |
| An article used in a live packaging spec cannot be deleted; a product with live variants cannot be deleted; a pack format used by a variant cannot be deleted | service rules |

## Deliberate differences from the Node version

| Topic | Node / PostgreSQL | v2 |
|---|---|---|
| `shop` column | on every table | dropped |
| Shopify GIDs and legacy metaobject GIDs | key columns | `product_id`, `variant_id`, `article_id` UUIDs; `shopify_gid` kept only on products, variants and customers as the import/sync key |
| Materials and packaging items | two unrelated tables | one `leela_articles` master with a detail table per kind (agreed design) |
| Packaging item `vendor_sku` | separate unique column | the article `code` (unique across all articles) |
| Staff | `staff` table, `assigned_staff_id` | none: users and roles of `omnea-api`; actor columns hold the user id, `assigned_user_id` on jobs |
| Customer ops profile | separate table keyed by Shopify GID | columns of `leela_customers` |
| Supplier on cost evidence | `supplier_ref` (GID or id) + name | `supplier_id` UUID + name as entered; foreign key added when suppliers move here |
| Serializable transactions | yes | default isolation plus row locks (`RecordService`) |

## Not ported yet

- Suppliers and supplier quotes: ported and tested in `omnea/leela-modules`; moves here in its own change. That change also adds the foreign keys from `leela_articles.supplier_id`, `leela_article_cost_estimates.supplier_id` and `leela_article_receipts.supplier_id`, and renames the tables to the `leela_` prefix.
- `leela_pack_format_lines` and the rest of costing (cost components, variant costings, channel terms, freight rates): phase 3, because they need `cost_components`.
- Packaging import from Excel, the HTTP routes and screens, and the old Postgres-specific migration tests (`packaging-migration.test.mjs`, `*-routes.test.mjs`).
- Stock quantities and the stock ledger (reservations, locations, batches, costing): open decision 7 in the handoff note. `current_stock` on packaging articles stays a planning figure.
- Linking customers and service providers to omnea-api users (`user_id` is stored, nothing validates it against `omnea-api`).

## Checked and not yet checked

- Checked: every PHP file passes `php -l`; the input parsing and rule checks of all services were exercised offline against stubbed database classes.
- **Not checked: the migrations and the tests have not run against MySQL.** No MySQL server and no Packagist were reachable where this was written. First step on a PC with MySQL 8.0.16+ and the private repo: `composer install && vendor/bin/phpunit`, then fix whatever it reports.
