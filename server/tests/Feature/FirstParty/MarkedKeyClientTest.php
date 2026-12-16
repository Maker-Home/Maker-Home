<?php

declare(strict_types=1);

namespace Tests\Feature\FirstParty;

use App\Contracts\OperatorDetails;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Permission;
use App\Services\IntegrationKeys\KeyGrantRules;
use App\Services\SignIn\ClientService;
use App\Support\Refusal;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\SignIn\SignInTestCase;
use Tests\Support\FixedOperatorDetails;

/**
 * A marked key names a client the first-party step can match (docs/design.md API-17): a return address
 * on a host in brackets, with an underscore or in letters other than a to z is one the rule for return
 * addresses takes and the step gives no origin for, so every call through a marked key for a client with
 * only such addresses would be refused. Making one is refused when the key is made, with the reason, by
 * the one rule both the API and the command line ask, and by the command that registers a client and its
 * marked key in one step.
 */
final class MarkedKeyClientTest extends SignInTestCase
{
    private const array MARKED = [Permission::SystemCallerAddressState, Permission::SystemSignInPass];

    public function test_a_marked_key_is_refused_for_a_client_none_of_whose_return_addresses_the_step_can_match(): void
    {
        $tail = strtolower(Str::random(8));
        $clients = $this->app->make(ClientService::class);
        $rules = $this->app->make(KeyGrantRules::class);
        // The run's tests share one database, and a client whose return address is no URI would break the
        // contract's check of every later list of clients, so what is registered here is rolled back.
        DB::beginTransaction();
        try {
            $unmatched = $clients->register('Unmatched '.$tail, ['https://[2001:db8::7]/sign-in/return', 'https://front_'.$tail.'.example.org/sign-in/return'])->client;
            $matched = $clients->register('Matched '.$tail, ['https://[2001:db8::8]/sign-in/return', 'https://front-'.$tail.'.example.org/sign-in/return'])->client;

            $refused = $rules->clientFor(self::MARKED, $unmatched->public_id);

            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame('invalidArgument', $refused->code->value);
            $this->assertSame(['clientId'], array_keys($refused->fields));
            $this->assertTrue($rules->clientFor(self::MARKED, $matched->public_id), 'One address the step can match is enough.');
        } finally {
            DB::rollBack();
        }
    }

    public function test_the_command_makes_no_client_and_no_marked_key_where_no_return_address_can_be_matched(): void
    {
        $this->swap(OperatorDetails::class, new FixedOperatorDetails('server-host', 'operator'));
        $admin = $this->app->make(PersonFixture::class)->withSignIn();
        $this->app->make(SystemAdmins::class)->grant($admin);
        $before = [DB::table('oauth_clients')->count(), DB::table('integration_keys')->count()];

        [$exit, $output] = $this->runCommand('mh:client:add', [
            '--for' => $admin->public_id,
            '--name' => 'Unmatched '.strtolower(Str::random(8)),
            '--return-address' => ['https://front_end.example.org/sign-in/return'],
            '--frontend-key' => true,
            '--own-sign-in-pages' => true,
        ]);

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('None of the redirect URIs is on a host a frontend can state as its own address', $output);
        $this->assertSame($before, [DB::table('oauth_clients')->count(), DB::table('integration_keys')->count()]);
    }
}
