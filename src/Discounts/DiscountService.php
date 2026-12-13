<?php

namespace Leela\Ops\Discounts;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Leela\Support\Audit;
use Leela\Support\Clock;
use Leela\Support\ConflictError;
use Leela\Support\NotFoundError;
use Leela\Support\ValidationError;
use Leela\Support\Values;

/**
 * Decides which discount rule applies to a customer and cart, and keeps the append-only log of what was applied.
 *
 * decide(): the live rules through the shared evaluator (DiscountEvaluator): applicable rules in order, the
 * auto-selected rule, its discount and the estimated amount. The caller passes LIVE values (customer type, province,
 * PIN, unit prices), never values a browser sent.
 * apply(): re-decides, checks the wanted rule is still applicable and supported, and records the application with the
 * rule snapshot, the exact discount and the signature of the cart. One rule per document (source_ref).
 */
final class DiscountService
{
    public function __construct(private ConnectionInterface $db, private ?DiscountRuleService $rules = null)
    {
        $this->rules ??= new DiscountRuleService($db);
    }

    /**
     * @param  array  $ctx  customer {id?, customer_type, province, zip}|null, items [{variant_id, quantity, unit_price}], apply_scope, apply_event, now?
     * @return array{applicable: array, rule: ?array, decision: array, estimated: float, signature: string}
     */
    public function decide(array $ctx): array
    {
        $ctx['now'] ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $items = array_values($ctx['items'] ?? []);
        $applicable = DiscountEvaluator::applicableRules($this->rules->liveRules(), $ctx);
        $rule = DiscountEvaluator::autoSelect($applicable);
        $decision = DiscountEvaluator::discountFor($rule, $items);

        return [
            'applicable' => $applicable, 'rule' => $rule, 'decision' => $decision,
            'estimated' => DiscountEvaluator::estimateDiscount($decision, $items), 'signature' => DiscountEvaluator::cartSignature($ctx),
        ];
    }

    /**
     * Apply a rule to a draft order or order and log it. $ruleId null = the auto-selected rule.
     *
     * @return array the application row (json columns decoded)
     */
    public function apply(string $actor, string $sourceRef, array $ctx, ?string $ruleId = null, ?string $requestId = null): array
    {
        $sourceRef = trim($sourceRef);
        if ($sourceRef === '') {
            throw new ValidationError('The draft order or order reference is required.', 'source_ref', 'missing_required_field');
        }
        try {
            return $this->db->transaction(function () use ($actor, $sourceRef, $ctx, $ruleId, $requestId) {
                $verdict = $this->decide($ctx);
                $rule = $ruleId === null ? $verdict['rule'] : $this->pick($verdict['applicable'], $ruleId);
                if ($rule === null) {
                    throw new ValidationError('No discount rule applies to this cart.', 'rule_id', 'no_rule');
                }
                $decision = $ruleId === null ? $verdict['decision'] : DiscountEvaluator::discountFor($rule, array_values($ctx['items'] ?? []));
                if ($decision['order'] === null && $decision['lines'] === []) {
                    throw new ValidationError('This rule gives no discount on this cart.', 'rule_id', 'no_discount');
                }
                $customerId = $ctx['customer']['id'] ?? null;
                $id = (string) Str::uuid();
                $this->db->table('leela_discount_rule_applications')->insert([
                    'id' => $id, 'rule_id' => $rule['id'], 'rule_version' => $rule['version'], 'source_ref' => $sourceRef, 'customer_id' => $customerId,
                    'applied_at' => Clock::now(), 'applied_by' => $actor,
                    'rule_snapshot' => json_encode($rule, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'applied_discount' => json_encode($decision, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'cart_signature' => $verdict['signature'], 'estimated_discount' => DiscountEvaluator::estimateDiscount($decision, array_values($ctx['items'] ?? [])),
                ]);
                $row = $this->application($id);
                Audit::write($this->db, $actor, 'leela_discount_rule_applications', $id, 'create', null, $row, null, $requestId);

                return $row;
            });
        } catch (\Illuminate\Database\QueryException $error) {
            $code = (int) ($error->errorInfo[1] ?? 0);
            if ($code === 1062) {
                throw new ConflictError('A discount from this rule is already recorded for this draft order or order.', reason: 'duplicate', previous: $error);
            }
            if ($code === 1452) {
                throw new ValidationError('The customer does not exist.', 'customer_id', 'unknown_customer', previous: $error);
            }
            throw $error;
        }
    }

    /** A draft became an order: fill the order reference, once. */
    public function attachOrder(string $actor, string $applicationId, string $orderRef, ?string $requestId = null): array
    {
        $orderRef = trim($orderRef);
        if ($orderRef === '') {
            throw new ValidationError('The order reference is required.', 'order_ref', 'missing_required_field');
        }

        return $this->db->transaction(function () use ($actor, $applicationId, $orderRef, $requestId) {
            $before = $this->application($applicationId, lock: true);
            if ($before === null) {
                throw new NotFoundError('This discount application does not exist.');
            }
            if ($before['order_ref'] !== null) {
                if ($before['order_ref'] === $orderRef) {
                    return $before;
                }
                throw new ConflictError('This discount application already belongs to another order.', reason: 'already_attached');
            }
            $this->db->table('leela_discount_rule_applications')->where('id', $applicationId)->update(['order_ref' => $orderRef]);
            $after = $this->application($applicationId);
            Audit::write($this->db, $actor, 'leela_discount_rule_applications', $applicationId, 'attach_order', $before, $after, null, $requestId);

            return $after;
        });
    }

    public function application(string $id, bool $lock = false): ?array
    {
        if (! Values::isUuid($id)) {
            return null;
        }
        $query = $this->db->table('leela_discount_rule_applications')->where('id', $id);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();

        return $row ? $this->decode((array) $row) : null;
    }

    /** @return array<int, array> newest first */
    public function applications(string $ruleId): array
    {
        return $this->db->table('leela_discount_rule_applications')->where('rule_id', $ruleId)->orderByDesc('applied_at')->orderBy('id')->get()
            ->map(fn ($r) => $this->decode((array) $r))->all();
    }

    private function pick(array $applicable, string $ruleId): array
    {
        foreach ($applicable as $rule) {
            if ($rule['id'] === $ruleId) {
                if (! DiscountEvaluator::isSupported($rule)) {
                    throw new ValidationError('This rule\'s action is stored only; it cannot be applied.', 'rule_id', 'unsupported_action');
                }

                return $rule;
            }
        }
        throw new ValidationError('This rule does not apply to this customer and cart.', 'rule_id', 'not_applicable');
    }

    private function decode(array $row): array
    {
        foreach (['rule_snapshot', 'applied_discount'] as $column) {
            $row[$column] = json_decode($row[$column], true, 512, JSON_THROW_ON_ERROR);
        }
        $row['rule_version'] = (int) $row['rule_version'];

        return $row;
    }
}
