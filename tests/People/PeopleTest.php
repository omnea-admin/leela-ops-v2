<?php

namespace Leela\Ops\Tests\People;

use Leela\Ops\People\CustomerService;
use Leela\Ops\People\ServiceProviderService;
use Leela\Ops\Tests\DatabaseTestCase;
use Leela\Support\ConflictError;
use Leela\Support\ValidationError;

final class PeopleTest extends DatabaseTestCase
{
    private const ACTOR = 'user-1';

    private function customers(): CustomerService
    {
        return new CustomerService(self::$db);
    }

    private function providers(): ServiceProviderService
    {
        return new ServiceProviderService(self::$db);
    }

    public function test_customer_types_are_seeded(): void
    {
        $types = $this->customers()->types();
        $this->assertSame('Pooja Store', $types['pooja_store']);
        $this->assertCount(7, $types);
    }

    public function test_a_customer_keeps_its_route_details_as_decoded_values(): void
    {
        $customer = $this->customers()->create(self::ACTOR, [
            'display_name' => '  Sri  Lakshmi Stores ', 'customer_type' => 'kiranam', 'phone' => '9876543210', 'gstin' => ' 37abcde1234f1z5 ',
            'nagar' => 'Budhawarpet', 'visit_order' => '3', 'collection_weekdays' => '5, 2,5', 'tags' => ['VIP', 'vip', 'wholesale'], 'address' => ['line1' => '12-3', 'city' => 'Kurnool'],
        ])['record'];
        $this->assertSame('Sri Lakshmi Stores', $customer['display_name']);
        $this->assertSame('37ABCDE1234F1Z5', $customer['gstin']);
        $this->assertSame([2, 5], $customer['collection_weekdays']);
        $this->assertSame(['VIP', 'wholesale'], $customer['tags']);
        $this->assertSame('Kurnool', $customer['address']['city']);
        $this->assertSame(3, $customer['visit_order']);
        $this->assertSame('active', $customer['status']);
    }

    public function test_customer_validation(): void
    {
        $this->assertThrows(ValidationError::class, '/Unknown customer type/', fn () => $this->customers()->create(self::ACTOR, ['display_name' => 'X', 'customer_type' => 'galaxy']));
        $this->assertThrows(ValidationError::class, '/not a valid 15-character GSTIN/', fn () => $this->customers()->create(self::ACTOR, ['display_name' => 'X', 'gstin' => '123']));
        $this->assertThrows(ValidationError::class, '/from 0 \(Sunday\) to 6/', fn () => $this->customers()->create(self::ACTOR, ['display_name' => 'X', 'collection_weekdays' => [7]]));
        $this->assertThrows(ValidationError::class, '/Name is required/', fn () => $this->customers()->create(self::ACTOR, ['phone' => '1']));
        $named = $this->customers()->create(self::ACTOR, ['first_name' => 'Ravi', 'last_name' => 'Kumar'])['record'];
        $this->assertSame('Ravi Kumar', $named['display_name']);
        $this->assertSame('consumer', $named['customer_type']);
    }

    public function test_the_database_refuses_bad_customer_rows(): void
    {
        $customer = $this->customers()->create(self::ACTOR, ['display_name' => 'Bypass'])['record'];
        $this->assertStringContainsString('leela_customers_weekdays_check', $this->failure(fn () => self::$db->statement("UPDATE leela_customers SET collection_weekdays = '{\"a\": 1}' WHERE id = '{$customer['id']}'")));
        $this->assertStringContainsString('leela_customers_gstin_ck', $this->failure(fn () => self::$db->statement("UPDATE leela_customers SET gstin = '37abcde1234f1z5' WHERE id = '{$customer['id']}'")));
        $this->assertStringContainsString('foreign key', strtolower($this->failure(fn () => self::$db->statement("UPDATE leela_customers SET customer_type = 'nope' WHERE id = '{$customer['id']}'"))));
    }

    public function test_one_user_links_to_at_most_one_live_customer(): void
    {
        $this->customers()->create(self::ACTOR, ['display_name' => 'Linked', 'user_id' => '501']);
        $this->assertThrows(ConflictError::class, '/already linked/', fn () => $this->customers()->create(self::ACTOR, ['display_name' => 'Second', 'user_id' => '501']));
    }

    public function test_service_providers_have_specialities_and_a_linked_user(): void
    {
        $provider = $this->providers()->create(self::ACTOR, ['name' => 'Pandit Rao', 'specialities' => 'Puja, astro, puja', 'phone' => '9000000000', 'user_id' => '900'])['record'];
        $this->assertSame(['puja', 'astro'], $provider['specialities']);
        $this->assertThrows(ConflictError::class, '/already linked/', fn () => $this->providers()->create(self::ACTOR, ['name' => 'Other', 'user_id' => '900']));
        $this->assertThrows(ValidationError::class, '/Unknown speciality/', fn () => $this->providers()->create(self::ACTOR, ['name' => 'Yogi', 'specialities' => ['yoga']]));
        $off = $this->providers()->deactivate(self::ACTOR, $provider['id'], $provider['version']);
        $this->assertSame('inactive', $off['status']);
        $this->assertSame(2, $off['version']);
    }
}
