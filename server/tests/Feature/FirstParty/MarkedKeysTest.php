<?php

declare(strict_types=1);

namespace Tests\Feature\FirstParty;

use App\Enums\Catalogue\Permission;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Services\IntegrationKeys\IntegrationKeyService;
use Illuminate\Support\Facades\DB;

/**
 * A frontend's key with the mark of a first-party frontend (docs/design.md API-17, API-13): it is a
 * frontend's key, it names the one client it serves, recorded on the audit path by that client's id, and
 * no key is made that holds the mark without a client, names a client without the mark, or holds the mark
 * beside anything but stating the caller's address.
 */
final class MarkedKeysTest extends FirstPartyTestCase
{
    public function test_a_marked_key_is_a_frontends_key_that_names_its_client_on_the_trail(): void
    {
        $key = $this->frontend->key;

        $this->assertSame(IntegrationKeyType::Frontend, $key->type());
        $this->assertSame($this->frontend->client->public_id, $key->client_id);
        $changes = (string) DB::table('audit_entries')->where('record_type', 'integrationKey')->where('record_public_id', $key->public_id)->where('action', 'created')->value('changes');
        $this->assertStringContainsString($this->frontend->client->public_id, $changes, 'The trail names the client by its id.');
    }

    public function test_no_key_is_made_that_holds_the_mark_and_no_client_or_a_client_and_no_mark(): void
    {
        $keys = $this->app->make(IntegrationKeyService::class);
        $maker = $this->people->person()->publicId();
        $client = $this->frontend->client->public_id;
        foreach ([
            'the mark and no client' => [[Permission::SystemCallerAddressState, Permission::SystemSignInPass], null],
            'a client and no mark' => [[Permission::SystemCallerAddressState], $client],
            'the mark on a general key' => [[Permission::SystemSignInPass, Permission::SystemJobView, Permission::SystemScheduledJobView], $client],
            'the mark alone' => [[Permission::SystemSignInPass], $client],
        ] as $what => [$permissions, $clientId]) {
            $before = DB::table('integration_keys')->count();
            try {
                $keys->make('Refused', $permissions, null, null, $maker, $clientId);
                $this->fail("A key with {$what} is not made.");
            } catch (\InvalidArgumentException) {
                $this->assertSame($before, DB::table('integration_keys')->count(), "Nothing is written for a key with {$what}.");
            }
        }
    }
}
