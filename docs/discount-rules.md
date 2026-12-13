# Discount rules

Port of the Node `discounts.server.js` (policy) and `discounts/evaluate.js` (evaluator). Migration `2026_12_15_000010`.

## Tables
- `leela_discount_rules`: the policy. Handle unique among live rules. A non-blank `campaign` makes it an event rule.
- `leela_discount_rule_targets`: variants a rule is limited to (none = every line). Rules target variants only, as in the Node app after 2026-10.
- `leela_discount_rule_applications`: append-only log (rule snapshot, exact discount, cart signature, estimate). Only `order_ref` may be filled, once (trigger). One rule per `source_ref` (the draft order or order). Rules with applications are never deleted: `delete()` deactivates them.

## Code
- `DiscountEvaluator`: pure functions, no database. Applicability, ordering (priority, newest first, id), auto-selection, the discount of a rule on a cart, the estimate, decision diff, cart signature.
- `DiscountRuleService`: create, update (version check, targets replaced as a whole, blank clears), delete, `liveRules()`.
- `DiscountService`: `decide($ctx)` (live rules through the evaluator), `apply(...)` (re-decides, logs), `attachOrder(...)`.

## Behaviour kept exactly
Only percentage and fixed discounts are applied. `price_override`, `free_quantity`, customer and product tags, allowed roles and `stop_processing` are stored and shown, never evaluated. One rule per document, no stacking.

## Differences from the Node version
- Customer type is matched by code (`kiranam`), not by label.
- Targets are real variant foreign keys, not Shopify GIDs.
- A date-only `ends_at` means the end of that day (UTC).
- Not ported: shadow samples, legacy metaobject ids, CSV import and export, the draft-order Shopify calls. The caller (Phase 4, orders) passes live customer and price values and gets back the decision to apply.

Not run on MySQL yet: `vendor\bin\phpunit`.
