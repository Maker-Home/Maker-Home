<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Enums\Catalogue\Permission;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyAddresses;

/**
 * Where a key is established, as against an address new to it (docs/design.md SEC-28, SEC-63): the first
 * address it ever called from, and an address it called from on an earlier day within the days an address
 * is remembered. An address it has called from only today, beside another, is new to it, however many
 * calls it made from there today; the day after, it is established.
 */
final class KeyEstablishedAddressTest extends IntegrationKeysTestCase
{
    public function test_a_key_is_established_at_its_first_address_and_not_at_one_it_has_called_from_only_today(): void
    {
        $key = $this->newKey();
        $addresses = $this->app->make(KeyAddresses::class);
        $addresses->count($key, '198.51.100.71');
        foreach (range(1, 3) as $call) {
            $addresses->count($key, '203.0.113.72');
        }

        $this->assertTrue($addresses->isEstablished($key, '198.51.100.71'));
        $this->assertFalse($addresses->isEstablished($key, '203.0.113.72'), 'Calls from a new address today make it no less new.');
        $this->assertFalse($addresses->isEstablished($key, '192.0.2.73'));
    }

    public function test_an_address_a_key_called_from_on_an_earlier_day_is_established_and_one_forgotten_is_not(): void
    {
        $key = $this->newKey();
        $addresses = $this->app->make(KeyAddresses::class);
        $addresses->count($key, '198.51.100.81');
        $addresses->count($key, '203.0.113.82');

        $this->travel(1)->days();
        $addresses->count($key, '203.0.113.82');
        $nextDay = $addresses->isEstablished($key, '203.0.113.82');
        $this->travel(400)->days();
        $addresses->count($key, '203.0.113.82');
        $forgotten = $addresses->isEstablished($key, '203.0.113.82');

        $this->assertTrue($nextDay);
        $this->assertFalse($forgotten, 'An address not called from within the days an address is remembered is new again.');
        $this->assertTrue($addresses->isEstablished($key, '198.51.100.81'), 'The first address stays the key\'s own.');
    }

    /**
     * A key that has never called.
     */
    private function newKey(): IntegrationKey
    {
        return $this->app->make(IntegrationKeyService::class)->make('Key '.$this->ids->next()->value, [Permission::SystemJobView, Permission::SystemScheduledJobView], null, null, $this->ids->next())->key;
    }
}
