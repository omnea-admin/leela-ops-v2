<?php

namespace Leela\Ops\People;

use Leela\Ops\Support\DecodesJsonColumns;
use Leela\Support\ConflictError;
use Leela\Support\RecordService;
use Leela\Support\ValidationError;
use Leela\Support\Values;

/**
 * Service providers: the people who perform pujas, rituals and astro consultancy for Leela customers.
 * Their share of what the customer pays is set per booking (phase 4), so none is stored here.
 * A provider is linked to at most one omnea-api user (`user_id`), who signs in with OTP and holds a `service-*` role.
 */
final class ServiceProviderService extends RecordService
{
    use DecodesJsonColumns;

    public const STATUSES = ['active', 'inactive'];

    public const SPECIALITIES = ['puja', 'ritual', 'astro'];

    protected string $table = 'leela_service_providers';

    protected string $noun = 'service provider';

    protected array $searchColumns = ['name', 'phone', 'email', 'city', 'notes'];

    protected string $duplicateMessage = 'Another service provider is already linked to this user.';

    protected array $jsonColumns = ['specialities'];

    protected array $hiddenColumns = ['user_key'];

    public function deactivate(string $actor, string $id, mixed $version, ?string $requestId = null): array
    {
        return $this->update($actor, $id, $version, ['status' => 'inactive'], $requestId);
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
        foreach (['phone' => ['Phone', 40], 'email' => ['Email', 200], 'city' => ['City', 120], 'user_id' => ['User', 64], 'notes' => ['Notes', 60000]] as $column => [$label, $max]) {
            if ($has($column)) {
                $data[$column] = $this->limit(Values::text($values[$column]), $max, $label, $column);
            }
        }
        if ($has('specialities')) {
            $list = is_array($values['specialities']) ? $values['specialities'] : (Values::blank($values['specialities']) ? [] : preg_split('/\s*,\s*/', trim((string) $values['specialities'])));
            $out = [];
            foreach ($list as $item) {
                $speciality = Values::enumKey($item);
                if (! in_array($speciality, self::SPECIALITIES, true)) {
                    throw new ValidationError("Unknown speciality \"$item\" (puja, ritual or astro).", 'specialities', 'unknown_speciality');
                }
                $out[$speciality] = $speciality;
            }
            $data['specialities'] = $this->json(array_values($out));
        }
        if ($has('status')) {
            $status = Values::blank($values['status']) ? 'active' : Values::enumKey($values['status']);
            if (! in_array($status, self::STATUSES, true)) {
                throw new ValidationError("Unknown status \"{$values['status']}\" (active or inactive).", 'status', 'unknown_status');
            }
            $data['status'] = $status;
        }

        return $data;
    }

    protected function uniqueCheck(array $row, string $id): void
    {
        if (! empty($row['user_id']) && $this->db->table($this->table)->whereNull('deleted_at')->where('id', '<>', $id)->where('user_key', $row['user_id'])->exists()) {
            throw new ConflictError('Another service provider is already linked to this user.', 'user_id', 'duplicate');
        }
    }

    protected function statusesMatching(string $needle): array
    {
        return array_values(array_filter(self::STATUSES, fn ($s) => str_contains($s, mb_strtolower($needle))));
    }
}
