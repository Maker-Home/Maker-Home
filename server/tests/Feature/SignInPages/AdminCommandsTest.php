<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\IntegrationKeyVerifier;
use App\Contracts\OperatorDetails;
use App\Contracts\Permissions\SystemAdmins;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignIn\SignInSessionEnd;
use App\Enums\SignInPages\LinkType;
use App\Models\Badges\BadgeEnrollment;
use App\Models\SignIn\SignInSession;
use App\Models\SignInPages\SignInLink;
use App\Services\Badges\BadgeEnrollments;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\RoleGrantReader;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SignInPages\SignInAccounts;
use App\Services\SignInPages\SystemAdminsOnFile;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\SecondFactorPagesFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Badges\PhoneKey;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\FirstParty\OnlyFrontends;
use Tests\Support\FixedOperatorDetails;

/**
 * The two commands of `mh admin` (docs/design.md OPS-31, D144, SEC-29, SEC-61, D160, D177): adding a
 * system admin makes the person or names one on file, gives the global admin permission through the
 * permissions part, prints a one-time set-up link that opens the page to choose a password, on the
 * frontend on file or, on a fresh install, on the server's own page, and writes
 * for the person `--for` names, or, for the first admin only, for that admin; signing everyone out ends
 * every sign-in session and personal token, revokes every phone of a badge, and leaves every integration
 * key working.
 */
final class AdminCommandsTest extends SignInPagesTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The command line's actor names the host and the account, which a run in the server's container
        // is told only by mh: the test states them, so it passes wherever it runs.
        $this->swap(OperatorDetails::class, new FixedOperatorDetails('server-host', 'operator'));
    }

    public function test_the_first_admin_is_made_with_a_set_up_link_and_written_for_themselves(): void
    {
        $this->swap(SystemAdminsOnFile::class, new readonly class($this->app->make(RoleGrantReader::class)) extends SystemAdminsOnFile
        {
            /**
             * Nobody is a system admin yet.
             */
            #[\Override]
            public function anyExists(): bool
            {
                return false;
            }
        });
        $address = 'first-admin-'.Str::lower(Str::random(10)).'@example.org';

        [$exitCode, $output] = $this->runCommand('mh:admin:add', ['address' => $address, '--name' => 'Sample First Admin']);

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame(1, preg_match('#https://\S+/signIn/links?\?secret=([A-Za-z0-9_-]{43})#', $output, $printed), $output);
        $person = $this->app->make(SignInAccounts::class)->byAddress($address);
        $this->assertNotNull($person);
        $this->assertStringContainsString($person->public_id, $output);
        $this->assertTrue($this->holdsGlobalAdmin($person->id));
        $link = (new SignInLink)->newQuery()->where('person_id', $person->id)->firstOrFail();
        $this->assertSame(LinkType::SetUp, $link->type);
        $this->assertSame(hash('sha256', $printed[1] ?? ''), $link->fingerprint);
        $entries = DB::table('audit_entries')->where('record_type', 'person')->where('record_public_id', $person->public_id)->get();
        $this->assertNotEmpty($entries);
        foreach ($entries as $entry) {
            $this->assertSame('commandLine', $entry->actor_type);
            $this->assertSame($person->public_id, $entry->for_person_id, 'The first admin\'s writes are made for that admin.');
        }

        $this->cookie = null;
        $opened = $this->browse('GET', '/signIn/links?secret='.($printed[1] ?? ''));
        $this->assertSame('/signIn/newPassword', $this->pathOf($opened));
        $this->follow($opened)->assertStatus(200)->assertSee('Set your password');
    }

    public function test_the_printed_link_lands_on_the_frontend_on_file_and_on_the_servers_page_on_a_fresh_install(): void
    {
        $for = $this->people->person();
        foreach ([true, false] as $registered) {
            $origin = null;

            $printed = $this->app->make(OnlyFrontends::class)->among(function () use ($registered, &$origin): void {
                $origin = $registered ? $this->app->make(MarkedFrontends::class)->make()->origin : null;
            }, function () use ($for): string {
                $address = 'landing-admin-'.Str::lower(Str::random(10)).'@example.org';
                [$exitCode, $output] = $this->runCommand('mh:admin:add', ['address' => $address, '--name' => 'Sample Admin', '--for' => $for->public_id]);
                $this->assertSame(0, $exitCode, $output);
                $this->assertSame(1, preg_match('#(https://\S+\?secret=[A-Za-z0-9_-]{43})#', $output, $printed), $output);

                return $printed[1] ?? '';
            });

            $this->assertLandsOn($origin, $printed);
        }
    }

    public function test_once_there_is_a_system_admin_an_admin_is_added_only_for_a_person_named(): void
    {
        $address = 'admin-'.Str::lower(Str::random(10)).'@example.org';
        $makesFor = $this->people->person();
        $this->runCommand('mh:admin:add', ['address' => $this->addressOf($this->people->withSignIn()), '--for' => $makesFor->public_id]);
        $this->assertTrue($this->app->make(SystemAdminsOnFile::class)->anyExists());

        [$refusedCode, $refused] = $this->runCommand('mh:admin:add', ['address' => $address, '--name' => 'Sample Admin']);
        [$exitCode, $output] = $this->runCommand('mh:admin:add', ['address' => $address, '--name' => 'Sample Admin', '--for' => $makesFor->public_id]);

        $this->assertSame(1, $refusedCode);
        $this->assertStringContainsString('--for', $refused);
        $this->assertSame(0, $exitCode, $output);
        $person = $this->app->make(SignInAccounts::class)->byAddress($address);
        $this->assertNotNull($person);
        $this->assertTrue($this->holdsGlobalAdmin($person->id));
        $entry = DB::table('audit_entries')->where('record_type', 'person')->where('record_public_id', $person->public_id)->first();
        $this->assertNotNull($entry);
        $this->assertSame($makesFor->public_id, $entry->for_person_id);
    }

    public function test_a_person_on_file_is_made_an_admin_by_their_sign_in_address_and_unknown_ids_are_refused(): void
    {
        $person = $this->people->withSignIn();
        $for = $this->people->person();

        [$unknownCode] = $this->runCommand('mh:admin:add', ['address' => $this->addressOf($person), '--for' => 'Nob0dy0nF1le0000000000']);
        [$exitCode, $output] = $this->runCommand('mh:admin:add', ['address' => $this->addressOf($person), '--for' => $for->public_id]);

        $this->assertSame(1, $unknownCode);
        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString($person->public_id, $output);
        $this->assertTrue($this->holdsGlobalAdmin($person->id));
        $this->assertSame(1, (new SignInLink)->newQuery()->where('person_id', $person->id)->where('type', LinkType::SetUp->value)->count());
    }

    public function test_signing_everyone_out_ends_every_session_and_personal_token_and_leaves_keys(): void
    {
        $for = $this->people->person();
        $browser = $this->app->make(SignInSessionRepository::class)->start($this->people->withSignIn(), SignInFactor::Password, CallerFixture::DEVICE, CallerFixture::ADDRESS);
        $signedIn = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken();
        $phones = [];
        foreach ([$signedIn['person'], $personal['person']] as $person) {
            $phone = $this->app->make(BadgeEnrollments::class)->enroll($person, PhoneKey::make()->publicKey(), 'Sample phone');
            $this->assertInstanceOf(BadgeEnrollment::class, $phone);
            $phones[] = $phone;
        }
        $key = $this->app->make(IntegrationKeyService::class)->make('Sample key '.Str::random(6), [Permission::MembersPersonIdentify, Permission::MembersPersonListView], null, null, $for->publicId());
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $personal['headers'])->assertStatus(200);

        [$withoutFor] = $this->runCommand('mh:admin:sign-everyone-out');
        $this->assertSame(1, $withoutFor);
        $this->assertNull((new SignInSession)->newQuery()->whereKey($browser->id)->firstOrFail()->ended_at, 'Nothing ends without --for.');
        $this->assertNull((new BadgeEnrollment)->newQuery()->whereKey($phones[0]->id)->value('revoked_at'), 'No phone is revoked without --for.');
        [$exitCode, $output] = $this->runCommand('mh:admin:sign-everyone-out', ['--for' => $for->public_id]);

        $this->assertSame(0, $exitCode, $output);
        foreach ([$browser, $signedIn['session'], $personal['session']] as $session) {
            $this->assertSame(SignInSessionEnd::EveryoneSignedOut, (new SignInSession)->newQuery()->whereKey($session->id)->firstOrFail()->end_reason);
        }
        $this->assertSame(0, (new SignInSession)->newQuery()->whereNull('ended_at')->count(), 'Every session and personal token ended.');
        $this->assertSame(0, (new BadgeEnrollment)->newQuery()->whereNull('revoked_at')->count(), 'Every phone is revoked (R30).');
        $this->assertStringContainsString('phones\' badges revoked', $output);
        $revoke = DB::table('audit_entries')->where('record_type', 'badgeEnrollment')->where('record_public_id', $phones[0]->public_id)->where('action', 'updated')->sole();
        $this->assertSame(['commandLine', $for->public_id], [$revoke->actor_type, $revoke->for_person_id]);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(401);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $personal['headers'])->assertStatus(401);
        $this->assertNotNull($this->app->make(IntegrationKeyVerifier::class)->verify($key->text->text(), '192.0.2.40', null), 'An integration key still works.');
        $entry = DB::table('audit_entries')->where('record_type', 'signInSession')->where('record_public_id', $browser->public_id)->where('action', 'updated')->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame('commandLine', $entry->actor_type);
        $this->assertSame($for->public_id, $entry->for_person_id);
    }

    public function test_adding_an_admin_who_lost_their_second_factor_resets_it_so_they_sign_in_and_set_up_a_new_one(): void
    {
        $made = $this->app->make(SecondFactorPagesFixture::class)->withAuthenticator(self::PASSWORD);
        $admin = $made['person'];
        $this->app->make(SystemAdmins::class)->grant($admin);
        $for = $this->people->person();

        [$exitCode, $output] = $this->runCommand('mh:admin:add', ['address' => $made['address'], '--person' => $admin->public_id, '--for' => $for->public_id]);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString($admin->display_name.' ('.$admin->public_id.'), who signs in with '.$made['address'], $output, 'The person is named before anything is done.');
        $this->assertStringContainsString('Their second factor will be reset', $output);
        $this->assertFalse($this->app->make(SecondFactorService::class)->isSetUp($admin));
        $this->assertContains([HookName::SecondFactorReset, ['personId' => $admin->public_id], []], $this->hooks->announced);
        $this->assertSame(1, preg_match('#https://\S+/signIn/links?\?secret=([A-Za-z0-9_-]{43})#', $output, $printed), $output);

        $this->cookie = null;
        $this->browse('GET', '/signIn/links?secret='.($printed[1] ?? ''));
        $chosen = 'a password to come back with';
        $setPassword = $this->browse('POST', '/signIn/newPassword', ['password' => $chosen, 'passwordAgain' => $chosen]);
        $this->assertSame(SecondFactorPagesAddresses::FACTORS, $this->pathOf($setPassword), 'With no second factor left, the restored admin is signed in and led to set up a new one.');
        $this->browse('GET', SecondFactorPagesAddresses::FACTORS)->assertStatus(200)->assertSee('Set up an authenticator app');
        $this->assertCount(1, $this->openSessionsOf($admin));
    }

    public function test_a_person_named_with_an_address_that_is_not_their_sign_in_address_is_refused(): void
    {
        $person = $this->people->withSignIn();
        $for = $this->people->person();

        [$exitCode, $output] = $this->runCommand('mh:admin:add', ['address' => 'someone-else@example.org', '--person' => $person->public_id, '--for' => $for->public_id]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('The address is not the sign-in address of the person --person names. Nothing was done.', $output);
        $this->assertFalse($this->holdsGlobalAdmin($person->id));
        $this->assertSame(0, (new SignInLink)->newQuery()->where('person_id', $person->id)->count());
    }

    public function test_a_person_on_file_with_no_second_factor_is_named_and_has_nothing_reset(): void
    {
        $person = $this->people->withSignIn();
        $for = $this->people->person();

        [$exitCode, $output] = $this->runCommand('mh:admin:add', ['address' => $this->addressOf($person), '--for' => $for->public_id]);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString($person->public_id, $output);
        $this->assertStringContainsString('They have no second factor, so none is reset.', $output);
        $this->assertNotContains([HookName::SecondFactorReset, ['personId' => $person->public_id], []], $this->hooks->announced);
    }

    /**
     * Whether a person holds the global admin permission through a holding with no end.
     *
     * @param  int  $personKey  The person's row key.
     */
    private function holdsGlobalAdmin(int $personKey): bool
    {
        return in_array($personKey, $this->app->make(RoleGrantReader::class)->lastingSystemAdmins(), true);
    }
}
