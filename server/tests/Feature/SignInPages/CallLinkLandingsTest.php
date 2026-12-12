<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\ActorContext;
use App\Contracts\HookAnnouncer;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\People\SuspensionRepository;
use App\Contracts\Permissions\SystemAdmins;
use App\Contracts\ReauthenticationVerifier;
use App\Contracts\SignInPages\SetUpLinks;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\AddressVoucher;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\RateLimits\TrustedCallerAddress;
use App\Support\Api\KeyOnlyCallerIdentifier;
use App\Support\Audit\Actor;
use App\Support\FirstParty\FirstPartyCall;
use App\Support\Hooks\HookQueue;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\FakeActorContext;
use Tests\Support\FirstParty\MarkedFrontend;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\FirstParty\OnlyFrontends;

/**
 * Every link a call of the API causes lands on the first-party frontend that made the call (docs/design.md
 * API-13, SEC-20), whether the call was for the caller or, as an admin's, for another person: an admin's
 * change of a member's sign-in address, an address for messages typed on a record, the link asked again
 * for it, and a set-up link. Two frontends are registered in each test, and the calls go through the later
 * one, which is not the frontend on file. A call lands on the origin the frontend stated where that is
 * its client's, and otherwise on the client's first; a call that states no caller's address lands there
 * too. A call through an app whose key lacks the mark falls through to the frontend on file, and so does
 * the command line, which no call caused.
 */
final class CallLinkLandingsTest extends SignInPagesTestCase
{
    private string $hookQueue;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->hookQueue = 'callLinkLandings'.Str::random(12);
        $this->swap(HookQueue::class, new HookQueue($this->hookQueue, $this->hookQueue.'-deliveries'));
        $this->app->forgetInstance(HookAnnouncer::class);
        foreach ([SuspensionRepository::class, PersonRepository::class, SignInAddressRepository::class, PersonMerger::class, GuardianshipRepository::class, HouseholdRepository::class] as $holdsAnnouncer) {
            $this->app->forgetInstance($holdsAnnouncer);
        }
        // An admin's change asks a recent reauthentication, which is not what these tests are about.
        $reauthentications = new ScriptedReauthentications;
        $reauthentications->given = true;
        $this->swap(ReauthenticationVerifier::class, $reauthentications);
    }

    public function test_an_admins_change_of_a_members_address_lands_on_the_frontend_the_admin_called_through(): void
    {
        $member = $this->people->withSignIn();
        $new = 'changed-'.Str::lower(Str::random(10)).'@example.org';
        $admin = $this->systemAdmin()['headers'];
        $through = null;

        $link = $this->among(function () use (&$through): void {
            $this->frontend();
            $this->travel(5)->seconds();
            $through = $this->frontend();
        }, function () use (&$through, $member, $new, $admin): string {
            $this->assertInstanceOf(MarkedFrontend::class, $through);
            $this->changeAddress($member, $new, $through->headers(null, $admin))->assertStatus(202);
            $this->workQueue();

            return $this->sentLink(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $new);
        });

        $this->assertInstanceOf(MarkedFrontend::class, $through);
        $this->assertLandsOn($through->origin, $link);
    }

    public function test_through_a_client_of_two_addresses_the_link_lands_on_the_one_the_browser_used_and_a_forged_one_on_its_first(): void
    {
        $admin = $this->systemAdmin()['headers'];
        $through = null;

        $links = $this->among(function () use (&$through): void {
            $through = $this->frontend(2);
        }, function () use (&$through, $admin): array {
            $this->assertInstanceOf(MarkedFrontend::class, $through);
            $used = 'https://'.parse_url($through->client->redirect_uris[1], PHP_URL_HOST);
            $links = [];
            foreach ([$used, 'https://forged.example.org'] as $stated) {
                $new = 'stated-'.Str::lower(Str::random(10)).'@example.org';
                $this->changeAddress($this->people->withSignIn(), $new, $through->headers(null, [...$admin, FirstPartyCall::ORIGIN_HEADER => $stated]))->assertStatus(202);
                $this->workQueue();
                $links[] = [$this->sentLink(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $new), $used];
            }

            return $links;
        });

        $this->assertInstanceOf(MarkedFrontend::class, $through);
        $this->assertLandsOn($links[0][1], $links[0][0]);
        $this->assertLandsOn($through->origin, $links[1][0]);
    }

    public function test_a_call_through_a_frontend_that_states_no_callers_address_still_lands_on_it(): void
    {
        $member = $this->people->withSignIn();
        $new = 'noaddress-'.Str::lower(Str::random(10)).'@example.org';
        $admin = $this->systemAdmin()['headers'];
        $through = null;

        $link = $this->among(function () use (&$through): void {
            $this->frontend();
            $this->travel(5)->seconds();
            $through = $this->frontend();
        }, function () use (&$through, $member, $new, $admin): string {
            $this->assertInstanceOf(MarkedFrontend::class, $through);
            $headers = $through->headers(null, $admin);
            unset($headers[TrustedCallerAddress::STATED_ADDRESS_HEADER]);
            $this->changeAddress($member, $new, $headers)->assertStatus(202);
            $this->workQueue();

            return $this->sentLink(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $new);
        });

        $this->assertInstanceOf(MarkedFrontend::class, $through);
        $this->assertLandsOn($through->origin, $link);
    }

    public function test_an_admins_change_through_an_app_whose_key_lacks_the_mark_lands_on_the_frontend_on_file(): void
    {
        $member = $this->people->withSignIn();
        $new = 'unmarked-'.Str::lower(Str::random(10)).'@example.org';
        $admin = $this->systemAdmin()['headers'];
        $onFile = null;

        $link = $this->among(function () use (&$onFile): void {
            $onFile = $this->frontend()->origin;
        }, function () use ($member, $new, $admin): string {
            $this->changeAddress($member, $new, [...$admin, ...$this->unmarkedKeyHeaders()])->assertStatus(202);
            $this->workQueue();

            return $this->sentLink(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $new);
        });

        $this->assertLandsOn($onFile, $link);
    }

    public function test_an_address_for_messages_typed_through_a_frontend_and_asked_again_there_lands_on_it(): void
    {
        $typed = 'typed-'.Str::lower(Str::random(10)).'@example.org';
        $signedIn = $this->callers->signedIn();
        $through = null;

        $links = $this->among(function () use (&$through): void {
            $this->frontend();
            $this->travel(5)->seconds();
            $through = $this->frontend();
        }, function () use (&$through, $typed, $signedIn): array {
            $this->assertInstanceOf(MarkedFrontend::class, $through);
            $path = '/api/v1/people/'.$signedIn['person']->public_id;
            $as = $through->headers(null, $signedIn['headers']);
            $this->callOperation('PATCH', $path, ['email' => $typed], $this->withTagOf($path, $as))->assertStatus(200);
            $this->workHooks();
            $this->callOperation('POST', $path.'/sendEmailConfirmationLink', null, $as)->assertStatus(202);
            $this->workQueue();

            return array_map(static fn (object $sent): string => (string) ($sent->secrets['link'] ?? ''), $this->notifier->to(SignInPagesNotices::MESSAGE_ADDRESS_LINK, $typed));
        });

        $this->assertInstanceOf(MarkedFrontend::class, $through);
        $this->assertCount(2, $links, 'One link when it is typed, and one when it is asked again.');
        foreach ($links as $link) {
            $this->assertLandsOn($through->origin, $link);
        }
    }

    public function test_a_set_up_link_asked_in_a_call_through_a_frontend_lands_on_it(): void
    {
        $person = $this->people->withSignIn();
        $address = $this->addressOf($person);
        $through = null;

        $link = $this->among(function () use (&$through): void {
            $this->frontend();
            $this->travel(5)->seconds();
            $through = $this->frontend();
        }, function () use (&$through, $person, $address): string {
            $this->assertInstanceOf(MarkedFrontend::class, $through);
            $this->app->make(ActorContext::class)->actingAs(self::callThrough($through), function () use ($person): void {
                DB::transaction(function () use ($person): void {
                    $this->app->make(SetUpLinks::class)->send($person);
                });
            });
            $this->workQueue();

            return $this->sentLink(SignInPagesNotices::SET_UP_LINK, $address);
        });

        $this->assertInstanceOf(MarkedFrontend::class, $through);
        $this->assertLandsOn($through->origin, $link);
    }

    public function test_the_command_line_lands_on_the_frontend_on_file(): void
    {
        $for = $this->people->person();
        $onFile = null;

        $printed = $this->among(function () use (&$onFile): void {
            $onFile = $this->frontend()->origin;
            $this->travel(5)->seconds();
            $this->frontend();
        }, function () use ($for): string {
            $address = 'command-'.Str::lower(Str::random(10)).'@example.org';
            [$exitCode, $output] = $this->runCommand('mh:admin:add', ['address' => $address, '--name' => 'Sample Admin', '--for' => $for->public_id]);
            $this->assertSame(0, $exitCode, $output);
            $this->assertSame(1, preg_match('#(https://\S+\?secret=[A-Za-z0-9_-]{43})#', $output, $printed), $output);

            return $printed[1] ?? '';
        });

        $this->assertLandsOn($onFile, $printed);
    }

    /**
     * Change another person's sign-in address, as an admin who saw their ID.
     *
     * @param  Person  $person  The person.
     * @param  string  $address  The new address.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function changeAddress(Person $person, string $address, array $headers): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/changeSignInAddress', ['newAddress' => $address, 'idTypeSeen' => 'Driver license'], $headers);
    }

    /**
     * The headers of an app's key that may state the caller's address and lacks the mark.
     *
     * @return array<string, string>
     */
    private function unmarkedKeyHeaders(): array
    {
        $maker = $this->people->person();
        $this->app->make(SystemAdmins::class)->grant($maker);
        $made = $this->app->make(IntegrationKeyService::class)->make('App '.Str::random(8), [Permission::SystemCallerAddressState], null, null, $maker->publicId());

        return [KeyOnlyCallerIdentifier::KEY_HEADER => $made->text->text(), TrustedCallerAddress::STATED_ADDRESS_HEADER => '203.0.113.41'];
    }

    /**
     * The actor of a person's call through a frontend, whose key vouched for the caller's address.
     *
     * @param  MarkedFrontend  $frontend  The frontend.
     */
    private static function callThrough(MarkedFrontend $frontend): Actor
    {
        return new Actor(
            origin: ActorOrigin::Request,
            type: ActorType::Person,
            credentialType: CredentialType::Token,
            requestId: 'R3questId0000000000002',
            personId: 'P3rsonActing000000000a',
            statedAddress: '203.0.113.7',
            connectionAddress: '192.0.2.1',
            addressVouchedBy: AddressVoucher::FrontendKey,
            vouchingIntegrationKeyId: $frontend->key->public_id,
            frontendKeyId: $frontend->key->public_id,
        );
    }

    /**
     * Do something among the frontends a test registers, and none other.
     *
     * @template T
     *
     * @param  \Closure(): void  $frontends  Registers them.
     * @param  \Closure(): T  $then  What is done.
     * @return T
     */
    private function among(\Closure $frontends, \Closure $then): mixed
    {
        return $this->app->make(OnlyFrontends::class)->among($frontends, $then);
    }

    /**
     * A first-party frontend registered now.
     *
     * @param  int  $origins  How many return addresses its client registers, each on an origin of its own.
     */
    private function frontend(int $origins = 1): MarkedFrontend
    {
        return $this->app->make(MarkedFrontends::class)->make($origins);
    }

    /**
     * Work the test's hook queue until no job on it is due, as a worker does.
     */
    private function workHooks(): void
    {
        $taken = 0;
        while (DB::table('jobs')->where('queue', $this->hookQueue)->where('available_at', '<=', now()->getTimestamp())->exists()) {
            [$exitCode, $output] = $this->runCommand('queue:work', ['--queue' => $this->hookQueue, '--once' => true, '--sleep' => 0, '--tries' => 1]);
            $this->assertSame(0, $exitCode, $output);
            $taken++;
            $this->assertLessThan(50, $taken, 'The job queue drains.');
        }
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());
    }
}
