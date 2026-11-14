<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Contracts\OperatorFacts;
use App\Contracts\People\Suspensions;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\SignIn\ClientService;
use App\Support\Refusal;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\FixedOperatorFacts;

/**
 * `mh client add-key` (docs/design.md API-17, API-13, OPS-31): a frontend's key for a client on file,
 * made from the server for a system admin. With `--own-sign-in-pages` it holds the mark of a first-party
 * frontend and names the client, and without it it is a frontend's key with no mark; either is named as
 * the client is, printed once, and written on the audit path as the command line's for that person. The
 * client's other frontend's keys, those that name it and those of its name, are listed, revoked in the
 * same step when a person at a terminal says so, and left working otherwise, saying so; another client's
 * key is never touched. A person who may not make the key, one suspended, a client not on file or
 * removed, and no `--for` make nothing.
 */
final class ClientAddKeyTest extends IntegrationKeysTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(OperatorFacts::class, new FixedOperatorFacts('server-host', 'operator'));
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
        $this->assertSame([[Permission::SystemCallerAddressState, Permission::SystemSignInPass], $client->public_id, $client->name, $admin->public_id], [$key->givenPermissions(), $key->client_id, $key->name, $key->made_by_person]);
        $this->assertStringContainsString('The key passes on sign-ins', $output);
        $entry = DB::table('audit_entries')->where('record_kind', 'integrationKey')->where('record_public_id', $key->public_id)->where('action', 'created')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['commandLine', $admin->public_id, 'server-host', 'operator'], [$entry->actor_kind, $entry->for_person_id, $entry->host, $entry->system_account]);
        $secret = substr($text, strrpos($text, '_') + 1);
        $this->assertStringNotContainsString($secret, (string) json_encode(DB::table('audit_entries')->where('record_public_id', $key->public_id)->get()), 'The secret is not on the trail.');
    }

    public function test_without_the_option_the_key_holds_no_mark_and_names_no_client(): void
    {
        $admin = $this->systemAdmin();
        $client = $this->client();

        [$exit, $output] = $this->runCommand('mh:client:add-key', ['--client' => $client->public_id, '--for' => $admin->public_id]);

        $this->assertSame(0, $exit, $output);
        $key = $this->app->make(IntegrationKeyService::class)->liveKeyOf($this->printed('Frontend key', $output));
        $this->assertSame([[Permission::SystemCallerAddressState], null, $client->name], [$key?->givenPermissions(), $key?->client_id, $key?->name]);
        $this->assertStringNotContainsString('passes on sign-ins', $output);
    }

    public function test_on_a_terminal_the_clients_other_frontends_keys_are_revoked_in_the_same_step_when_asked(): void
    {
        $admin = $this->systemAdmin();
        $client = $this->client();
        $keys = $this->app->make(IntegrationKeyService::class);
        $byName = $keys->make($client->name, [Permission::SystemCallerAddressState], null, null, $admin->publicId())->key;
        $serving = $keys->make('Another name', [Permission::SystemCallerAddressState, Permission::SystemSignInPass], null, null, $admin->publicId(), $client->public_id)->key;
        $elsewhere = $keys->make($client->name, [Permission::SystemCallerAddressState, Permission::SystemSignInPass], null, null, $admin->publicId(), $this->client()->public_id)->key;

        [$exit, $output] = $this->runCommand('mh:client:add-key', ['--client' => $client->public_id, '--for' => $admin->public_id, '--own-sign-in-pages' => true], "yes\n");

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString("{$byName->short_code} ({$byName->name}), {$serving->short_code} ({$serving->name})", $output);
        $this->assertStringContainsString("Revoked the frontend's key {$byName->short_code}.", $output);
        $this->assertStringContainsString("Revoked the frontend's key {$serving->short_code}.", $output);
        $this->assertNotNull($byName->fresh()?->revoked_at);
        $this->assertNotNull($serving->fresh()?->revoked_at);
        $this->assertNull($elsewhere->fresh()?->revoked_at, 'Another client\'s key of the same name is left alone.');
        $this->assertStringNotContainsString($elsewhere->short_code, $output);
        $this->assertSame([$byName->public_id, $serving->public_id], array_column($this->announced(HookName::IntegrationKeyRevoked), 'integrationKeyId'));
        $this->assertInstanceOf(IntegrationKey::class, $keys->liveKeyOf($this->printed('Frontend key', $output)));
    }

    public function test_off_a_terminal_and_when_the_answer_is_no_the_other_keys_are_left_working_and_it_says_so(): void
    {
        $admin = $this->systemAdmin();
        $client = $this->client();
        $old = $this->app->make(IntegrationKeyService::class)->make($client->name, [Permission::SystemCallerAddressState], null, null, $admin->publicId())->key;
        $options = ['--client' => $client->public_id, '--for' => $admin->public_id, '--own-sign-in-pages' => true];

        [$offTerminal, $off] = $this->runCommand('mh:client:add-key', $options);
        [$saidNo, $declined] = $this->runCommand('mh:client:add-key', $options, "no\n");

        $this->assertSame([0, 0], [$offTerminal, $saidNo], $off.$declined);
        foreach ([$off, $declined] as $output) {
            $this->assertStringContainsString("Left working: {$old->short_code} ({$old->name})", $output);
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
        $unmarked = $this->admin(apart: [Permission::SystemCallerAddressState]);
        $suspended = $this->systemAdmin();
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Suspensions::class)->suspend($suspended, 'A test of suspension', $this->callers->admin()['person']));
        $before = DB::table('integration_keys')->count();

        foreach ([
            'no --for' => [['--client' => $client->public_id, '--own-sign-in-pages' => true], 'give --for=<person id>'],
            'nobody' => [['--client' => $client->public_id, '--for' => $this->ids->next()->value, '--own-sign-in-pages' => true], '--for names nobody on file.'],
            'no client' => [['--for' => $admin->public_id, '--own-sign-in-pages' => true], '--client names no client'],
            'a client not on file' => [['--client' => $this->ids->next()->value, '--for' => $admin->public_id, '--own-sign-in-pages' => true], '--client names no client'],
            'a client removed' => [['--client' => $removed->public_id, '--for' => $admin->public_id, '--own-sign-in-pages' => true], '--client names no client'],
            'a person whose roles do not give the mark' => [['--client' => $client->public_id, '--for' => $unmarked['personId'], '--own-sign-in-pages' => true], 'A key cannot be given a permission you do not hold.'],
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
        $this->app->make(SystemAdmins::class)->make($person);

        return $person;
    }

    /**
     * A client of this test's own, registered.
     */
    private function client(): Client
    {
        return $this->app->make(ClientService::class)->register('Frontend '.$this->ids->next()->value, ['https://frontend-'.bin2hex(random_bytes(4)).'.example.org/signIn/return'])->client;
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
