<?php

namespace Leela\Ops\Packaging;

use Illuminate\Support\Str;
use Leela\Support\Audit;
use Leela\Support\ConflictError;
use Leela\Support\RecordService;
use Leela\Support\ValidationError;
use Leela\Support\Values;

/**
 * Packaging specifications: the bill of packaging materials for one product or variant.
 * Ported from leela-ops app/services/packaging/specs.server.js.
 *
 *  - spec_code is unique among live specs, ignoring case;
 *  - at most one *active* spec per variant, and one per product that has no variant of its own;
 *  - the components (role, packaging article, quantity) are replaced as a whole with setComponents();
 *    every role except "other" may appear once, "other" may repeat with different articles.
 */
final class PackagingSpecService extends RecordService
{
    public const STATUSES = ['draft', 'active', 'inactive', 'superseded'];

    public const ROLES = ['primary_container', 'closure', 'front_label', 'back_label', 'carton', 'shrink_wrap', 'insert', 'other'];

    protected string $table = 'leela_packaging_specs';

    protected string $noun = 'packaging spec';

    protected array $searchColumns = ['name', 'spec_code', 'version_label', 'notes'];

    protected string $duplicateMessage = 'Another packaging spec already uses this Spec Code, or is already active for this product or variant.';

    protected array $checkMessages = [
        'leela_packaging_specs_units_per_carton_check' => 'Units per Carton must be above 0.',
        'leela_packaging_specs_loss_percent_check' => 'Loss Percent must be between 0 and 100.',
        'leela_packaging_specs_estimated_cost_check' => 'Estimated Cost must be 0 or more.',
    ];

    protected array $intColumns = ['version', 'units_per_carton'];

    protected array $hiddenColumns = ['code_key', 'active_variant_key', 'active_product_key'];

    /** The components of a spec, in display order. */
    public function components(string $specId): array
    {
        return $this->db->table('leela_packaging_spec_components')->where('spec_id', $specId)
            ->orderBy('position')->orderBy('role')->get()->map(fn ($r) => (array) $r)->all();
    }

    /**
     * Replace all components of a spec in one step. Bumps the spec's version.
     *
     * @param  array<int, array{role: string, article_id: string, qty: mixed, position?: mixed}>  $components
     */
    public function setComponents(string $actor, string $specId, mixed $version, array $components, ?string $requestId = null): array
    {
        $expected = $this->validVersion($version);
        $rows = $this->parseComponents($components);
        try {
            return $this->db->transaction(function () use ($actor, $specId, $expected, $rows, $requestId) {
                $this->lockLive($specId);
                $articles = $this->db->table('leela_articles')->whereIn('id', array_column($rows, 'article_id'))->whereNull('deleted_at')->get()->keyBy('id');
                foreach ($rows as $row) {
                    $article = $articles->get($row['article_id']);
                    if (! $article) {
                        throw new ValidationError('A component refers to an article that does not exist.', 'article_id', 'unknown_article');
                    }
                    if ($article->kind !== 'packaging') {
                        throw new ValidationError("\"{$article->name}\" is not a packaging article.", 'article_id', 'wrong_kind');
                    }
                }
                $before = $this->components($specId);
                $this->db->table('leela_packaging_spec_components')->where('spec_id', $specId)->delete();
                foreach ($rows as $row) {
                    $this->db->table('leela_packaging_spec_components')->insert(array_merge($row, ['id' => (string) Str::uuid(), 'spec_id' => $specId]));
                }
                $this->casUpdate($specId, $expected, [], $actor);
                $after = $this->components($specId);
                Audit::write($this->db, $actor, $this->table, $specId, 'set_components', ['components' => $before], ['components' => $after], null, $requestId);

                return $this->find($specId) + ['components' => $after];
            });
        } catch (\Throwable $error) {
            throw $this->mapError($error);
        }
    }

    /** @return array<int, array{role: string, article_id: string, qty: string, position: int}> */
    private function parseComponents(array $components): array
    {
        $rows = [];
        $slots = [];
        foreach (array_values($components) as $index => $component) {
            $role = Values::enumKey($component['role'] ?? '');
            if (! in_array($role, self::ROLES, true)) {
                throw new ValidationError('Component role must be one of: '.implode(', ', self::ROLES).'.', 'role', 'unknown_role');
            }
            $article = $component['article_id'] ?? null;
            if (! Values::isUuid($article)) {
                throw new ValidationError('Every component needs a packaging article.', 'article_id', 'missing_required_field');
            }
            $qty = Values::decimal($component['qty'] ?? null, 3, 12);
            if (! $qty['ok'] || $qty['value'] === null || (float) $qty['value'] <= 0) {
                throw new ValidationError('Component quantity must be a number above 0.', 'qty', 'invalid_number');
            }
            $position = Values::integer($component['position'] ?? $index);
            if (! $position['ok'] || $position['value'] === null) {
                throw new ValidationError('Component position must be a whole number (0 or more).', 'position', 'invalid_number');
            }
            $slot = $role === 'other' ? "other|$article" : $role;
            if (isset($slots[$slot])) {
                throw new ConflictError($role === 'other' ? 'The same article is listed twice under "other".' : "The role \"$role\" is used more than once.", 'role', 'duplicate');
            }
            $slots[$slot] = true;
            $rows[] = ['role' => $role, 'article_id' => $article, 'qty' => $qty['value'], 'position' => $position['value']];
        }

        return $rows;
    }

    protected function parse(array $values, bool $partial): array
    {
        $has = fn (string $key) => array_key_exists($key, $values);
        $data = [];
        if ($has('name') || ! $partial) {
            $name = Values::spaced($values['name'] ?? null);
            if ($name === null) {
                throw new ValidationError('Name is required.', 'name', 'missing_required_field');
            }
            $data['name'] = $this->limit($name, 200, 'Name', 'name');
        }
        foreach (['spec_code' => ['Spec Code', 64], 'version_label' => ['Version', 64], 'notes' => ['Notes', 60000]] as $column => [$label, $max]) {
            if ($has($column)) {
                $data[$column] = $this->limit(Values::text($values[$column]), $max, $label, $column);
            }
        }
        foreach (['product_id' => 'Product', 'variant_id' => 'Variant'] as $column => $label) {
            if ($has($column)) {
                $id = Values::text($values[$column]);
                if ($id !== null && ! Values::isUuid($id)) {
                    throw new ValidationError("$label is not a valid id.", $column, 'invalid_id');
                }
                $data[$column] = $id;
            }
        }
        if ($has('units_per_carton')) {
            $n = Values::integer($values['units_per_carton'], 1);
            if (! $n['ok']) {
                throw new ValidationError('Units per Carton must be a whole number above 0.', 'units_per_carton', 'invalid_number');
            }
            $data['units_per_carton'] = $n['value'];
        }
        foreach (['loss_percent' => ['Loss Percent', 2, 5, 100.0], 'estimated_cost' => ['Estimated Cost', 4, 12, null]] as $column => [$label, $scale, $precision, $max]) {
            if ($has($column)) {
                $parsed = Values::decimal($values[$column], $scale, $precision, $max);
                if (! $parsed['ok']) {
                    throw new ValidationError("$label is not a valid number.", $column, 'invalid_number');
                }
                $data[$column] = $parsed['value'];
            }
        }
        if ($has('effective_from')) {
            $date = Values::date($values['effective_from']);
            if (! $date['ok']) {
                throw new ValidationError('Effective From must be a date (YYYY-MM-DD).', 'effective_from', 'invalid_date');
            }
            $data['effective_from'] = $date['value'];
        }
        if ($has('status')) {
            $status = Values::blank($values['status']) ? 'draft' : Values::enumKey($values['status']);
            if (! in_array($status, self::STATUSES, true)) {
                throw new ValidationError("Unknown spec status \"{$values['status']}\" (draft, active, inactive or superseded).", 'status', 'unknown_status');
            }
            $data['status'] = $status;
        }

        return $data;
    }

    protected function uniqueCheck(array $row, string $id): void
    {
        $live = fn () => $this->db->table($this->table)->whereNull('deleted_at')->where('id', '<>', $id);
        if (! empty($row['spec_code']) && $live()->where('code_key', mb_strtolower($row['spec_code']))->exists()) {
            throw new ConflictError("Spec Code \"{$row['spec_code']}\" is already used by another packaging spec.", 'spec_code', 'duplicate');
        }
        if (($row['status'] ?? 'draft') === 'active') {
            if (! empty($row['variant_id']) && $live()->where('active_variant_key', $row['variant_id'])->exists()) {
                throw new ConflictError('This variant already has an active packaging spec.', 'variant_id', 'duplicate');
            }
            if (empty($row['variant_id']) && ! empty($row['product_id']) && $live()->where('active_product_key', $row['product_id'])->exists()) {
                throw new ConflictError('This product already has an active packaging spec.', 'product_id', 'duplicate');
            }
        }
    }

    protected function statusesMatching(string $needle): array
    {
        return array_values(array_filter(self::STATUSES, fn ($s) => str_contains($s, mb_strtolower($needle))));
    }
}
