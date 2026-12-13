<?php

namespace Leela\Ops\Costing;

use Illuminate\Database\ConnectionInterface;

/**
 * The live cost sheet: every active variant costing's unit cost and its economics per channel.
 * Ported from leela-ops app/costing/sheet.js and loadCostingData, minus Shopify and the old Pricing module:
 *  - the GST rate comes from the product (leela_products.gst_percent);
 *  - the MRP is the variant costing's reference MRP, unless the caller passes approved MRPs (variant id => mrp) in
 *    $mrps. Approved prices arrive with the pricing module.
 * Only reads. Settings default to the old values (target 15 percent, credit 18 percent a year, stale after 90 days)
 * until the settings table is ported; pass $settings to override.
 */
final class CostSheetService
{
    public const DEFAULT_SETTINGS = ['target_pct' => 15, 'cost_of_credit_pct' => 18, 'stale_days' => 90];

    public function __construct(private ConnectionInterface $db, private array $settings = []) {}

    /**
     * @param  array<string, float>  $mrps  variant id => approved MRP, overrides the reference MRP
     * @param  string[]|null  $variantIds  limit the sheet to these variants
     */
    public function costSheet(?string $asOf = null, array $mrps = [], ?array $variantIds = null): array
    {
        $data = $this->load($variantIds);

        return $this->build($data, $asOf ?? gmdate('Y-m-d'), $mrps);
    }

    /** All live inputs of the sheet as plain arrays (voided evidence is loaded too, the engine skips it). */
    public function load(?array $variantIds = null): array
    {
        $rows = fn (string $table) => $this->db->table($table)->get()->map(fn ($r) => (array) $r)->all();
        $articles = $this->db->table('leela_articles as a')->join('leela_raw_articles as r', 'r.article_id', '=', 'a.id')
            ->whereNull('a.deleted_at')->get(['a.id', 'a.name', 'a.status', 'r.fill_unit', 'r.density_kg_per_l', 'r.fill_loss_pct'])
            ->map(fn ($r) => (array) $r + ['active' => $r->status === 'active'])->all();
        $trips = $this->db->table('leela_inbound_trips')->get()->map(fn ($r) => (array) $r)->all();
        $receipts = $this->db->table('leela_article_receipts')->orderBy('line_no')->get()->map(fn ($r) => (array) $r)->groupBy('trip_id');
        foreach ($trips as &$trip) {
            $trip['receipts'] = ($receipts->get($trip['id']) ?? collect())->all();
        }
        unset($trip);
        $lines = $this->db->table('leela_pack_format_lines')->orderBy('position')->get()->map(fn ($r) => (array) $r)->groupBy('pack_format_id');
        $formats = $this->db->table('leela_pack_formats')->whereNull('deleted_at')->get()->map(fn ($r) => (array) $r)->all();
        foreach ($formats as &$format) {
            $format['lines'] = ($lines->get($format['id']) ?? collect())->all();
        }
        unset($format);
        $costings = $this->db->table('leela_variant_costings as c')
            ->join('leela_product_variants as v', 'v.id', '=', 'c.variant_id')->join('leela_products as p', 'p.id', '=', 'v.product_id')
            ->whereNull('c.deleted_at')
            ->when($variantIds !== null, fn ($q) => $q->whereIn('c.variant_id', $variantIds))
            ->orderBy('c.display_name')
            ->get(['c.*', 'v.sku', 'v.price as shopify_price', 'v.deleted_at as variant_deleted_at', 'p.gst_percent'])
            ->map(fn ($r) => (array) $r)->all();

        return [
            'articles' => $articles,
            'estimates' => $rows('leela_article_cost_estimates'),
            'trips' => $trips,
            'components' => $this->db->table('leela_cost_components')->whereNull('deleted_at')->get()->map(fn ($r) => (array) $r)->all(),
            'prices' => $rows('leela_cost_component_prices'),
            'formats' => $formats,
            'costings' => $costings,
            'terms' => $rows('leela_channel_terms'),
            'freight' => $rows('leela_outbound_freight_rates'),
            'customer_types' => $this->db->table('leela_customer_types')->where('active', 1)->orderBy('label')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    /**
     * Channels shown on the sheet: Consumer (pays MRP), every customer type with a live type-level term, and every
     * account that has its own live terms.
     */
    public function channels(array $data, string $asOf): array
    {
        $day = CostingEngine::dateKey($asOf);
        $live = array_values(array_filter($data['terms'], fn ($t) => empty($t['voided_at']) && CostingEngine::dateKey($t['valid_from']) <= $day));
        $types = array_column($data['customer_types'], 'label', 'code');
        $channels = [];
        if (isset($types['consumer'])) {
            $channels[] = ['key' => 'consumer', 'customer_type' => 'consumer', 'account_id' => null, 'label' => 'Consumer', 'is_consumer' => true];
        }
        foreach ($data['customer_types'] as $type) {
            if ($type['code'] === 'consumer') {
                continue;
            }
            if (array_filter($live, fn ($t) => $t['customer_type'] === $type['code'] && empty($t['account_id']))) {
                $channels[] = ['key' => $type['code'], 'customer_type' => $type['code'], 'account_id' => null, 'label' => $type['label'], 'is_consumer' => false];
            }
        }
        $accounts = [];
        foreach ($live as $t) {
            $key = $t['customer_type'].'|'.($t['account_id'] ?? '');
            if (! empty($t['account_id']) && ! isset($accounts[$key])) {
                $accounts[$key] = ['key' => $key, 'customer_type' => $t['customer_type'], 'account_id' => $t['account_id'],
                    'label' => ($types[$t['customer_type']] ?? $t['customer_type']).' · '.$t['account_name'], 'is_consumer' => false];
            }
        }
        usort($accounts, fn ($a, $b) => strcmp($a['label'], $b['label']));

        return array_merge($channels, $accounts);
    }

    public function build(array $data, string $asOf, array $mrps = []): array
    {
        $asOf = CostingEngine::dateKey($asOf);
        $settings = array_merge(self::DEFAULT_SETTINGS, $this->settings);
        $channels = $this->channels($data, $asOf);
        $landed = CostingEngine::landedReceipts($data['trips']);
        $articles = array_column($data['articles'], null, 'id');
        $materialCosts = [];
        foreach ($articles as $id => $article) {
            $materialCosts[$id] = CostingEngine::materialCostPerKg(
                array_values(array_filter($landed, fn ($r) => $r['article_id'] === $id)),
                array_values(array_filter($data['estimates'], fn ($e) => $e['article_id'] === $id)),
                $asOf,
            );
        }
        $components = array_column($data['components'], null, 'id');
        $formats = [];
        $packCosts = [];
        foreach ($data['formats'] as $format) {
            $format['lines'] = array_map(function ($line) use ($components, $data, $asOf) {
                $line['component'] = $components[$line['component_id']] ?? ['id' => $line['component_id'], 'kind' => 'other', 'name' => '(deleted component)'];
                $line['price'] = CostingEngine::effectiveRow(array_values(array_filter($data['prices'], fn ($p) => $p['component_id'] === $line['component_id'])), $asOf);

                return $line;
            }, $format['lines']);
            $formats[$format['id']] = $format;
            $packCosts[$format['id']] = CostingEngine::packCost($format);
        }

        $rows = [];
        foreach ($data['costings'] as $costing) {
            if (! $costing['active']) {
                continue;
            }
            $material = $articles[$costing['article_id']] ?? null;
            $format = $formats[$costing['pack_format_id']] ?? null;
            if ($material === null || $format === null) {
                continue; // a deleted article or pack format: the delete rules prevent this, the sheet just stays safe
            }
            $unit = CostingEngine::unitCost($material, $costing['fill_qty'], $materialCosts[$material['id']], $packCosts[$format['id']], $asOf, $settings['stale_days']);
            $flags = $unit['flags'];
            if (! empty($costing['variant_deleted_at'])) {
                $flags[] = ['code' => 'variant_missing', 'message' => 'This variant no longer exists'];
            }
            if (! $material['active']) {
                $flags[] = ['code' => 'inactive_material', 'message' => "{$material['name']} is inactive"];
            }
            if (! $format['active']) {
                $flags[] = ['code' => 'inactive_format', 'message' => "{$format['name']} is inactive"];
            }
            $approved = $mrps[$costing['variant_id']] ?? null;
            $mrp = $approved !== null ? (float) $approved : ($costing['reference_mrp'] !== null ? (float) $costing['reference_mrp'] : null);
            $mrpSource = $approved !== null ? 'approved price' : ($mrp ? 'reference MRP (sheet)' : null);
            $gst = $costing['gst_percent'] !== null && $costing['gst_percent'] !== '' ? (float) $costing['gst_percent'] : null;
            $economics = [];
            foreach ($channels as $channel) {
                $terms = $channel['is_consumer'] ? [] : CostingEngine::resolveTerms($data['terms'], ['customer_type' => $channel['customer_type'], 'account_id' => $channel['account_id'], 'variant_id' => $costing['variant_id']], $asOf);
                $freight = CostingEngine::resolveFreight($data['freight'], ['customer_type' => $channel['customer_type'], 'account_id' => $channel['account_id']], $asOf);
                $e = CostingEngine::channelEconomics([
                    'mrp' => $mrp, 'gst_rate' => $gst, 'unit_cost' => $unit['total'], 'terms' => $terms, 'freight' => $freight,
                    'units_per_carton' => $format['units_per_carton'], 'cost_of_credit_pct' => $settings['cost_of_credit_pct'],
                    'target_pct' => $settings['target_pct'], 'is_consumer' => $channel['is_consumer'],
                ]);
                $e['term_sources'] = $terms['sources'] ?? [];
                $e['freight_per_carton'] = $freight['per_carton'] ?? null;
                $economics[$channel['key']] = $e;
            }
            $mc = $materialCosts[$material['id']];
            $rows[] = [
                'id' => $costing['id'], 'variant_id' => $costing['variant_id'], 'display_name' => $costing['display_name'], 'item_code' => $costing['item_code'],
                'sku' => $costing['sku'] ?? '', 'shop_price' => $costing['shopify_price'],
                'material' => ['id' => $material['id'], 'name' => $material['name'], 'per_kg' => $mc['per_kg'], 'basis' => $mc['basis'], 'date' => $mc['date'], 'wac365' => $mc['wac365'], 'detail' => $mc['detail']],
                'fill' => (float) $costing['fill_qty'].' '.$material['fill_unit'],
                'format' => ['id' => $format['id'], 'name' => $format['name'], 'units_per_carton' => $format['units_per_carton']],
                'unit' => $unit, 'mrp' => $mrp, 'mrp_source' => $mrpSource, 'gst_rate' => $gst, 'economics' => $economics, 'flags' => $flags,
            ];
        }

        return ['as_of' => $asOf, 'formula_version' => CostingEngine::FORMULA_VERSION, 'channels' => $channels, 'rows' => $rows, 'material_costs' => $materialCosts, 'pack_costs' => $packCosts];
    }

    /** Flat rows of the sheet (one per variant and channel), ready to write as CSV. */
    public function csvRows(array $sheet): array
    {
        $out = [];
        foreach ($sheet['rows'] as $r) {
            foreach ($sheet['channels'] as $ch) {
                $e = $r['economics'][$ch['key']];
                $margin = $e['margin'] ? ($e['margin']['basis'] === 'pct_off_mrp' ? $e['margin']['value'].'%' : '₹'.$e['margin']['value']).' off MRP' : ($ch['is_consumer'] ? 'pays MRP' : '');
                $out[] = [
                    'as_of' => $sheet['as_of'], 'item_code' => $r['item_code'] ?? '', 'variant' => $r['display_name'], 'variant_id' => $r['variant_id'],
                    'channel' => $ch['label'], 'material' => $r['material']['name'], 'fill' => $r['fill'], 'pack_format' => $r['format']['name'],
                    'material_cost' => $r['unit']['material'] ?? '', 'pack_cost' => $r['unit']['pack'] ?? '', 'unit_cost_ex_gst' => $r['unit']['total'] ?? '',
                    'mrp' => $r['mrp'] ?? '', 'mrp_source' => $r['mrp_source'] ?? '', 'gst_rate' => $r['gst_rate'] ?? '', 'margin' => $margin,
                    'buy_price_incl_gst' => $e['buy_price_incl'] ?? '', 'net_revenue_ex_gst' => $e['net_revenue'] ?? '', 'deductions' => $e['deductions'] ?? '',
                    'credit_cost' => $e['credit_cost'] ?? '', 'freight' => $e['freight'] ?? '', 'listing_fee' => $e['listing_fee'] ?? '',
                    'contribution' => $e['contribution'] ?? '', 'contribution_pct' => $e['contribution_pct'] ?? '', 'min_viable_mrp' => $e['min_viable_mrp'] ?? '',
                    'flags' => implode('; ', array_map(fn ($f) => $f['message'], array_merge($r['flags'], $e['flags']))),
                ];
            }
        }

        return $out;
    }
}
