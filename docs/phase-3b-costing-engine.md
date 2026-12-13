# Phase 3b: costing engine, term and freight lookups, cost sheet

Ports `app/costing/engine.js` and `sheet.js` of the Node `leela-ops` (formula version `costing-v1`) to PHP. No new tables and no new migrations: everything reads the Phase 3a tables.

## What is new

| File | What it does |
|---|---|
| `src/Costing/CostingEngine.php` | Pure functions, no database. Landed cost of receipts, material cost per kg, pack cost, unit cost, `resolveTerms`, `resolveFreight`, `channelEconomics`, `minViableMrp`. |
| `src/Costing/CostSheetService.php` | Reads the `leela_` tables, runs the engine for every active variant costing and every channel, and returns the sheet (`costSheet`) or flat CSV rows (`csvRows`). Read only. |
| `tests/Costing/CostingEngineTest.php` | The 11 engine tests of the Node version, ported. No database. |
| `tests/Costing/CostSheetTest.php` | The "Sesame Mini" worked example end to end on MySQL, plus void, approved-MRP and missing-cost cases. |

## Rules (unchanged from costing-v1)

- Everything is ex GST. MRP is GST-inclusive, so net revenue = buy price / (1 + GST rate).
- Material cost is the latest landed receipt (trip charge split by weight), else the latest quote or estimate. The 365-day weighted average is shown for reference only.
- Pack loss applies to physical parts, not to labour. A carton is shared by units per carton.
- Terms resolve from general to specific: type, type + variant, type + account, type + account + variant. A more specific row overrides only the fields it sets.
- Freight per carton: type + account, then type, then all customers.
- Minimum viable MRP is the smallest whole rupee that reaches the target contribution percent of net revenue.
- Rounding matches JavaScript `Math.round` (halves go up), so figures match the Node version digit for digit.

## What changed from the Node version

- Customer scope fields are `account_id` and `variant_id` (real foreign keys), not Shopify GIDs.
- GST rate comes from `leela_products.gst_percent`.
- MRP is the variant costing's `reference_mrp`. The pricing module (approved prices) is not ported yet: pass `[variant_id => mrp]` as the second argument of `costSheet()` to override.
- Settings (`app_settings`) are not ported. Defaults are target 15 percent, cost of credit 18 percent a year, stale after 90 days; pass them to the `CostSheetService` constructor.
- A variant costing whose raw article or pack format was deleted is skipped (the delete rules already prevent this).

## Not verified yet

Written and linted only; not run on MySQL. To check:

```
git fetch
git checkout feature/phase-3b-costing-engine
vendor\bin\phpunit
```

Expect 59 earlier tests plus 15 new (11 engine, 4 sheet).
