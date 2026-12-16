<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Contracts\HookAnnouncer;
use App\Contracts\NamedLock;
use App\Contracts\OperatorDetails;
use App\Contracts\People\SuspensionRepository;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\LogContextKey;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\ActedBy;
use App\Support\IntegrationKeys\KeyText;
use App\Support\Refusal;
use Database\Fixtures\PersonFixture;
use Illuminate\Log\Context\Repository as Context;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\FixedOperatorDetails;
use Tests\Support\IntegrationKeys\WorkBeforeLock;
use Tests\Support\MemoryLogger;

/**
 * `mh client add --frontend-key` (docs/design.md API-17, API-14, OPS-31): registering a frontend's client
 * from the server also makes the frontend's integration key, so a real install can make its first call.
 * The key holds the one permission a frontend's key holds, is made for the system admin named, is
 * printed once beside the client's id and secret, and is written on the audit path as the command line's
 * for that person, its secret reaching neither the audit trail, the hook's outbox row nor the log; the
 * frontend then states a caller's address with it. The client is registered with the frontend's
 * reauthentication's return address beside its sign-in's. A person the grant rules would not let make it, or who is
 * suspended, gets neither client nor key; a key that fails leaves no client; every live frontend's key is
 * named, whatever it is called; a name a client or a live frontend's key has already is refused off a
 * terminal and asked about on one, where the live frontend's keys of that name are revoked in the same
 * step when the person says so, saying that a frontend still using a revoked key then stops; a key of
 * the name made after the check and before the lock stops the run with nothing made. Without the
 * option only the client is made, with only the addresses given. With `--own-sign-in-pages` beside it the
 * key also holds the mark of a first-party frontend and names the client made in the same step, for a
 * person whose roles give the mark; the option alone, or for a person whose roles do not, makes nothing.
 */
final class ClientAddFrontendKeyTest extends IntegrationKeysTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->swap(OperatorDetails::class, new FixedOperatorDetails('server-host', 'operator'));
    }

    public function test_the_frontends_key_is_made_for_the_admin_printed_once_and_works_as_a_frontends_key(): void
    {
        $this->app->forgetInstance(HookAnnouncer::class);
        $this->app->forgetInstance(IntegrationKeyService::class);
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
        $admin = $this->app->make(PersonFixture::class)->withSignIn();
        $this->app->make(SystemAdmins::class)->grant($admin);
        $returnUrl = 'https://frontend-'.bin2hex(random_bytes(4)).'.localhost:8191/sign-in/return';

        [$exit, $output] = $this->runCommand('mh:client:add', ['--for' => $admin->public_id, '--name' => 'Frontend '.$this->ids->next()->value, '--return-address' => [$returnUrl], '--frontend-key' => true]);

        $this->assertSame(0, $exit, $output);
        $this->printed('Client id', $output);
        $this->printed('Client secret', $output);
        $text = $this->printed('Frontend key', $output);
        $key = $this->app->make(IntegrationKeyService::class)->liveKeyOf($text);
        $this->assertInstanceOf(IntegrationKey::class, $key);
        $this->assertSame([Permission::SystemCallerAddressState], $key->listGrantedPermissions());
        $this->assertSame($admin->public_id, $key->made_by_person);
        $entry = DB::table('audit_entries')->where('record_type', 'integrationKey')->where('record_public_id', $key->public_id)->where('action', 'created')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['commandLine', $admin->public_id, 'server-host', 'operator'], [$entry->actor_type, $entry->for_person_id, $entry->host, $entry->system_account]);
        $secret = substr($text, strrpos($text, '_') + 1);
        $this->assertSame(KeyText::SECRET_LENGTH, strlen($secret));
        $outbox = DB::table('hook_outbox')->where('name', HookName::IntegrationKeyCreated->value)->where('ids->integrationKeyId', $key->public_id)->get();
        $this->assertCount(1, $outbox, 'The real announcer wrote the hook.');
        $logged = (string) json_encode($log->entries());
        foreach (['the audit trail' => (string) json_encode(DB::table('audit_entries')->where('record_public_id', $key->public_id)->get()), 'the outbox' => (string) json_encode($outbox), 'the log' => $logged] as $where => $written) {
            $this->assertStringNotContainsString($secret, $written, "The secret is not in {$where}.");
            $this->assertStringNotContainsString($key->secret_hash, $written, "Its hash is not in {$where}.");
        }

        $signedIn = $this->callers->admin($admin);
        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: [...$signedIn['headers'], ...$this->withKey($text), 'MH-Caller-Address' => '198.51.100.31'])->assertStatus(200);
        $this->assertSame($key->public_id, $this->app->make(Context::class)->get(LogContextKey::VouchingIntegrationKeyId->value));
    }

    public function test_with_own_sign_in_pages_the_key_passes_on_sign_ins_for_the_client_made_with_it(): void
    {
        $admin = $this->app->make(PersonFixture::class)->withSignIn();
        $this->app->make(SystemAdmins::class)->grant($admin);

        [$exit, $output] = $this->runCommand('mh:client:add', [...$this->commandOptions($admin->public_id), '--frontend-key' => true, '--own-sign-in-pages' => true]);

        $this->assertSame(0, $exit, $output);
        $key = $this->app->make(IntegrationKeyService::class)->liveKeyOf($this->printed('Frontend key', $output));
        $this->assertInstanceOf(IntegrationKey::class, $key);
        $this->assertSame([Permission::SystemCallerAddressState, Permission::SystemSignInPass], $key->listGrantedPermissions());
        $this->assertSame($this->printed('Client id', $output), $key->client_id);
        $this->assertStringContainsString('The key passes on sign-ins: the frontend that holds it signs people in on its own pages, for this client alone.', $output);
        $this->assertFalse($this->app->make(IntegrationKeyService::class)->getStatus($key)->outlivesMaker, 'Its maker holds the mark by the starting role.');
    }

    public function test_own_sign_in_pages_alone_or_for_a_person_whose_roles_do_not_give_the_mark_makes_nothing(): void
    {
        $admin = $this->app->make(PersonFixture::class)->withSignIn();
        $this->app->make(SystemAdmins::class)->grant($admin);
        $unmarked = $this->admin([...self::everyPermissionOf([Area::System]), Permission::SystemCallerAddressState]);
        $before = $this->counts();

        [$alone, $aloneOutput] = $this->runCommand('mh:client:add', [...$this->commandOptions($admin->public_id), '--own-sign-in-pages' => true]);
        [$notHeld, $notHeldOutput] = $this->runCommand('mh:client:add', [...$this->commandOptions($unmarked['personId']), '--frontend-key' => true, '--own-sign-in-pages' => true]);
        [$plain, $plainOutput] = $this->runCommand('mh:client:add', [...$this->commandOptions($unmarked['personId']), '--frontend-key' => true]);

        $this->assertSame([1, 1, 0], [$alone, $notHeld, $plain], $aloneOutput.$notHeldOutput.$plainOutput);
        $this->assertStringContainsString('--own-sign-in-pages is about the frontend\'s key: give it with --frontend-key.', $aloneOutput);
        $this->assertStringContainsString('--for names nobody who may create a frontend\'s key: An API key cannot be given a permission you do not have. Nothing was done.', $notHeldOutput);
        $this->assertSame([$before[0] + 1, $before[1] + 1], $this->counts(), 'Only the run without the mark made a client and a key.');
    }

    public function test_a_frontend_is_registered_with_its_reauthentications_return_address_beside_its_sign_ins(): void
    {
        $admin = $this->app->make(PersonFixture::class)->withSignIn();
        $this->app->make(SystemAdmins::class)->grant($admin);
        $host = 'https://frontend-'.bin2hex(random_bytes(4)).'.example.org';

        [$exit, $output] = $this->runCommand('mh:client:add', ['--for' => $admin->public_id, '--name' => 'Frontend '.$this->ids->next()->value, '--return-address' => [$host.'/sign-in/return'], '--frontend-key' => true]);
        [$plainExit, $plainOutput] = $this->runCommand('mh:client:add', ['--for' => $admin->public_id, '--name' => 'Client '.$this->ids->next()->value, '--return-address' => [$host.'/back']]);

        $this->assertSame([0, 0], [$exit, $plainExit], $output.$plainOutput);
        $registered = static fn (string $id): mixed => json_decode((string) DB::table('oauth_clients')->where('public_id', $id)->value('redirect_uris'), true);
        $this->assertSame([$host.'/sign-in/return', $host.'/reauthentication/return', $host.'/checkout/return', $host.'/checkout/cancel'], $registered($this->printed('Client id', $output)));
        $this->assertSame([$host.'/back'], $registered($this->printed('Client id', $plainOutput)), 'A client that is not a frontend gets what it was given.');
    }

    public function test_without_the_option_no_key_is_made(): void
    {
        $admin = $this->app->make(PersonFixture::class)->withSignIn();
        $this->app->make(SystemAdmins::class)->grant($admin);
        $before = DB::table('integration_keys')->count();

        [$exit, $output] = $this->runCommand('mh:client:add', ['--for' => $admin->public_id, '--name' => 'Client '.$this->ids->next()->value, '--return-address' => ['https://client-'.bin2hex(random_bytes(4)).'.example.org/back']]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringNotContainsString('Frontend key', $output);
        $this->assertSame($before, DB::table('integration_keys')->count());
    }

    public function test_a_person_who_may_register_clients_and_not_state_addresses_gets_neither_client_nor_key(): void
    {
        $admin = $this->admin();
        $before = $this->counts();

        [$exit, $output] = $this->runCommand('mh:client:add', [...$this->commandOptions($admin['personId']), '--frontend-key' => true]);

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('Nothing was done.', $output);
        $this->assertSame($before, $this->counts());
    }

    public function test_a_suspended_admin_gets_neither_client_nor_key(): void
    {
        $admin = $this->app->make(PersonFixture::class)->withSignIn();
        $this->app->make(SystemAdmins::class)->grant($admin);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SuspensionRepository::class)->suspend($admin, 'A test of suspension', ActedBy::person($this->callers->admin()['person'])));
        $before = $this->counts();

        foreach ([[], ['--frontend-key' => true]] as $option) {
            [$exit, $output] = $this->runCommand('mh:client:add', [...$this->commandOptions($admin->public_id), ...$option]);
            $this->assertSame(1, $exit, $output);
            $this->assertStringContainsString('suspended', $output);
        }
        $this->assertSame($before, $this->counts());
    }

    public function test_a_key_that_fails_to_be_made_leaves_no_client(): void
    {
        $admin = $this->app->make(PersonFixture::class)->withSignIn();
        $this->app->make(SystemAdmins::class)->grant($admin);
        $this->swap(HookAnnouncer::class, new class implements HookAnnouncer
        {
            /**
             * Refuse the key's hook, as a failure while the key is made.
             *
             * @param  HookName  $hook  What happened.
             * @param  array<string, string|int|bool|null>  $about  What it is about.
             * @param  list<string>  $changedFields  The fields that changed.
             *
             * @throws \RuntimeException For the key's hook.
             */
            #[\Override]
            public function announce(HookName $hook, array $about, array $changedFields = []): void
            {
                if ($hook === HookName::IntegrationKeyCreated) {
                    throw new \RuntimeException('The key could not be made.');
                }
            }
        });
        $this->app->forgetInstance(IntegrationKeyService::class);
        $before = $this->counts();

        [$exit] = $this->runCommand('mh:client:add', [...$this->commandOptions($admin->public_id), '--frontend-key' => true]);

        $this->assertNotSame(0, $exit);
        $this->assertSame($before, $this->counts());
    }

    public function test_a_name_a_client_or_a_frontends_key_has_already_is_refused_off_a_terminal_and_asked_about_on_one(): void
    {
        $admin = $this->app->make(PersonFixture::class)->withSignIn();
        $this->app->make(SystemAdmins::class)->grant($admin);
        $options = [...$this->commandOptions($admin->public_id), '--frontend-key' => true];
        [$exit, $output] = $this->runCommand('mh:client:add', $options);
        $this->assertSame(0, $exit, $output);
        $clientId = $this->printed('Client id', $output);
        $before = $this->counts();

        [$offTerminal, $refused] = $this->runCommand('mh:client:add', $options);
        [$saidNo, $declined] = $this->runCommand('mh:client:add', $options, "no\n");
        $this->assertSame([1, 1], [$offTerminal, $saidNo]);
        $this->assertStringContainsString('the client '.$clientId, $refused);
        $this->assertStringContainsString('the frontend\'s key ', $refused);
        $this->assertStringContainsString('Nothing was done.', $declined);
        $this->assertSame($before, $this->counts());

        [$saidYes, $made] = $this->runCommand('mh:client:add', $options, "yes\nno\n");
        $this->assertSame(0, $saidYes, $made);
        $this->printed('Frontend key', $made);
        $this->assertSame([$before[0] + 1, $before[1] + 1], $this->counts());
        $this->assertNotNull($this->app->make(IntegrationKeyService::class)->liveKeyOf($this->printed('Frontend key', $output)), 'Not revoked when the answer was no.');
    }

    public function test_on_a_terminal_the_live_frontends_keys_of_the_name_are_revoked_in_the_same_step_when_asked(): void
    {
        $admin = $this->app->make(PersonFixture::class)->withSignIn();
        $this->app->make(SystemAdmins::class)->grant($admin);
        $options = [...$this->commandOptions($admin->public_id), '--frontend-key' => true];
        [, $first] = $this->runCommand('mh:client:add', $options);
        $lost = $this->printed('Frontend key', $first);
        $keys = $this->app->make(IntegrationKeyService::class);
        $lostKey = $keys->liveKeyOf($lost);
        $this->assertInstanceOf(IntegrationKey::class, $lostKey);

        [$exit, $output] = $this->runCommand('mh:client:add', $options, "yes\nyes\n");

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString("Revoked the frontend's key {$lostKey->short_code}.", $output);
        $this->assertSame(2, substr_count($output, 'Every call made with a revoked key is refused from that moment, so a frontend still using one serves nothing until it is given the new key.'), 'Said in the question and again once revoked.');
        $this->assertNull($keys->liveKeyOf($lost), 'The lost host\'s key is revoked.');
        $this->assertInstanceOf(IntegrationKey::class, $keys->liveKeyOf($this->printed('Frontend key', $output)));
        $entry = DB::table('audit_entries')->where('record_type', 'integrationKey')->where('record_public_id', $lostKey->public_id)->where('action', 'updated')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['commandLine', $admin->public_id], [$entry->actor_type, $entry->for_person_id]);
        $this->assertSame([['integrationKeyId' => $lostKey->public_id, 'madeByPersonId' => $admin->public_id]], $this->announced(HookName::IntegrationKeyRevoked));
    }

    public function test_a_frontends_key_of_the_name_made_after_the_check_stops_the_run_and_nothing_is_made(): void
    {
        $admin = $this->app->make(PersonFixture::class)->withSignIn();
        $this->app->make(SystemAdmins::class)->grant($admin);
        $name = 'Frontend '.$this->ids->next()->value;
        $options = [...$this->commandOptions($admin->public_id), '--name' => $name, '--frontend-key' => true];
        $keys = $this->app->make(IntegrationKeyService::class);
        $this->swap(NamedLock::class, new WorkBeforeLock($this->app->make(NamedLock::class), static function () use ($keys, $name, $admin): void {
            $keys->make($name, [Permission::SystemCallerAddressState], null, null, $admin->publicId());
        }));
        $before = $this->counts();

        [$exit, $output] = $this->runCommand('mh:client:add', $options);

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('What has the name '.$name.' changed while this ran, or another run held it: run it again. Nothing was done.', $output);
        $this->assertSame(0, DB::table('oauth_clients')->where('name', $name)->count(), 'No client of the name is registered.');
        $this->assertCount(1, $keys->liveFrontendKeysNamed($name), 'The key made meanwhile is the only one, and is not revoked.');
        $this->assertSame([$before[0], $before[1] + 1], $this->counts());
    }

    public function test_every_live_frontends_key_is_named_whatever_it_is_called(): void
    {
        $admin = $this->app->make(PersonFixture::class)->withSignIn();
        $this->app->make(SystemAdmins::class)->grant($admin);
        $other = $this->app->make(IntegrationKeyService::class)->make('Frontend '.$this->ids->next()->value, [Permission::SystemCallerAddressState], null, null, $admin->publicId())->key;

        [$exit, $output] = $this->runCommand('mh:client:add', [...$this->commandOptions($admin->public_id), '--frontend-key' => true]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString("{$other->short_code} ({$other->name})", $output);
    }

    /**
     * The options of a run that needs no terminal, under a name of this test's own.
     *
     * @param  string  $forId  The person it is for.
     * @return array<string, string|list<string>>
     */
    private function commandOptions(string $forId): array
    {
        return ['--for' => $forId, '--name' => 'Frontend '.$this->ids->next()->value, '--return-address' => ['https://frontend-'.bin2hex(random_bytes(4)).'.example.org/sign-in/return']];
    }

    /**
     * How many clients and how many keys there are.
     *
     * @return array{0: int, 1: int}
     */
    private function counts(): array
    {
        return [DB::table('oauth_clients')->count(), DB::table('integration_keys')->count()];
    }

    /**
     * A value the command printed on a line of its own, after its label.
     *
     * @param  string  $label  The label, such as `Client id`.
     * @param  string  $output  What the command printed.
     */
    private function printed(string $label, string $output): string
    {
        $this->assertSame(1, preg_match('/^'.preg_quote($label, '/').': (\S+)$/m', $output, $found), $output);

        return $found[1] ?? '';
    }
}
