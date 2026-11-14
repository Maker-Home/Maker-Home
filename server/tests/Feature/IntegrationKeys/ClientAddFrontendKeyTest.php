<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Contracts\OperatorFacts;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Permission;
use App\Enums\LogContextKey;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\IntegrationKeys\IntegrationKeyService;
use Database\Fixtures\PersonFixture;
use Illuminate\Log\Context\Repository as Context;
use Illuminate\Support\Facades\DB;
use Tests\Support\FixedOperatorFacts;

/**
 * `mh client add --frontend-key` (docs/design.md API-17, API-14, OPS-31): registering a frontend's client
 * from the server also makes the frontend's integration key, so a real install can make its first call.
 * The key holds the one permission a frontend's key holds, is made for the system admin named, is
 * printed once beside the client's id and secret, and is written on the audit path as the command line's
 * for that person; the frontend then states a caller's address with it. The client is registered with
 * the frontend's fresh proof's return address beside its sign-in's. Without the option only the client
 * is made, with only the addresses given.
 */
final class ClientAddFrontendKeyTest extends IntegrationKeysTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(OperatorFacts::class, new FixedOperatorFacts('server-host', 'operator'));
    }

    public function test_the_frontends_key_is_made_for_the_admin_printed_once_and_works_as_a_frontends_key(): void
    {
        $admin = $this->app->make(PersonFixture::class)->withSignIn();
        $this->app->make(SystemAdmins::class)->make($admin);
        $returnAddress = 'https://frontend-'.bin2hex(random_bytes(4)).'.localhost:8191/signIn/return';

        [$exit, $output] = $this->runCommand('mh:client:add', ['--for' => $admin->public_id, '--name' => 'Frontend '.$this->ids->next()->value, '--return-address' => [$returnAddress], '--frontend-key' => true]);

        $this->assertSame(0, $exit, $output);
        $this->printed('Client id', $output);
        $this->printed('Client secret', $output);
        $text = $this->printed('Frontend key', $output);
        $key = $this->app->make(IntegrationKeyService::class)->liveKeyOf($text);
        $this->assertInstanceOf(IntegrationKey::class, $key);
        $this->assertSame([Permission::SystemCallerAddressState], $key->givenPermissions());
        $this->assertSame($admin->public_id, $key->made_by_person);
        $entry = DB::table('audit_entries')->where('record_kind', 'integrationKey')->where('record_public_id', $key->public_id)->where('action', 'created')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['commandLine', $admin->public_id, 'server-host', 'operator'], [$entry->actor_kind, $entry->for_person_id, $entry->host, $entry->system_account]);
        $this->assertStringNotContainsString($text, (string) json_encode(DB::table('audit_entries')->where('record_public_id', $key->public_id)->get()));

        $signedIn = $this->callers->admin($admin);
        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: [...$signedIn['headers'], ...$this->withKey($text), 'MH-Caller-Address' => '198.51.100.31'])->assertStatus(200);
        $this->assertSame($key->public_id, $this->app->make(Context::class)->get(LogContextKey::VouchingIntegrationKeyId->value));
    }

    public function test_a_frontend_is_registered_with_its_fresh_proofs_return_address_beside_its_sign_ins(): void
    {
        $admin = $this->app->make(PersonFixture::class)->withSignIn();
        $this->app->make(SystemAdmins::class)->make($admin);
        $host = 'https://frontend-'.bin2hex(random_bytes(4)).'.example.org';

        [$exit, $output] = $this->runCommand('mh:client:add', ['--for' => $admin->public_id, '--name' => 'Frontend '.$this->ids->next()->value, '--return-address' => [$host.'/signIn/return'], '--frontend-key' => true]);
        [$plainExit, $plainOutput] = $this->runCommand('mh:client:add', ['--for' => $admin->public_id, '--name' => 'Client '.$this->ids->next()->value, '--return-address' => [$host.'/back']]);

        $this->assertSame([0, 0], [$exit, $plainExit], $output.$plainOutput);
        $registered = static fn (string $id): mixed => json_decode((string) DB::table('oauth_clients')->where('public_id', $id)->value('redirect_uris'), true);
        $this->assertSame([$host.'/signIn/return', $host.'/freshProof/return'], $registered($this->printed('Client id', $output)));
        $this->assertSame([$host.'/back'], $registered($this->printed('Client id', $plainOutput)), 'A client that is not a frontend gets what it was given.');
    }

    public function test_without_the_option_no_key_is_made(): void
    {
        $admin = $this->app->make(PersonFixture::class)->withSignIn();
        $this->app->make(SystemAdmins::class)->make($admin);
        $before = DB::table('integration_keys')->count();

        [$exit, $output] = $this->runCommand('mh:client:add', ['--for' => $admin->public_id, '--name' => 'Client '.$this->ids->next()->value, '--return-address' => ['https://client-'.bin2hex(random_bytes(4)).'.example.org/back']]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringNotContainsString('Frontend key', $output);
        $this->assertSame($before, DB::table('integration_keys')->count());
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
