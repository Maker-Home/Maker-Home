<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\HookName;
use App\Enums\SignIn\SignInSessionEnd;
use App\Enums\SignInPages\LinkType;
use App\Models\People\Person;
use App\Models\SignInPages\Password;
use App\Models\SignInPages\SignInLink;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInFlows;
use App\Services\SignInPages\SignInLinks;
use App\Support\SignInPages\SignInPagesSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Feature\FrontendSignIn\FrontendSignInTestCase;
use Tests\Feature\Notifications\TemporaryPasswordNoticesTest;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\Roles\GivesPermissions;

/**
 * A temporary password an admin sets (docs/design.md SEC-69, SEC-20, SEC-21, PRM-14, AUD-9): the act, its
 * permission and what it refuses; the password answered once and kept as a hash; the person's sessions and
 * unused links ended; signing in with it, on the server's pages and through a first-party frontend, leading
 * straight to a new password, after the second factor where the person has one, which ends it; and an ended
 * one refused as a wrong password. What the hook tells is {@see TemporaryPasswordNoticesTest}'s.
 */
final class TemporaryPasswordTest extends FrontendSignInTestCase
{
    use GivesPermissions;

    private ScriptedReauthentications $reauthentications;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->reauthentications = new ScriptedReauthentications;
        $this->reauthentications->given = true;
        $this->app->instance(ReauthenticationVerifier::class, $this->reauthentications);
    }

    public function test_it_is_answered_once_kept_as_a_hash_ends_the_sessions_and_links_and_is_recorded_without_its_value(): void
    {
        $admin = $this->systemAdmin();
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $theirs = $this->callers->signedIn($person, secondFactor: false);
        $link = $this->app->make(SignInLinks::class)->issue($person, LinkType::SignIn)->link;

        $response = $this->callOperation('POST', $this->path($person), headers: $admin['headers']);

        $response->assertStatus(200);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $password = (string) $response->json('password');
        $this->assertMatchesRegularExpression('/^[a-hjkmnp-z2-9]{16}$/', $password);
        $this->assertEqualsWithDelta(CarbonImmutable::now()->addDays(7)->getTimestamp(), CarbonImmutable::parse((string) $response->json('expiresAt'))->getTimestamp(), 5);
        $stored = (new Password)->newQuery()->where('person_id', $person->id)->firstOrFail();
        $this->assertNotSame($password, $stored->hash);
        $this->assertTrue($this->app->make(Hasher::class)->check($password, $stored->hash));
        $this->assertNotNull($stored->temporary_until);
        $passwords = $this->app->make(Passwords::class);
        $this->assertFalse($passwords->matches($person, self::PASSWORD), 'It replaces the password they had.');
        $this->assertFalse($passwords->matches($person, $password), 'It proves nothing but a sign-in.');
        $this->assertSame(SignInSessionEnd::PasswordChanged, $this->stored($theirs['session'])->end_reason);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $theirs['headers'])->assertStatus(401);
        $this->assertNotNull((new SignInLink)->newQuery()->whereKey($link->id)->firstOrFail()->used_at, 'Their unused links are used up.');
        $this->assertSame([['personId' => $person->public_id]], $this->announced(HookName::TemporaryPasswordSet));
        $this->assertSame(1, $this->entries('password', $stored->public_id, 'updated'), 'The trail records the change.');
        $this->assertSame($admin['person']->public_id, DB::table('audit_entries')->where('record_public_id', $stored->public_id)->where('action', 'updated')->value('actor_person_id'), 'It names who set it.');
        $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $admin['headers']);
        $this->assertNowhere([$password], [(string) $read->getContent()]);
    }

    public function test_signing_in_with_it_on_the_pages_leads_to_a_new_password_which_ends_it(): void
    {
        [$person, $password] = $this->withTemporaryPassword();
        $address = $this->addressOf($person);

        $signedIn = $this->signInWithPassword($address, $password);

        $this->assertSame('/signIn/newPassword', $this->pathOf($signedIn));
        $this->assertSame([], $this->openSessionsOf($person), 'Nothing is signed in before the new password.');
        $this->follow($signedIn)->assertStatus(200)->assertSee('Choose a new password');
        $set = $this->browse('POST', '/signIn/newPassword', ['password' => 'the password they chose', 'passwordAgain' => 'the password they chose']);
        $this->assertSame('/signIn/security', $this->pathOf($set));
        $open = $this->openSessionsOf($person);
        $this->assertCount(1, $open);
        $this->assertNotNull($open[0]->password_proven_at, 'It is recorded as a sign-in by password.');
        $this->assertNull($open[0]->emailed_link_proven_at);
        $this->assertNull((new Password)->newQuery()->where('person_id', $person->id)->firstOrFail()->temporary_until);
        $this->assertNull((new SignInLink)->newQuery()->where('person_id', $person->id)->where('type', LinkType::TemporaryPassword->value)->whereNull('used_at')->first());

        $this->cookie = null;
        $again = $this->signInWithPassword($address, $password);
        $this->assertSame('/signIn', $this->pathOf($again), 'It has ended.');
        $this->follow($again)->assertSee(SignInFlows::WRONG);
        $this->cookie = null;
        $this->assertSame('/signIn/security', $this->pathOf($this->signInWithPassword($address, 'the password they chose')));
    }

    public function test_the_temporary_password_is_refused_as_the_new_one_and_nothing_signs_in(): void
    {
        [$person, $password] = $this->withTemporaryPassword();
        $this->signInWithPassword($this->addressOf($person), $password);

        $refused = $this->browse('POST', '/signIn/newPassword', ['password' => $password, 'passwordAgain' => $password]);

        $this->assertSame('/signIn/newPassword', $this->pathOf($refused));
        $this->follow($refused)->assertSee('Choose a password of your own.');
        $this->assertSame([], $this->openSessionsOf($person));
        $this->assertNotNull((new Password)->newQuery()->where('person_id', $person->id)->firstOrFail()->temporary_until, 'It stands still.');
        $answered = $this->signIn($this->addressOf($person), $password);
        $this->callOperation('POST', '/api/v1/frontendSignIns/newPasswords', ['password' => $password, 'openingId' => (string) $answered->json('link.openingId')], $this->through($this->handleOf($answered)))
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed');
    }

    public function test_through_a_frontend_it_answers_the_link_it_opened_and_the_new_password_signs_in(): void
    {
        [$person, $password] = $this->withTemporaryPassword();

        $answered = $this->signIn($this->addressOf($person), $password);

        $answered->assertStatus(200)->assertJsonPath('state', 'newPasswordNeeded')->assertJsonPath('link.type', 'passwordReset')
            ->assertJsonPath('link.secondFactorFirst', false)->assertJsonPath('link.minPasswordLength', 8);
        $handle = $this->handleOf($answered);
        $set = $this->callOperation('POST', '/api/v1/frontendSignIns/newPasswords', ['password' => 'the password they chose', 'openingId' => (string) $answered->json('link.openingId')], $this->through($handle));
        $set->assertStatus(200);
        $this->assertSame(['state' => 'signedIn'], ApiTestCase::withoutTags($set->json()));
        $this->assertCount(1, $this->openSessionsOf($person));
        $this->assertTrue($this->app->make(Passwords::class)->matches($person, 'the password they chose'));
        $this->signIn($this->addressOf($person), $password)->assertStatus(422)->assertJsonPath('error.code', 'signInRefused');
    }

    public function test_once_it_has_ended_it_is_refused_as_a_wrong_password(): void
    {
        $this->settings->set(SignInPagesSettings::TEMPORARY_PASSWORD_DAYS, 2);
        [$person, $password] = $this->withTemporaryPassword();
        $this->travel(2)->days();
        $this->travel(1)->seconds();

        $refused = $this->signIn($this->addressOf($person), $password);

        $refused->assertStatus(422)->assertJsonPath('error.code', 'signInRefused')->assertJsonPath('error.message', SignInFlows::WRONG);
        $this->assertSame([], $this->openSessionsOf($person));
        $this->assertSame('/signIn', $this->pathOf($this->signInWithPassword($this->addressOf($person), $password)));
    }

    public function test_a_second_factor_the_person_has_is_still_asked_before_the_new_password(): void
    {
        $made = $this->withAuthenticator();
        [, $password] = $this->withTemporaryPassword($made['person']);
        $this->signIn($this->addressOf($made['person']), $password)->assertStatus(200)->assertJsonPath('link.secondFactorFirst', true);

        $signedIn = $this->signInWithPassword($this->addressOf($made['person']), $password);

        $this->assertSame('/signIn/newPassword', $this->pathOf($signedIn));
        $this->assertSame('/signIn/secondFactor/link', $this->pathOf($this->browse('GET', '/signIn/newPassword')));
        $early = $this->browse('POST', '/signIn/newPassword', ['password' => 'a password chosen too early', 'passwordAgain' => 'a password chosen too early']);
        $this->assertSame('/signIn/secondFactor/link', $this->pathOf($early));
        $this->assertSame([], $this->openSessionsOf($made['person']));
        $this->assertSame('/signIn/newPassword', $this->pathOf($this->browse('POST', '/signIn/secondFactor/link/code', ['code' => $this->nextCode($made['secret'])])));
        $this->browse('POST', '/signIn/newPassword', ['password' => 'the password they chose', 'passwordAgain' => 'the password they chose']);
        $open = $this->openSessionsOf($made['person']);
        $this->assertCount(1, $open);
        $this->assertNotNull($open[0]->authenticator_code_proven_at, 'Signed in with both factors.');
    }

    public function test_it_is_refused_for_ones_own_record_a_system_admin_a_person_with_no_sign_in_address_and_a_role_holder_unless_by_a_system_admin(): void
    {
        $admin = $this->systemAdmin();
        $membership = $this->people->withSignIn();
        $this->grantStartingRole($membership, 'membership');
        $byMembership = $this->callers->admin($membership);
        $otherAdmin = $this->systemAdmin()['person'];
        $roleHolder = $this->people->withSignIn();
        $this->grantStartingRole($roleHolder, 'events');
        $noAddress = $this->people->person();

        $this->callOperation('POST', $this->path($membership), headers: $byMembership['headers'])->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->callOperation('POST', $this->path($otherAdmin), headers: $admin['headers'])->assertStatus(403)->assertJsonPath('error.code', 'systemAdminRecord');
        $this->callOperation('POST', $this->path($noAddress), headers: $admin['headers'])->assertStatus(422)->assertJsonPath('error.code', 'noSignInAddress');
        $this->callOperation('POST', $this->path($roleHolder), headers: $byMembership['headers'])->assertStatus(403)->assertJsonPath('error.code', 'roleHolder');
        $this->assertSame([], $this->announced(HookName::TemporaryPasswordSet));
        $this->assertSame(0, (new Password)->newQuery()->whereIn('person_id', [$membership->id, $otherAdmin->id, $noAddress->id, $roleHolder->id])->whereNotNull('temporary_until')->count());

        $this->callOperation('POST', $this->path($roleHolder), headers: $admin['headers'])->assertStatus(200);
        $this->callOperation('POST', $this->path($this->people->withSignIn()), headers: $byMembership['headers'])->assertStatus(200);
    }

    public function test_it_needs_the_permission_a_reauthentication_and_a_signed_in_browser_and_a_second_one_ends_the_first(): void
    {
        $admin = $this->systemAdmin();
        $person = $this->people->withSignIn();
        $member = $this->callers->signedIn();

        $this->callOperation('POST', $this->path($person), headers: $member['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', $this->path($person), headers: $this->callers->withPersonalToken($admin['person'])['headers'])->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('POST', $this->path($person))->assertStatus(401);
        $this->reauthentications->given = false;
        $this->callOperation('POST', $this->path($person), headers: $admin['headers'])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertFalse($this->app->make(Passwords::class)->has($person));
        $this->reauthentications->given = true;

        $first = (string) $this->callOperation('POST', $this->path($person), headers: $admin['headers'])->json('password');
        $second = (string) $this->callOperation('POST', $this->path($person), headers: $admin['headers'])->json('password');

        $this->assertNotSame($first, $second);
        $this->assertSame('/signIn', $this->pathOf($this->signInWithPassword($this->addressOf($person), $first)), 'The earlier one has ended.');
        $this->assertSame('/signIn/newPassword', $this->pathOf($this->signInWithPassword($this->addressOf($person), $second)));
    }

    /**
     * A person with a password, given a temporary password by a system admin through the operation.
     *
     * @param  ?Person  $person  The person; a new one with a sign-in and a password when null.
     * @return array{0: Person, 1: string} The person and the temporary password.
     */
    private function withTemporaryPassword(?Person $person = null): array
    {
        if ($person === null) {
            $person = $this->people->withSignIn();
            $this->givePassword($person);
        }
        $response = $this->callOperation('POST', $this->path($person), headers: $this->systemAdmin()['headers']);
        $response->assertStatus(200);

        return [$person, (string) $response->json('password')];
    }

    /**
     * The operation's path for a person.
     *
     * @param  Person  $person  The person.
     */
    private function path(Person $person): string
    {
        return '/api/v1/people/'.$person->public_id.'/setTemporaryPassword';
    }
}
