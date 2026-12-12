<?php

namespace Leela\Ops\People;

use Leela\Ops\Support\DecodesJsonColumns;
use Leela\Support\ConflictError;
use Leela\Support\RecordService;
use Leela\Support\ValidationError;
use Leela\Support\Values;

/**
 * Customers. Replaces the Shopify customer mirror and the old customer ops profile: the visit order and the
 * payment-collection weekdays (0 = Sunday ... 6 = Saturday) are fields of the customer.
 *
 * The customer type must be an active type from `leela_customer_types`. GSTIN is upper-cased and validated.
 * A customer is linked to at most one omnea-api user (`user_id`).
 */
final class CustomerService extends RecordService
{
    use DecodesJsonColumns;

    public const STATUSES = ['active', 'inactive'];

    public const GSTIN_RE = '/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/';

    /** column => [label, max length] */
    private const TEXT = [
        'first_name' => ['First Name', 120], 'last_name' => ['Last Name', 120], 'email' => ['Email', 200], 'phone' => ['Phone', 40],
        'alt_phone' => ['Alternate Phone', 40], 'peru' => ['Peru', 200], 'nagar' => ['Nagar', 200], 'geolocation_url' => ['Geolocation URL', 500],
        'ops_notes' => ['Ops Notes', 60000], 'user_id' => ['User', 64], 'shopify_gid' => ['Shopify id', 255],
    ];

    protected string $table = 'leela_customers';

    protected string $noun = 'customer';

    protected array $searchColumns = ['display_name', 'first_name', 'last_name', 'email', 'phone', 'alt_phone', 'peru', 'nagar', 'gstin'];

    protected string $duplicateMessage = 'Another customer is already linked to this user (or Shopify id).';

    protected array $checkMessages = [
        'leela_customers_gstin_ck' => 'GSTIN must be a valid 15-character GSTIN.',
        'leela_customers_visit_order_check' => 'Visit Order must be 0 or more.',
    ];

    protected array $jsonColumns = ['address', 'tags', 'collection_weekdays'];

    protected array $intColumns = ['version', 'visit_order'];

    protected array $hiddenColumns = ['user_key'];

    /** The active customer types, as code => label. */
    public function types(): array
    {
        return $this->db->table('leela_customer_types')->where('active', 1)->orderBy('label')->pluck('label', 'code')->all();
    }

    public function deactivate(string $actor, string $id, mixed $version, ?string $requestId = null): array
    {
        return $this->update($actor, $id, $version, ['status' => 'inactive'], $requestId);
    }

    protected function parse(array $values, bool $partial): array
    {
        $has = fn (string $key) => array_key_exists($key, $values);
        $data = [];
        if ($has('display_name') || ! $partial) {
            $name = Values::spaced($values['display_name'] ?? null)
                ?? Values::spaced(trim(($values['first_name'] ?? '').' '.($values['last_name'] ?? '')));
            if ($name === null) {
                throw new ValidationError('Name is required (display name, or first and last name).', 'display_name', 'missing_required_field');
            }
            $data['display_name'] = $this->limit($name, 200, 'Name', 'display_name');
        }
        foreach (self::TEXT as $column => [$label, $max]) {
            if ($has($column)) {
                $data[$column] = $this->limit(Values::text($values[$column]), $max, $label, $column);
            }
        }
        if ($has('customer_type')) {
            $type = Values::blank($values['customer_type']) ? 'consumer' : Values::enumKey($values['customer_type']);
            if (! $this->db->table('leela_customer_types')->where('code', $type)->where('active', 1)->exists()) {
                throw new ValidationError("Unknown customer type \"{$values['customer_type']}\".", 'customer_type', 'unknown_type');
            }
            $data['customer_type'] = $type;
        }
        if ($has('gstin')) {
            $gstin = Values::blank($values['gstin']) ? null : strtoupper(preg_replace('/\s+/', '', (string) $values['gstin']));
            if ($gstin !== null && ! preg_match(self::GSTIN_RE, $gstin)) {
                throw new ValidationError('GSTIN "'.trim((string) $values['gstin']).'" is not a valid 15-character GSTIN.', 'gstin', 'invalid_gstin');
            }
            $data['gstin'] = $gstin;
        }
        if ($has('visit_order')) {
            $n = Values::integer($values['visit_order']);
            if (! $n['ok']) {
                throw new ValidationError('Visit Order must be a whole number (0 or more).', 'visit_order', 'invalid_number');
            }
            $data['visit_order'] = $n['value'];
        }
        if ($has('collection_weekdays')) {
            $data['collection_weekdays'] = $this->json($this->weekdays($values['collection_weekdays']));
        }
        if ($has('tags')) {
            $data['tags'] = $this->json($this->tags($values['tags']));
        }
        if ($has('address')) {
            $address = $values['address'];
            if ($address !== null && ! is_array($address)) {
                throw new ValidationError('Address must be a set of named fields.', 'address', 'invalid_address');
            }
            $data['address'] = $address === null || $address === [] ? null : $this->json($address);
        }
        if ($has('status')) {
            $status = Values::blank($values['status']) ? 'active' : Values::enumKey($values['status']);
            if (! in_array($status, self::STATUSES, true)) {
                throw new ValidationError("Unknown customer status \"{$values['status']}\" (active or inactive).", 'status', 'unknown_status');
            }
            $data['status'] = $status;
        }

        return $data;
    }

    /** @return array<int, int> sorted, unique weekdays */
    private function weekdays(mixed $value): array
    {
        $days = is_array($value) ? $value : (Values::blank($value) ? [] : preg_split('/\s*,\s*/', trim((string) $value)));
        $out = [];
        foreach ($days as $day) {
            $n = Values::integer($day);
            if (! $n['ok'] || $n['value'] === null || $n['value'] > 6) {
                throw new ValidationError('Collection weekdays must be numbers from 0 (Sunday) to 6 (Saturday).', 'collection_weekdays', 'invalid_weekday');
            }
            $out[$n['value']] = $n['value'];
        }
        ksort($out);

        return array_values($out);
    }

    /** @return array<int, string> */
    private function tags(mixed $value): array
    {
        $tags = is_array($value) ? $value : (Values::blank($value) ? [] : preg_split('/\s*,\s*/', trim((string) $value)));
        $out = [];
        foreach ($tags as $tag) {
            $text = Values::spaced($tag);
            if ($text === null) {
                continue;
            }
            if (mb_strlen($text) > 60) {
                throw new ValidationError('A tag must be at most 60 characters.', 'tags', 'too_long');
            }
            $out[mb_strtolower($text)] ??= $text;
        }

        return array_values($out);
    }

    protected function uniqueCheck(array $row, string $id): void
    {
        if (! empty($row['user_id']) && $this->db->table($this->table)->whereNull('deleted_at')->where('id', '<>', $id)->where('user_key', $row['user_id'])->exists()) {
            throw new ConflictError('Another customer is already linked to this user.', 'user_id', 'duplicate');
        }
    }

    protected function statusesMatching(string $needle): array
    {
        return array_values(array_filter(self::STATUSES, fn ($s) => str_contains($s, mb_strtolower($needle))));
    }
}
