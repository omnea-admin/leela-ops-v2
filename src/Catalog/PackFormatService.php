<?php

namespace Leela\Ops\Catalog;

use Illuminate\Support\Str;
use Leela\Support\Audit;
use Leela\Support\ConflictError;
use Leela\Support\RecordService;
use Leela\Support\ValidationError;
use Leela\Support\Values;

/**
 * Pack formats: how a variant is filled and packed (capacity, units per carton, packing loss).
 * Ported from the pack_formats table of the old costing masters. A name is unique among live formats; a format
 * used by a live variant cannot be deleted (deactivate it instead). Its component lines are the cost components it is made of.
 */
final class PackFormatService extends RecordService
{
    public const UNITS = ['ml', 'g'];

    protected string $table = 'leela_pack_formats';

    protected string $noun = 'pack format';

    protected array $searchColumns = ['name', 'notes'];

    protected string $duplicateMessage = 'Another pack format already uses this name.';

    protected array $checkMessages = [
        'leela_pack_formats_capacity_check' => 'Capacity must be above 0.',
        'leela_pack_formats_units_per_carton_check' => 'Units per Carton must be above 0.',
        'leela_pack_formats_loss_check' => 'Packing Loss must be 0 or more and below 50 percent.',
        'leela_pack_formats_capacity_pair_ck' => 'Capacity and Capacity Unit must be given together.',
    ];

    protected array $boolColumns = ['active'];

    protected array $intColumns = ['version', 'units_per_carton'];

    protected array $hiddenColumns = ['name_key'];

    public function deactivate(string $actor, string $id, mixed $version, ?string $requestId = null): array
    {
        return $this->update($actor, $id, $version, ['active' => false], $requestId);
    }

    /** The component lines of a format, in display order. */
    public function lines(string $formatId): array
    {
        return $this->db->table('leela_pack_format_lines')->where('pack_format_id', $formatId)
            ->orderBy('position')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    /**
     * Replace all component lines of a format in one step. Bumps the format's version.
     *
     * @param  array<int, array{component_id: string, qty?: mixed, position?: mixed}>  $lines
     */
    public function setLines(string $actor, string $formatId, mixed $version, array $lines, ?string $requestId = null): array
    {
        $expected = $this->validVersion($version);
        $rows = [];
        $seen = [];
        foreach (array_values($lines) as $index => $line) {
            $component = $line['component_id'] ?? null;
            if (! Values::isUuid($component)) {
                throw new ValidationError('Every line needs a cost component.', 'component_id', 'missing_required_field');
            }
            $component = strtolower($component);
            if (isset($seen[$component])) {
                throw new ConflictError('A component can appear only once in a pack format.', 'component_id', 'duplicate');
            }
            $seen[$component] = true;
            $qty = Values::decimal($line['qty'] ?? '1', 4, 12);
            if (! $qty['ok'] || $qty['value'] === null || (float) $qty['value'] <= 0) {
                throw new ValidationError('Line quantity must be a number above 0.', 'qty', 'invalid_number');
            }
            $position = Values::integer($line['position'] ?? $index);
            if (! $position['ok'] || $position['value'] === null) {
                throw new ValidationError('Line position must be a whole number (0 or more).', 'position', 'invalid_number');
            }
            $rows[] = ['component_id' => $component, 'qty' => $qty['value'], 'position' => $position['value']];
        }
        try {
            return $this->db->transaction(function () use ($actor, $formatId, $expected, $rows, $requestId) {
                $this->lockLive($formatId);
                $live = $this->db->table('leela_cost_components')->whereIn('id', array_column($rows, 'component_id'))->whereNull('deleted_at')->pluck('id')->all();
                foreach ($rows as $row) {
                    if (! in_array($row['component_id'], $live, true)) {
                        throw new ValidationError('A line refers to a cost component that does not exist.', 'component_id', 'unknown_component');
                    }
                }
                $before = $this->lines($formatId);
                $this->db->table('leela_pack_format_lines')->where('pack_format_id', $formatId)->delete();
                foreach ($rows as $row) {
                    $this->db->table('leela_pack_format_lines')->insert(array_merge($row, ['id' => (string) Str::uuid(), 'pack_format_id' => $formatId]));
                }
                $this->casUpdate($formatId, $expected, [], $actor);
                $after = $this->lines($formatId);
                Audit::write($this->db, $actor, $this->table, $formatId, 'set_lines', ['lines' => $before], ['lines' => $after], null, $requestId);

                return $this->find($formatId) + ['lines' => $after];
            });
        } catch (\Throwable $error) {
            throw $this->mapError($error);
        }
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
        if ($has('notes')) {
            $data['notes'] = $this->limit(Values::text($values['notes']), 60000, 'Notes', 'notes');
        }
        if ($has('capacity_value')) {
            $capacity = Values::decimal($values['capacity_value'], 3, 12);
            if (! $capacity['ok'] || ($capacity['value'] !== null && (float) $capacity['value'] <= 0)) {
                throw new ValidationError('Capacity must be a number above 0.', 'capacity_value', 'invalid_number');
            }
            $data['capacity_value'] = $capacity['value'];
        }
        if ($has('capacity_unit')) {
            $unit = Values::blank($values['capacity_unit']) ? null : strtolower(trim((string) $values['capacity_unit']));
            if ($unit !== null && ! in_array($unit, self::UNITS, true)) {
                throw new ValidationError('Capacity Unit must be ml or g.', 'capacity_unit', 'unknown_unit');
            }
            $data['capacity_unit'] = $unit;
        }
        if ($has('units_per_carton')) {
            $n = Values::integer($values['units_per_carton'], 1);
            if (! $n['ok']) {
                throw new ValidationError('Units per Carton must be a whole number above 0.', 'units_per_carton', 'invalid_number');
            }
            $data['units_per_carton'] = $n['value'];
        }
        if ($has('packing_loss_pct')) {
            $loss = Values::decimal($values['packing_loss_pct'], 2, 5, 49.99);
            if (! $loss['ok'] || $loss['value'] === null) {
                throw new ValidationError('Packing Loss must be a number from 0 to below 50.', 'packing_loss_pct', 'invalid_number');
            }
            $data['packing_loss_pct'] = $loss['value'];
        }
        if ($has('active')) {
            $flag = Values::flag($values['active']);
            if ($flag === null) {
                throw new ValidationError('Active must be yes or no.', 'active', 'invalid_flag');
            }
            $data['active'] = $flag ? 1 : 0;
        }

        return $data;
    }

    protected function check(array $row): void
    {
        if ((($row['capacity_value'] ?? null) === null) !== (($row['capacity_unit'] ?? null) === null)) {
            throw new ValidationError('Capacity and Capacity Unit must be given together.', 'capacity_unit', 'capacity_pair');
        }
    }

    protected function uniqueCheck(array $row, string $id): void
    {
        $key = mb_strtolower(Values::spaced($row['name'] ?? null) ?? '');
        if ($key !== '' && $this->db->table($this->table)->whereNull('deleted_at')->where('id', '<>', $id)->where('name_key', $key)->exists()) {
            throw new ConflictError("A pack format named \"{$row['name']}\" already exists.", 'name', 'duplicate');
        }
    }

    protected function beforeDelete(array $row): void
    {
        $used = $this->db->table('leela_product_variants')->where('pack_format_id', $row['id'])->whereNull('deleted_at')->count();
        if ($used) {
            throw new ConflictError("This pack format is used by $used variant(s); deactivate it instead.");
        }
        $costings = $this->db->table('leela_variant_costings')->where('pack_format_id', $row['id'])->whereNull('deleted_at')->count();
        if ($costings) {
            throw new ConflictError("This pack format is used by $costings variant costing(s); deactivate it instead.");
        }
    }
}
