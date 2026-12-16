<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Contracts\OperatorDetails;
use App\Contracts\People\SuspensionRepository;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\SignIn\ClientService;
use App\Support\ActedBy;
use App\Support\Refusal;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\FixedOperatorDetails;

/**
 * `mh client add-key` (docs/design.md API-17, API-13, OPS-31): a frontend's key for a client on file,
 * made from the server for a system admin. It holds the mark of a first-party frontend and names the
 * client unless `--no-sign-in` is given, when it is a frontend's key with no mark; either is named as the
 * client is, printed once, and written on the audit path as the command line's for that person. Every
 * other live frontend's key is named; the keys that name the client and the keys of its name that name no
 * client are offered apart, revoked in the same step when a person at a terminal says so, and left
 * working otherwise, saying so; another client's key is never touched, and a key that signs people in is
 * never offered while a key with no mark is made. A person who holds global admin with no limit may make
 * the key whatever their role's other permissions, since global admin gives every permission, the mark
 * among them; a holding limited to one record never gives the mark. A person who may not make the
 * key, one suspended, a client not on file or removed, and no `--for` make nothing.
 */
final class ClientAddKeyTest extends IntegrationKeysTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->swap(OperatorDetails::class, new FixedOperatorDetails('server-host', 'operator'));
    }

    public function test_a_key_that_passes_on_sign_ins_is_made_for_a_client_on_file_and_printed_once(): void
    {
        $admin = $this->systemAdmin();
        $client = $this->client();

        [$exit, $output] = $this->runCommand('mh:client:add-key', ['--client' => $client->public_id, '--for' => $admin->public_id, '--own-sign-in-pages' => true]);

        $this->assertSame(0, $exit, $output);
        $text = $this->printed('Frontend key', $output);
        $key = $this->app->make(IntegrationKeyService::class)->liveKeyOf($text);
        $this->assertInstanceOf(IntegrationKey::class, $key);
        $this->assertSame([[Permission::SystemCallerAddressState, Permission::SystemSignInPass], $client->public_id, $client->name, $admin->public_id], [$key->listGrantedPermissions(), $key->client_id, $key->name, $key->made_by_person]);
        $this->assertStringContainsString('The key passes on sign-ins', $output);
        $entry = DB::table('audit_entries')->where('record_type', 'integrationKey')->where('record_public_id', $key->public_id)->where('action', 'created')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['commandLine', $admin->public_id, 'server-host', 'operator'], [$entry->actor_type, $entry->for_person_id, $entry->host, $entry->system_account]);
        $secret = substr($text, strrpos($text, '_') + 1);
        $this->assertStringNotContainsString($secret, (string) json_encode(DB::table('audit_entries')->where('record_public_id', $key->public_id)->get()), 'The secret is not on the trail.');
    }

    public function test_with_no_option_the_key_signs_people_in_and_with_no_sign_in_it_holds_no_mark_and_names_no_client(): void
    {
        $admin = $this->systemAdmin();
        $client = $this->client();

        [$byDefault, $marked] = $this->runCommand('mh:client:add-key', ['--client' => $client->public_id, '--for' => $admin->public_id]);
        [$unmarkedExit, $unmarked] = $this->runCommand('mh:client:add-key', ['--client' => $client->public_id, '--for' => $admin->public_id, '--no-sign-in' => true]);
        [$bothExit, $both] = $this->runCommand('mh:client:add-key', ['--client' => $client->public_id, '--for' => $admin->public_id, '--no-sign-in' => true, '--own-sign-in-pages' => true]);

        $this->assertSame([0, 0, 1], [$byDefault, $unmarkedExit, $bothExit], $marked.$unmarked.$both);
        $keys = $this->app->make(IntegrationKeyService::class);
        $markedKey = $keys->liveKeyOf($this->printed('Frontend key', $marked));
        $this->assertSame([[Permission::SystemCallerAddressState, Permission::SystemSignInPass], $client->public_id], [$markedKey?->listGrantedPermissions(), $markedKey?->client_id]);
        $this->assertStringContainsString('The key passes on sign-ins', $marked);
        $unmarkedKey = $keys->liveKeyOf($this->printed('Frontend key', $unmarked));
        $this->assertSame([[Permission::SystemCallerAddressState], null, $client->name], [$unmarkedKey?->listGrantedPermissions(), $unmarkedKey?->client_id, $unmarkedKey?->name]);
        $this->assertStringContainsString('The key passes on no sign-in', $unmarked);
        $this->assertStringContainsString('Nothing was done.', $both);
    }

    public function test_making_a_key_with_no_mark_never_offers_to_revoke_a_key_that_signs_people_in(): void
    {
        $admin = $this->systemAdmin();
        $client = $this->client();
        $serving = $this->app->make(IntegrationKeyService::class)->make('Serving', [Permission::SystemCallerAddressState, Permission::SystemSignInPass], null, null, $admin->publicId(), $client->public_id)->key;

        [$exit, $output] = $this->runCommand('mh:client:add-key', ['--client' => $client->public_id, '--for' => $admin->public_id, '--no-sign-in' => true], "yes\n");

        $this->assertSame(0, $exit, $output);
        $this->assertStringNotContainsString("Revoke {$serving->short_code}", $output);
        $this->assertStringContainsString("Left working: {$serving->short_code} (Serving)", $output);
        $this->assertNull($serving->fresh()?->revoked_at);
        $this->assertSame([], $this->announced(HookName::IntegrationKeyRevoked));
    }

    public function test_keys_matched_by_name_alone_are_offered_apart_and_keys_under_other_names_are_named(): void
    {
        $admin = $this->systemAdmin();
        $client = $this->client();
        $keys = $this->app->make(IntegrationKeyService::class);
        $serving = $keys->make('Serving', [Permission::SystemCallerAddressState, Permission::SystemSignInPass], null, null, $admin->publicId(), $client->public_id)->key;
        $byName = $keys->make($client->name, [Permission::SystemCallerAddressState], null, null, $admin->publicId())->key;
        $renamed = $keys->make('Renamed '.$this->ids->next()->value, [Permission::SystemCallerAddressState], null, null, $admin->publicId())->key;

        [$exit, $output] = $this->runCommand('mh:client:add-key', ['--client' => $client->public_id, '--for' => $admin->public_id], "yes\nno\n");

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString("{$renamed->short_code} ({$renamed->name})", $output, 'A key under another name is named.');
        $this->assertStringNotContainsString("Revoke {$renamed->short_code}", $output);
        $this->assertStringContainsString("Revoke {$serving->short_code} in the same step?", $output);
        $this->assertStringContainsString("Revoke {$byName->short_code} in the same step?", $output);
        $this->assertStringContainsString('which may belong to another frontend registered under the same name: '.$byName->short_code, $output);
        $this->assertNotNull($serving->fresh()?->revoked_at);
        $this->assertNull($byName->fresh()?->revoked_at, 'A key matched by name alone is revoked only on its own yes.');
        $this->assertNull($renamed->fresh()?->revoked_at);
    }

    public function test_a_global_admin_whose_role_carries_nothing_else_makes_the_key_with_the_mark(): void
    {
        $admin = $this->admin([Permission::SystemGlobalAdmin]);
        $client = $this->client();

        [$exit, $output] = $this->runCommand('mh:client:add-key', ['--client' => $client->public_id, '--for' => $admin['personId']]);

        $this->assertSame(0, $exit, $output);
        $key = $this->app->make(IntegrationKeyService::class)->liveKeyOf($this->printed('Frontend key', $output));
        $this->assertInstanceOf(IntegrationKey::class, $key);
        $this->assertSame([Permission::SystemCallerAddressState, Permission::SystemSignInPass], $key->listGrantedPermissions());
        $this->assertFalse($this->app->make(IntegrationKeyService::class)->getStatus($key)->outlivesMaker, 'The global admin stands behind the key they made.');
    }

    public function test_a_holding_limited_to_one_record_never_gives_the_mark(): void
    {
        $listId = $this->limitedToAList();
        $admin = $this->admin([...self::everyPermissionOf([Area::System]), Permission::SystemCallerAddressState]);
        $this->grantSystemAdminLimitedTo($admin['person'], $listId);

        [$exit, $output] = $this->runCommand('mh:client:add-key', ['--client' => $this->client()->public_id, '--for' => $admin['personId']]);

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('An API key cannot be given a permission you do not have.', $output);
    }

    public function test_on_a_terminal_the_clients_other_frontends_keys_are_revoked_in_the_same_step_when_asked(): void
    {
        $admin = $this->systemAdmin();
        $client = $this->client();
        $keys = $this->app->make(IntegrationKeyService::class);
        $byName = $keys->make($client->name, [Permission::SystemCallerAddressState], null, null, $admin->publicId())->key;
        $serving = $keys->make('Another name', [Permission::SystemCallerAddressState, Permission::SystemSignInPass], null, null, $admin->publicId(), $client->public_id)->key;
        $elsewhere = $keys->make($client->name, [Permission::SystemCallerAddressState, Permission::SystemSignInPass], null, null, $admin->publicId(), $this->client()->public_id)->key;

        [$exit, $output] = $this->runCommand('mh:client:add-key', ['--client' => $client->public_id, '--for' => $admin->public_id, '--own-sign-in-pages' => true], "yes\nyes\n");

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString("that name this client: {$serving->short_code} ({$serving->name})", $output);
        $this->assertStringContainsString("that name no client, which may belong to another frontend registered under the same name: {$byName->short_code} ({$byName->name})", $output);
        $this->assertStringContainsString("Revoked the frontend's key {$byName->short_code}.", $output);
        $this->assertStringContainsString("Revoked the frontend's key {$serving->short_code}.", $output);
        $this->assertNotNull($byName->fresh()?->revoked_at);
        $this->assertNotNull($serving->fresh()?->revoked_at);
        $this->assertNull($elsewhere->fresh()?->revoked_at, 'Another client\'s key of the same name is left alone.');
        $this->assertStringNotContainsString("Revoke {$elsewhere->short_code}", $output, 'It is named, and never offered.');
        $this->assertStringContainsString("{$elsewhere->short_code} ({$elsewhere->name})", $output);
        $this->assertSame([$serving->public_id, $byName->public_id], array_column($this->announced(HookName::IntegrationKeyRevoked), 'integrationKeyId'));
        $this->assertInstanceOf(IntegrationKey::class, $keys->liveKeyOf($this->printed('Frontend key', $output)));
    }

    public function test_off_a_terminal_and_when_the_answer_is_no_the_other_keys_are_left_working_and_it_says_so(): void
    {
        $admin = $this->systemAdmin();
        $client = $this->client();
        $old = $this->app->make(IntegrationKeyService::class)->make($client->name, [Permission::SystemCallerAddressState], null, null, $admin->publicId())->key;
        $options = ['--client' => $client->public_id, '--for' => $admin->public_id, '--own-sign-in-pages' => true];

        [$offTerminal, $off] = $this->runCommand('mh:client:add-key', $options);
        [$saidNo, $declined] = $this->runCommand('mh:client:add-key', $options, "no\nno\n");

        $this->assertSame([0, 0], [$offTerminal, $saidNo], $off.$declined);
        foreach ([$off, $declined] as $output) {
            $this->assertMatchesRegularExpression('/^Left working: .*'.preg_quote("{$old->short_code} ({$old->name})", '/').'/m', $output);
            $this->printed('Frontend key', $output);
        }
        $this->assertNull($old->fresh()?->revoked_at);
        $this->assertSame([], $this->announced(HookName::IntegrationKeyRevoked));
    }

    public function test_a_person_who_may_not_make_the_key_and_a_client_not_on_file_make_nothing(): void
    {
        $admin = $this->systemAdmin();
        $client = $this->client();
        $removed = $this->client();
        $this->app->make(ClientService::class)->remove($removed);
        $unmarked = $this->admin([...self::everyPermissionOf([Area::System]), Permission::SystemCallerAddressState]);
        $suspended = $this->systemAdmin();
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SuspensionRepository::class)->suspend($suspended, 'A test of suspension', ActedBy::person($this->callers->admin()['person'])));
        $before = DB::table('integration_keys')->count();

        foreach ([
            'no --for' => [['--client' => $client->public_id, '--own-sign-in-pages' => true], 'give --for=<person id>'],
            'nobody' => [['--client' => $client->public_id, '--for' => $this->ids->next()->value, '--own-sign-in-pages' => true], 'No person was found with the id --for names.'],
            'no client' => [['--for' => $admin->public_id, '--own-sign-in-pages' => true], '--client names no client'],
            'a client not on file' => [['--client' => $this->ids->next()->value, '--for' => $admin->public_id, '--own-sign-in-pages' => true], '--client names no client'],
            'a client removed' => [['--client' => $removed->public_id, '--for' => $admin->public_id, '--own-sign-in-pages' => true], '--client names no client'],
            'a person whose roles do not give the mark' => [['--client' => $client->public_id, '--for' => $unmarked['personId'], '--own-sign-in-pages' => true], 'An API key cannot be given a permission you do not have.'],
            'a person suspended' => [['--client' => $client->public_id, '--for' => $suspended->public_id, '--own-sign-in-pages' => true], 'suspended'],
        ] as $what => [$options, $said]) {
            [$exit, $output] = $this->runCommand('mh:client:add-key', $options);
            $this->assertSame(1, $exit, "{$what}: {$output}");
            $this->assertStringContainsString($said, $output, $what);
            $this->assertStringContainsString('Nothing was done.', $output, $what);
        }

        $this->assertSame($before, DB::table('integration_keys')->count());
    }

    /**
     * A system admin, whose starting role gives the mark.
     */
    private function systemAdmin(): Person
    {
        $person = $this->app->make(PersonFixture::class)->withSignIn();
        $this->app->make(SystemAdmins::class)->grant($person);

        return $person;
    }

    /**
     * A client of this test's own, registered.
     */
    private function client(): Client
    {
        return $this->app->make(ClientService::class)->register('Frontend '.$this->ids->next()->value, ['https://frontend-'.bin2hex(random_bytes(4)).'.example.org/sign-in/return'])->client;
    }

    /**
     * A value the command printed on a line of its own, after its label.
     *
     * @param  string  $label  The label, such as `Frontend key`.
     * @param  string  $output  What the command printed.
     */
    private function printed(string $label, string $output): string
    {
        $this->assertSame(1, preg_match('/^'.preg_quote($label, '/').': (\S+)$/m', $output, $found), $output);

        return $found[1] ?? '';
    }
}
