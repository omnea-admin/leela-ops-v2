<?php

namespace Leela\Ops\Tests\Suppliers;

use Illuminate\Support\Str;
use Leela\Ops\Articles\ArticleService;
use Leela\Ops\Costing\CostEvidenceService;
use Leela\Ops\Suppliers\SupplierQuoteService;
use Leela\Ops\Suppliers\SupplierService;
use Leela\Support\ConcurrentEditError;
use Leela\Support\ConflictError;
use Leela\Support\ValidationError;
use Leela\Ops\Tests\DatabaseTestCase;

/**
 * Translated from leela-ops tests/suppliers.test.mjs (suppliers, quotes, change price, database guards).
 * Not translated here: the pricing-revision link and the Excel import, which arrive with those modules.
 * Products and variants are real rows here (the quote foreign keys point at the catalogue).
 */
final class SuppliersTest extends DatabaseTestCase
{
    private const ACTOR = 'staff-7';

    private const P1 = '00000000-0000-4000-8000-000000000001';

    private const V11 = '00000000-0000-4000-8000-000000000011';

    private const V12 = '00000000-0000-4000-8000-000000000012';

    private SupplierService $leela_suppliers;

    private SupplierQuoteService $quotes;

    private static bool $catalogSeeded = false;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$catalogSeeded = false;
    }

    private static function seedCatalog(): void
    {
        if (self::$catalogSeeded) {
            return;
        }
        foreach ([1, 2, 3, 7, 50, 70, 90] as $n) {
            self::$db->insert(
                'INSERT INTO leela_products (id, name, handle, status, created_at, created_by, updated_at, updated_by) VALUES (?, ?, ?, "active", NOW(3), "t", NOW(3), "t")',
                [self::product($n), "Product $n", "product-$n"],
            );
        }
        foreach ([self::V11, self::V12] as $i => $id) {
            self::$db->insert(
                'INSERT INTO leela_product_variants (id, product_id, title, created_at, created_by, updated_at, updated_by) VALUES (?, ?, ?, NOW(3), "t", NOW(3), "t")',
                [$id, self::P1, 'Variant '.($i + 1)],
            );
        }
        self::$catalogSeeded = true;
    }

    protected function setUp(): void
    {
        self::seedCatalog();
        $this->leela_suppliers = new SupplierService(self::$db);
        $this->quotes = new SupplierQuoteService(self::$db);
    }

    private static function product(int $n): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', $n);
    }

    private function supplier(array $values = []): array
    {
        return $this->leela_suppliers->create(self::ACTOR, $values + ['name' => 'S'])['record'];
    }

    private function quote(string $supplierId, array $values = []): array
    {
        return $this->quotes->create(self::ACTOR, $values + ['supplier_id' => $supplierId, 'product_id' => self::P1, 'variant_id' => self::V11, 'purchase_price' => '10', 'valid_from' => '2026-01-01'])['record'];
    }

    private function fresh(string $id): array
    {
        return $this->quotes->find($id);
    }

    private function rawSupplier(string $name): string
    {
        $id = (string) Str::uuid();
        self::$db->insert('INSERT INTO leela_suppliers (id, name, created_at, created_by, updated_at, updated_by) VALUES (?, ?, NOW(3), "t", NOW(3), "t")', [$id, $name]);

        return $id;
    }

    public function test_database_guards_hold_for_writes_that_bypass_the_services(): void
    {
        $s = $this->rawSupplier('Raw');
        $ins = fn (array $x) => fn () => self::$db->insert(
            'INSERT INTO leela_supplier_products (id, supplier_id, product_id, variant_id, valid_from, valid_until, status, preferred, created_at, created_by, updated_at, updated_by)
             VALUES (UUID(), ?, ?, ?, ?, ?, ?, ?, NOW(3), "t", NOW(3), "t")',
            [$x['supplier'] ?? $s, $x['product'] ?? self::P1, $x['variant'] ?? null, $x['from'], $x['until'] ?? null, $x['status'] ?? 'active', $x['preferred'] ?? 0],
        );
        $ins(['from' => '2026-01-01', 'until' => '2026-03-31'])();
        $this->assertStringContainsString('leela_supplier_products_no_overlap', $this->failure($ins(['from' => '2026-03-01'])));
        $ins(['from' => '2026-04-01'])(); // adjacent window: fine
        $ins(['from' => '2026-02-01', 'status' => 'inactive'])(); // inactive quotes do not take part
        $ins(['from' => '2026-02-01', 'variant' => self::V11])(); // another scope (a specific variant)
        $this->assertStringContainsString('leela_sp_superseded_ck', $this->failure($ins(['from' => '2027-01-01', 'status' => 'superseded', 'product' => self::product(2)])));
        $this->assertStringContainsString('leela_supplier_products_validity_ck', $this->failure($ins(['from' => '2026-05-01', 'until' => '2026-04-01', 'product' => self::product(2)])));
        // An update cannot create an overlap either.
        $inactive = self::$db->table('leela_supplier_products')->where('supplier_id', $s)->where('status', 'inactive')->value('id');
        $this->assertStringContainsString('leela_supplier_products_no_overlap', $this->failure(fn () => self::$db->update('UPDATE leela_supplier_products SET status = "active" WHERE id = ?', [$inactive])));
        // One preferred active quote per product/variant, across suppliers.
        $ins(['from' => '2026-01-01', 'product' => self::product(3), 'preferred' => 1])();
        $s2 = $this->rawSupplier('Raw 2');
        $this->assertStringContainsString('leela_supplier_products_preferred_uq', $this->failure($ins(['supplier' => $s2, 'from' => '2026-01-01', 'product' => self::product(3), 'preferred' => 1])));
        $this->assertStringContainsString('leela_suppliers_gstin_ck', $this->failure(fn () => self::$db->update('UPDATE leela_suppliers SET gstin = "27abcde1234f1z5" WHERE id = ?', [$s])));
        $this->assertStringContainsString('foreign key', $this->failure(fn () => self::$db->delete('DELETE FROM leela_suppliers WHERE id = ?', [$s])));
        $this->assertStringContainsString('foreign key', $this->failure($ins(['supplier' => (string) Str::uuid(), 'from' => '2026-01-01'])));
        $this->assertStringContainsString('leela_suppliers_name_uq', $this->failure(fn () => $this->rawSupplier('  RAW ')));
    }

    public function test_suppliers_create_validate_uniqueness_versions_deactivate_soft_delete_audit(): void
    {
        $a = $this->supplier(['name' => 'Acme  Oils', 'supplier_code' => 'ACM', 'gstin' => ' 27abcde1234f1z5 ', 'lead_time_days' => '7', 'status' => 'active']);
        $this->assertSame('27ABCDE1234F1Z5', $a['gstin']);
        $this->assertSame('Acme Oils', $a['name']);
        $this->assertSame(1, $a['version']);
        $this->assertThrows(ConflictError::class, '/already exists/', fn () => $this->supplier(['name' => 'acme oils']));
        $this->assertThrows(ConflictError::class, '/Supplier Code "acm" is already used/', fn () => $this->supplier(['name' => 'Other', 'supplier_code' => 'acm']));
        $this->assertThrows(ValidationError::class, '/GSTIN/', fn () => $this->supplier(['name' => 'Bad GST', 'gstin' => '12345']));
        $this->assertThrows(ValidationError::class, '/Unknown supplier status/', fn () => $this->supplier(['name' => 'Bad status', 'status' => 'paused']));
        $this->assertThrows(ValidationError::class, '/Supplier Name is required/', fn () => $this->supplier(['name' => '']));
        $this->assertThrows(ValidationError::class, '/at most 12 characters/', fn () => $this->supplier(['name' => 'Long pin', 'pincode' => str_repeat('1', 13)]));

        $updated = $this->leela_suppliers->update(self::ACTOR, $a['id'], $a['version'], ['city' => 'Kochi', 'email' => '']);
        $this->assertSame('Kochi', $updated['city']);
        $this->assertNull($updated['email']);
        $this->assertSame($a['version'] + 1, $updated['version']);
        $this->assertThrows(ConcurrentEditError::class, '/changed by someone else/', fn () => $this->leela_suppliers->update(self::ACTOR, $a['id'], $a['version'], ['city' => 'X']));

        $this->quote($a['id'], ['product_id' => self::product(50), 'variant_id' => '']);
        $this->assertThrows(ConflictError::class, '/deactivate the supplier instead/', fn () => $this->leela_suppliers->delete(self::ACTOR, $a['id'], $updated['version']));
        $off = $this->leela_suppliers->deactivate(self::ACTOR, $a['id'], $updated['version']);
        $this->assertSame('inactive', $off['status']);

        $b = $this->supplier(['name' => 'Beta']);
        $gone = $this->leela_suppliers->delete(self::ACTOR, $b['id'], $b['version']);
        $this->assertNotNull($gone['deleted_at']);
        $this->assertNull($this->leela_suppliers->find($b['id']));
        $this->supplier(['name' => 'Beta']); // the name is free again after a soft delete

        $actions = self::$db->table('audit_log')->where('entity_table', 'leela_suppliers')->where('entity_id', $a['id'])->orderBy('id')->pluck('action')->all();
        $this->assertSame(['create', 'update', 'status_change'], $actions);
        $this->assertSame(['Acme Oils'], array_column($this->leela_suppliers->list(q: 'kochi')['rows'], 'name'));
        $this->assertSame(['Acme Oils'], array_column($this->leela_suppliers->list(q: 'inact')['rows'], 'name'));
        $this->assertArrayNotHasKey('name_key', $off);
    }

    public function test_create_is_idempotent_on_client_request_id_and_lists_page_by_cursor(): void
    {
        $first = $this->leela_suppliers->create(self::ACTOR, ['name' => 'Replay Co'], 'form-12345678');
        $again = $this->leela_suppliers->create(self::ACTOR, ['name' => 'Replay Co'], 'form-12345678');
        $this->assertTrue($first['created']);
        $this->assertFalse($again['created']);
        $this->assertSame($first['record']['id'], $again['record']['id']);
        $this->assertThrows(ValidationError::class, '/clientRequestId/', fn () => $this->leela_suppliers->create(self::ACTOR, ['name' => 'X'], 'short'));

        foreach (['Page A', 'Page B', 'Page C'] as $name) {
            $this->supplier(['name' => $name, 'city' => 'Pagetown']);
        }
        $one = $this->leela_suppliers->list(q: 'pagetown', take: 2);
        $this->assertCount(2, $one['rows']);
        $this->assertTrue($one['hasNextPage']);
        $two = $this->leela_suppliers->list(q: 'pagetown', take: 2, cursor: $one['nextCursor']);
        $this->assertCount(1, $two['rows']);
        $this->assertFalse($two['hasNextPage']);
        $names = array_merge(array_column($one['rows'], 'name'), array_column($two['rows'], 'name'));
        sort($names);
        $this->assertSame(['Page A', 'Page B', 'Page C'], $names);
    }

    public function test_quotes_supplier_link_validation_preferred_rule_overlap_superseded_final_versions_deactivate(): void
    {
        $s1 = $this->supplier(['name' => 'Quote One']);
        $s2 = $this->supplier(['name' => 'Quote Two']);
        $this->assertThrows(ValidationError::class, '/selected supplier does not exist/', fn () => $this->quote('00000000-0000-0000-0000-00000000abcd'));
        $this->assertThrows(ValidationError::class, '/Product must be/', fn () => $this->quote($s1['id'], ['product_id' => 'product-1']));
        $this->assertThrows(ValidationError::class, '/Variant must be/', fn () => $this->quote($s1['id'], ['variant_id' => '12']));
        $this->assertThrows(ValidationError::class, '/Valid From is required/', fn () => $this->quote($s1['id'], ['valid_from' => '']));
        $this->assertThrows(ValidationError::class, '/not a date/', fn () => $this->quote($s1['id'], ['valid_from' => '2026-02-30']));
        $this->assertThrows(ValidationError::class, '/Purchase Price must be a number/', fn () => $this->quote($s1['id'], ['purchase_price' => '-1']));

        $q1 = $this->quote($s1['id'], ['preferred' => 'true', 'purchase_price' => '₹1,250.5']);
        $this->assertSame('1250.5000', $q1['purchase_price']);
        $this->assertTrue($q1['preferred']);
        $q2 = $this->quote($s2['id'], ['preferred' => 'true']);
        $this->assertFalse($this->fresh($q1['id'])['preferred'], 'sibling un-preferred on create');
        $this->assertTrue(self::$db->table('audit_log')->where('entity_id', $q1['id'])->where('note', 'like', '%un-preferred%')->exists());
        // The update path keeps the rule too.
        $this->quotes->update(self::ACTOR, $q1['id'], $this->fresh($q1['id'])['version'], ['preferred' => 'true']);
        $this->assertFalse($this->fresh($q2['id'])['preferred']);
        $this->assertTrue($this->fresh($q1['id'])['preferred']);

        // Overlap for the same supplier + product/variant is refused; another variant is another scope.
        $this->assertThrows(ConflictError::class, '/validity overlaps/', fn () => $this->quote($s1['id'], ['valid_from' => '2026-06-01']));
        $this->quote($s1['id'], ['variant_id' => self::V12, 'valid_from' => '2026-06-01']);

        // Superseded is final; stale versions are refused.
        $sup = $this->quotes->update(self::ACTOR, $q1['id'], $this->fresh($q1['id'])['version'], ['status' => 'superseded', 'valid_until' => '2026-05-31', 'preferred' => 'false']);
        $this->assertSame('superseded', $sup['status']);
        $this->assertThrows(ConflictError::class, '/cannot be re-activated/', fn () => $this->quotes->update(self::ACTOR, $q1['id'], $sup['version'], ['status' => 'active']));
        $this->assertThrows(ConflictError::class, '/validity of a superseded quote/', fn () => $this->quotes->update(self::ACTOR, $q1['id'], $sup['version'], ['valid_until' => '2026-07-31']));
        $this->assertThrows(ConcurrentEditError::class, '/changed by someone else/', fn () => $this->quotes->update(self::ACTOR, $q1['id'], $sup['version'] - 1, ['notes' => 'x']));
        $this->assertThrows(ValidationError::class, '/Valid Until must be on or after/', fn () => $this->quotes->update(self::ACTOR, $q2['id'], $this->fresh($q2['id'])['version'], ['valid_until' => '2025-01-01']));
        $this->assertThrows(ValidationError::class, '/needs a Valid Until/', fn () => $this->quotes->update(self::ACTOR, $q2['id'], $this->fresh($q2['id'])['version'], ['status' => 'superseded']));

        $off = $this->quotes->deactivate(self::ACTOR, $q2['id'], $this->fresh($q2['id'])['version']);
        $this->assertSame('inactive', $off['status']);
        $this->assertFalse($off['preferred']);
        $this->assertSame($s2['id'], $off['supplier_id']);
        $this->assertSame(self::V11, $off['variant_id']);
        $this->assertCount(2, $this->quotes->list(filters: ['supplier_id' => $s1['id']])['rows']);
    }

    public function test_change_price_closes_the_old_quote_and_opens_the_new_one_in_one_transaction(): void
    {
        $s = $this->supplier(['name' => 'Price Co']);
        $q = $this->quote($s['id'], ['product_id' => self::product(7), 'variant_id' => '', 'preferred' => 'true', 'freight_cost' => '2', 'landed_cost' => '13', 'supplier_product_ref' => 'SP-OLD']);
        $this->assertThrows(ValidationError::class, '/New Purchase Price is required/', fn () => $this->quotes->changePrice(self::ACTOR, $q['id'], $q['version'], ['purchase_price' => '', 'effective_from' => '2026-07-01']));
        $this->assertThrows(ValidationError::class, '/Effective From is required/', fn () => $this->quotes->changePrice(self::ACTOR, $q['id'], $q['version'], ['purchase_price' => '11']));
        $this->assertThrows(ValidationError::class, '/must be after/', fn () => $this->quotes->changePrice(self::ACTOR, $q['id'], $q['version'], ['purchase_price' => '11', 'effective_from' => '2025-12-01']));
        $this->assertSame('active', $this->fresh($q['id'])['status'], 'a refused change leaves the quote untouched');

        ['superseded' => $old, 'created' => $new] = $this->quotes->changePrice(self::ACTOR, $q['id'], $q['version'], ['purchase_price' => '11.5', 'landed_cost' => '', 'effective_from' => '2026-07-01', 'change_notes' => 'new rate']);
        $this->assertSame('superseded', $old['status']);
        $this->assertSame('2026-06-30', $old['valid_until']);
        $this->assertFalse($old['preferred']);
        $this->assertSame($new['id'], $old['superseded_by_id']);
        $this->assertSame('active', $new['status']);
        $this->assertTrue($new['preferred']);
        $this->assertSame('11.5000', $new['purchase_price']);
        $this->assertSame('13.0000', $new['landed_cost'], 'blank keeps the old value');
        $this->assertSame('2.0000', $new['freight_cost']);
        $this->assertMatchesRegularExpression('/^SP-OLD-/', $new['supplier_product_ref']);
        $this->assertNull($new['valid_until']);
        $this->assertSame('new rate', $new['notes']);
        $this->assertThrows(ConflictError::class, '/already superseded|changed by someone else/', fn () => $this->quotes->changePrice(self::ACTOR, $q['id'], $q['version'], ['purchase_price' => '12', 'effective_from' => '2026-08-01']));

        // A stale version rolls the whole change back: no new quote appears.
        $count = self::$db->table('leela_supplier_products')->count();
        $this->assertThrows(ConcurrentEditError::class, '/changed by someone else/', fn () => $this->quotes->changePrice(self::ACTOR, $new['id'], $new['version'] + 3, ['purchase_price' => '12', 'effective_from' => '2026-09-01']));
        $this->assertSame($count, self::$db->table('leela_supplier_products')->count());
        $this->assertSame('active', $this->fresh($new['id'])['status']);

        // An inactive-but-preferred quote does not pass "preferred" on (another active quote holds it).
        $s2 = $this->supplier(['name' => 'Price Co 2']);
        $inactivePreferred = $this->quote($s2['id'], ['product_id' => self::product(70), 'variant_id' => '', 'preferred' => 'true']);
        self::$db->table('leela_supplier_products')->where('id', $inactivePreferred['id'])->update(['status' => 'inactive']);
        $this->quote($s['id'], ['product_id' => self::product(70), 'variant_id' => '', 'preferred' => 'true']);
        $fresh = $this->fresh($inactivePreferred['id']);
        $this->assertTrue($fresh['preferred'], 'setup: inactive quotes keep their flag');
        $changed = $this->quotes->changePrice(self::ACTOR, $fresh['id'], $fresh['version'], ['purchase_price' => '9', 'effective_from' => '2026-02-01']);
        $this->assertFalse($changed['created']['preferred'], 'the one-preferred rule is not broken by a price change of an inactive quote');

        $audits = self::$db->table('audit_log')->where('entity_table', 'leela_supplier_products')->whereIn('entity_id', [$q['id'], $new['id']])->whereIn('action', ['supersede', 'create'])->count();
        $this->assertSame(3, $audits); // create (original) + supersede + create (new)
    }

    public function test_two_writers_for_one_supplier_cannot_both_pass_the_overlap_check(): void
    {
        $s = $this->supplier(['name' => 'Race Co']);
        $values = ['supplier_id' => $s['id'], 'product_id' => self::product(90), 'purchase_price' => '5', 'valid_from' => '2026-01-01'];

        // Writer A has inserted its quote but not committed yet.
        self::$db->beginTransaction();
        $this->quotes->create(self::ACTOR, $values);

        // Writer B (a second connection) cannot see A's row. It must wait for A instead of slipping past the check.
        $other = self::secondConnection();
        $other->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $writerB = new SupplierQuoteService($other);
        $this->assertStringContainsString('Lock wait timeout', $this->failure(fn () => $writerB->create(self::ACTOR, ['valid_from' => '2026-03-01'] + $values)));

        self::$db->commit();
        $this->assertThrows(ConflictError::class, '/validity overlaps/', fn () => $writerB->create(self::ACTOR, ['valid_from' => '2026-03-01'] + $values));
        $this->assertSame(1, self::$db->table('leela_supplier_products')->where('product_id', self::product(90))->count());
    }
    public function test_articles_and_cost_evidence_point_at_real_suppliers(): void
    {
        $articles = new ArticleService(self::$db);
        $evidence = new CostEvidenceService(self::$db);
        $unknown = (string) Str::uuid();
        $s = $this->supplier(['name' => 'Linked Supplier']);

        $article = $articles->create(self::ACTOR, ['kind' => 'raw', 'name' => 'Supplied Resin', 'fill_unit' => 'g', 'supplier_id' => $s['id']])['record'];
        $this->assertSame($s['id'], $article['supplier_id']);
        $this->assertThrows(ValidationError::class, '/does not exist/', fn () => $articles->create(self::ACTOR, ['kind' => 'raw', 'name' => 'Orphan Resin', 'fill_unit' => 'g', 'supplier_id' => $unknown]));
        $this->assertThrows(ValidationError::class, '/does not exist/', fn () => $evidence->addEstimate(self::ACTOR, ['article_id' => $article['id'], 'cost_per_kg' => '5', 'valid_from' => '2026-12-01', 'source' => 'quote', 'supplier_id' => $unknown]));
        $this->assertThrows(ValidationError::class, '/does not exist/', fn () => $evidence->recordTrip(self::ACTOR, ['trip_date' => '2026-12-05'], [['article_id' => $article['id'], 'qty_kg' => '1', 'price_per_kg' => '1', 'supplier_id' => $unknown]]));
        $evidence->addEstimate(self::ACTOR, ['article_id' => $article['id'], 'cost_per_kg' => '5', 'valid_from' => '2026-12-01', 'source' => 'quote', 'supplier_id' => $s['id']]);

        $this->assertStringContainsString('foreign key', strtolower($this->failure(fn () => self::$db->update('UPDATE leela_articles SET supplier_id = ? WHERE id = ?', [$unknown, $article['id']]))));
        $this->assertStringContainsString('foreign key', strtolower($this->failure(fn () => self::$db->delete('DELETE FROM leela_suppliers WHERE id = ?', [$s['id']]))));

        // A supplier that is the usual supplier of a live article cannot be deleted, a deactivated one can stay.
        $this->assertThrows(ConflictError::class, '/usual supplier of 1 article/', fn () => $this->suppliers->delete(self::ACTOR, $s['id'], $s['version']));
        $this->assertSame('inactive', $this->suppliers->deactivate(self::ACTOR, $s['id'], $s['version'])['status']);
    }

    public function test_quotes_need_a_real_product_and_variant(): void
    {
        $s = $this->supplier(['name' => 'Catalogue Check']);
        $unknown = (string) Str::uuid();
        $this->assertThrows(ValidationError::class, '/does not exist/', fn () => $this->quote($s['id'], ['product_id' => $unknown, 'variant_id' => '']));
        $this->assertThrows(ValidationError::class, '/does not exist/', fn () => $this->quote($s['id'], ['variant_id' => $unknown]));
    }
}
