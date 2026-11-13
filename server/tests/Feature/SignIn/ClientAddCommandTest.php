<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\OperatorFacts;
use App\Contracts\Permissions\SystemAdmins;
use App\Models\SignIn\Client;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\FixedOperatorFacts;

/**
 * The command `mh client add` (docs/design.md API-14, OPS-31, D185): a system admin registers a client
 * from the server, which is how the first client comes to exist; it prints the client's id and its
 * secret once, the write is the command line's for the admin named, and each return address is held to
 * the rule registerClient holds it to.
 */
final class ClientAddCommandTest extends SignInTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The command line's actor names the host and the account, which a run in the server's container
        // is told only by mh: the test states them, so it passes wherever it runs.
        $this->app->instance(OperatorFacts::class, new FixedOperatorFacts('server-host', 'operator'));
    }

    public function test_a_client_is_registered_for_a_system_admin_and_its_id_and_secret_are_printed_once(): void
    {
        $admin = $this->people->withSignIn();
        $this->app->make(SystemAdmins::class)->make($admin);
        $returnAddress = 'https://frontend-'.bin2hex(random_bytes(4)).'.localhost:8191/signIn/return';

        [$exit, $output] = $this->runCommand('mh:client:add', ['--for' => $admin->public_id, '--name' => 'Development frontend', '--return-address' => [$returnAddress]]);

        $this->assertSame(0, $exit, $output);
        $id = $this->printed('Client id', $output);
        $secret = $this->printed('Client secret', $output);
        $client = (new Client)->newQuery()->whereKey($id)->firstOrFail();
        $this->assertSame('Development frontend', $client->name);
        $this->assertSame([$returnAddress], $client->redirect_uris);
        $this->assertTrue(Hash::check($secret, $client->secret), 'The secret printed is the one kept as a hash.');
        $entry = DB::table('audit_entries')->where('record_kind', 'client')->where('record_public_id', $id)->where('action', 'created')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['commandLine', $admin->public_id, 'server-host', 'operator'], [$entry->actor_kind, $entry->for_person_id, $entry->host, $entry->system_account]);
        $this->assertStringNotContainsString($secret, (string) json_encode(DB::table('audit_entries')->where('record_public_id', $id)->get()));
        $tokens = $this->callers->exchange(['client' => $client, 'secret' => $secret, 'returnAddress' => $returnAddress], $this->callers->authorize(
            $this->callers->signedIn()['session'],
            ['client' => $client, 'secret' => $secret, 'returnAddress' => $returnAddress],
        ));
        $this->callOperation('GET', '/api/v1/tokens/current', headers: ['Authorization' => 'Bearer '.$tokens['access_token']])
            ->assertStatus(200)->assertJsonPath('clientId', $client->public_id);
    }

    public function test_the_name_and_the_return_addresses_are_asked_for_on_a_terminal(): void
    {
        $admin = $this->people->withSignIn();
        $this->app->make(SystemAdmins::class)->make($admin);
        $first = 'https://asked-'.bin2hex(random_bytes(4)).'.example.org/signedIn';
        $second = 'https://asked-'.bin2hex(random_bytes(4)).'.example.org/again';

        [$exit, $output] = $this->runCommand('mh:client:add', ['--for' => $admin->public_id], "Members' app\n{$first} {$second}\n");

        $this->assertSame(0, $exit, $output);
        $client = (new Client)->newQuery()->whereKey($this->printed('Client id', $output))->firstOrFail();
        $this->assertSame(["Members' app", [$first, $second]], [$client->name, $client->redirect_uris]);
    }

    public function test_nothing_is_registered_without_a_system_admin_named_or_with_an_address_the_rule_refuses(): void
    {
        $admin = $this->people->withSignIn();
        $this->app->make(SystemAdmins::class)->make($admin);
        $member = $this->people->withSignIn();
        $before = DB::table('oauth_clients')->count();
        $good = ['--name' => 'Refused', '--return-address' => ['https://refused.example.org/back']];

        $runs = [
            'no --for' => $this->runCommand('mh:client:add', $good),
            'a member' => $this->runCommand('mh:client:add', ['--for' => $member->public_id, ...$good]),
            'nobody' => $this->runCommand('mh:client:add', ['--for' => 'NoSuchPerson0000000001', ...$good]),
            'no name' => $this->runCommand('mh:client:add', ['--for' => $admin->public_id, '--return-address' => ['https://refused.example.org/back']]),
            'no address' => $this->runCommand('mh:client:add', ['--for' => $admin->public_id, '--name' => 'Refused']),
            'plain http' => $this->runCommand('mh:client:add', ['--for' => $admin->public_id, '--name' => 'Refused', '--return-address' => ['http://refused.example.org/back']]),
            'a loopback IP' => $this->runCommand('mh:client:add', ['--for' => $admin->public_id, '--name' => 'Refused', '--return-address' => ['https://127.0.0.1:8000/back']]),
        ];

        foreach ($runs as $case => [$exit, $output]) {
            $this->assertSame(1, $exit, $case);
            $this->assertStringContainsString('Nothing was done.', $output, $case);
        }
        $this->assertSame($before, DB::table('oauth_clients')->count());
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
