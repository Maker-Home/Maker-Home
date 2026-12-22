<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\ApiClient\ApiTransport;
use App\Http\Controllers\Portal\SecondFactors\FinishSecondFactors;
use App\Http\Controllers\Portal\SignInSecurity\ShowSignInSecurity;
use App\Http\Controllers\SignIn\SignOut;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\BrowserHandle;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The portal's one page of how a person signs in (App\Http\Controllers\Portal\SignInSecurity\ShowSignInSecurity;
 * docs/design.md POR-16, SEC-2, D199): the address and whether they have a password, as the server answers
 * them, with the ways to the pages that change each; every second factor in one list, apps first, each
 * with Remove, and the buttons that add each type; the recovery codes left; the warning that a set-up is
 * due; Continue while a sign-in waits; and a refusal of an add or a remove drawn in the card of second
 * factors. The two pages that held the second factors and the passkeys are gone.
 */
final class SignInSecurityTest extends SignInSecurityTestCase
{
    public function test_the_page_says_how_the_person_signs_in_and_leads_to_each_change(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();

        $page = $this->get('/portal/security/sign-in');

        self::assertPortalPage($page);
        $page->assertSee('data-testid="signInSecurity"', false)->assertSee('member@example.org')->assertSee('You have a password.');
        $page->assertSee('href="http://localhost/portal/security/password"', false)->assertSee('Edit password');
        $page->assertSee('href="http://localhost/portal/security/sign-in-address"', false)->assertSee('>Edit email</a>', false);
        $page->assertSee('<div class="fw-bold">Email</div>', false)->assertDontSee('Sign-in email')->assertDontSee('Your second factors');
        $page->assertSeeInOrder(['data-testid="signInSecurity"', 'data-testid="secondFactors"', '>Add an authenticator app</button>', '>Add a passkey or security key</button>', 'You have no second factor.', 'data-testid="recoveryCodeCount"'], false);
        $page->assertSee('<form method="post" action="http://localhost/portal/security/passkey-set-ups" data-mh-page data-testid="addPasskeyForm">', false);
        $page->assertSee('<form method="post" action="'.route('portal.secondFactors.begin').'" data-mh-shown-once>', false);
        $this->assertDoesNotMatchRegularExpression('#data-testid="addPasskeyForm">\s*<input type="hidden" name="_token"[^>]*>\s*<input#', (string) $page->getContent(), 'The button that adds a passkey sends no field.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/frontendReauthentications'), 'Reading asks no reauthentication.');
    }

    public function test_the_page_reads_with_the_persons_token_and_never_with_the_key_alone(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();

        $this->get('/portal/security/sign-in')->assertOk();

        $calls = $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/signInSecurity');
        $this->assertCount(1, $calls);
        $this->assertArrayHasKey(ApiTransport::FIRST_PARTY, $calls[0]['headers']);
        $this->assertArrayNotHasKey(ApiTransport::KEY_ONLY, $calls[0]['headers'], 'A read of the person\'s own record goes with their token, which the server asks.');
    }

    public function test_a_person_whose_password_signs_nobody_in_is_offered_to_set_one(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity(['hasPassword' => false, 'signInAddress' => null]);

        $page = $this->get('/portal/security/sign-in');

        $page->assertSee('You have no password. You can set one.')->assertSee('Set a password')->assertSee('None');
    }

    public function test_a_read_the_server_refuses_is_the_refusal_page_in_its_words(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/signInSecurity', 404, A::refusal('notFound', 'There is no such person.'));

        self::assertPortalPage($this->get('/portal/security/sign-in')->assertSee('There is no such person.'), 404);
    }

    public function test_a_page_read_by_a_browser_the_server_no_longer_knows_offers_to_sign_in_again_and_comes_back_to_it(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/signInSecurity', 401, A::refusal('signInNeeded', 'Please sign in again.'));
        $this->api->respond('POST', '/api/v1/frontendSignIns/signOuts', 204);
        $this->api->respond('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions/'.$this->signInSessionId, 204);

        $page = $this->get('/portal/security/sign-in');

        $page->assertSee('Please sign in again.')->assertSee('data-testid="signInAgainWay"', false)->assertSee('>Sign in again</button>', false);
        $page->assertSee('<form id="'.SignOut::FORM_ID.'" method="post" action="/sign-out" data-mh-sign-out hidden>', false)->assertSee('name="returnTo" value="/portal/security/sign-in" form="'.SignOut::FORM_ID.'"', false);

        $this->post('/sign-out', ['returnTo' => '/portal/security/sign-in'])->assertRedirect('/sign-in?returnTo=%2Fportal%2Fsecurity%2Fsign-in');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/frontendSignIns/signOuts'), 'The frontend\'s sign-in is ended at the server.');
        $this->api->respond('POST', '/api/v1/frontendSignIns/passkeyChallenges', 200, A::passkeySignInChallenge());
        $this->get('/sign-in')->assertOk();
    }

    public function test_signing_out_to_sign_in_again_never_goes_off_the_frontend(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/frontendSignIns/signOuts', 204);
        $this->api->respond('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions/'.$this->signInSessionId, 204);

        $this->post('/sign-out', ['returnTo' => '//elsewhere.example.org/'])->assertRedirect(route('public.home'));
    }

    public function test_the_page_lists_every_second_factor_apps_first_each_with_its_type_and_remove(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptFactors(self::factors([self::app('phoneApp', 'Phone app'), self::app('tabletApp', 'Tablet app', A::MOMENT)], [self::passkey('laptopKey', 'Laptop', true, A::MOMENT), self::passkey('fobKey', 'Fob', true)], 7));

        $page = $this->get('/portal/security/sign-in');

        self::assertPortalPage($page);
        $page->assertSeeInOrder(['<th scope="col">Name</th>', '<th scope="col">Type</th>', '<th scope="col">Added</th>', '<th scope="col">Last used</th>'], false);
        $page->assertSeeInOrder(['Phone app', 'Authenticator app', 'Tablet app', 'Authenticator app', 'Laptop', 'Passkey or security key', 'Fob', 'Passkey or security key'], false);
        $page->assertSee('action="'.route('portal.secondFactors.remove', ['authenticatorId' => A::id('phoneApp')]).'"', false);
        $page->assertSee('action="http://localhost/portal/security/passkeys/'.A::id('laptopKey').'"', false)->assertSee('action="http://localhost/portal/security/passkeys/'.A::id('fobKey').'"', false);
        $page->assertSee('Remove<span class="visually-hidden"> Fob</span>', false);
        $html = (string) $page->getContent();
        $this->assertSame(2, substr_count($html, '<td data-label="Last used">Never</td>'), 'The app and the passkey never used say Never under Last used.');
        $this->assertSame(2, substr_count($html, '<td data-label="Last used">'.$this->app->make(OrganizationTime::class)->show(new \DateTimeImmutable(A::MOMENT)).'</td>'), 'The app and the passkey used show when.');
        $page->assertSee('You have 7 recovery codes left.')->assertSee('Generate new recovery codes')->assertSee('You may be asked to confirm it is you.');
        $page->assertDontSee('You have no second factor.')->assertDontSee('data-testid="codesNeedAFactor"', false)->assertDontSee('data-testid="noRecoveryCodes"', false);
        $page->assertDontSee('data-testid="setUpDue"', false)->assertDontSee('data-testid="secondFactorsDone"', false)->assertDontSee('data-testid="passkeysNotHere"', false);
    }

    public function test_a_passkey_of_another_address_is_said_to_work_only_there(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptFactors(self::factors([], [self::passkey('phonePasskey', 'Phone', true), self::passkey('serverPasskey', 'Old laptop', false)], 10));

        $page = $this->withCookie(BrowserHandle::COOKIE, 'aBrowserHandleOfFortyLettersAndDigits123')->get('/portal/security/sign-in');

        $call = $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/secondFactors')[0];
        $this->assertArrayHasKey(ApiTransport::FIRST_PARTY, $call['headers']);
        $this->assertSame('aBrowserHandleOfFortyLettersAndDigits123', $call['headers']['MH-Browser-Session'] ?? null, 'The call states the browser the cookie names.');
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="passkeysNotHere"'), 'Only the passkey of another address is said not to work here.');
        $page->assertSeeInOrder(['Old laptop', 'This one only works at https://server.mh.test, where you created it. It does not work on this site.'], false);
        $page->assertSee('action="http://localhost/portal/security/passkeys/'.A::id('serverPasskey').'"', false);
    }

    public function test_a_passkey_that_is_a_second_factor_alone_says_so_and_that_a_new_one_signs_in_by_itself(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptFactors(self::factors([], [self::passkey('newPasskey', 'Phone', true), self::passkey('oldPasskey', 'Old key', true, null, false)], 10));

        $page = $this->get('/portal/security/sign-in');

        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="passkeySecondFactorOnly"'), 'Only the passkey that is a second factor alone says so.');
        $page->assertSeeInOrder(['Old key', 'This one works as a second factor only. A passkey you add now signs you in by itself.'], false);
    }

    public function test_a_person_with_no_second_factor_who_teaches_is_told_a_set_up_is_due(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptFactors(self::factors([], [], 0, true));

        $page = $this->get('/portal/security/sign-in');

        self::assertPortalPage($page);
        $page->assertSeeInOrder(['data-testid="setUpDue"', 'data-testid="signInSecurity"'], false);
        $page->assertSee('You teach a class. You need a second factor to take its attendance: add an authenticator app or a passkey or security key below.')->assertDontSee('admin role');
        $page->assertSee('You have no second factor.')->assertSee('data-testid="codesNeedAFactor"', false)->assertDontSee('Generate new recovery codes');
        $page->assertDontSee('recovery codes left')->assertDontSee('data-testid="noRecoveryCodes"', false);
    }

    public function test_a_set_up_due_for_a_role_holder_names_their_admin_role(): void
    {
        $this->signInAsMember(permissions: ['system.role.view']);
        $this->scriptSecurity();
        $this->scriptFactors(self::factors([], [], 0, true));

        $page = $this->get('/portal/security/sign-in');

        $page->assertSee('data-testid="setUpDue"', false)->assertSee('You have an admin role. Your admin access starts once you set up a second factor: add an authenticator app or a passkey or security key below.')->assertDontSee('attendance');
    }

    public function test_no_recovery_codes_left_is_said(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptFactors(self::factors([self::app('phoneApp', 'Phone app')], [], 0));

        $page = $this->get('/portal/security/sign-in');

        $page->assertSee('data-testid="noRecoveryCodes"', false)->assertSee('You have no recovery codes left.')->assertSee('Generate new recovery codes');
        $page->assertDontSee('You have 0 recovery codes left.')->assertDontSee('data-testid="codesNeedAFactor"', false)->assertDontSee('data-testid="setUpDue"', false);
    }

    public function test_one_recovery_code_left_is_said_as_one(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptFactors(self::factors([], [self::passkey('fobKey', 'Fob', true)], 1));

        $this->get('/portal/security/sign-in')->assertSee('You have one recovery code left.');
    }

    public function test_continue_is_offered_only_while_a_sign_in_waits_for_the_set_up(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->withSession([FinishSecondFactors::AFTER_SET_UP => '/admin']);

        $page = $this->get('/portal/security/sign-in');

        self::assertPortalPage($page);
        $page->assertSee('<a class="btn btn-primary" href="'.route('portal.secondFactors.done').'" data-testid="secondFactorsDone">Continue</a>', false);
    }

    public function test_at_a_number_address_the_page_says_beside_the_passkey_button_that_a_browser_refuses_passkeys_there(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();

        $page = $this->get('http://127.0.0.1/portal/security/sign-in')->assertOk();

        $page->assertSeeInOrder(['>Add a passkey or security key</button>', 'data-testid="passkeysNumberAddress"', 'You have no second factor.'], false);
    }

    public function test_at_a_name_the_page_says_nothing_of_number_addresses(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();

        $this->get('/portal/security/sign-in')->assertDontSee('data-testid="passkeysNumberAddress"', false);
    }

    public function test_a_read_of_the_second_factors_the_server_refuses_is_the_refusal_page_in_its_words(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/secondFactors', 429, A::refusal('overLimit', 'Too many requests just now.'));

        self::assertPortalPage($this->get('/portal/security/sign-in')->assertSee('Too many requests. Wait 60 seconds and reload.'), 429);
    }

    public function test_a_refused_add_is_drawn_at_the_top_of_the_card_of_second_factors(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptFactors(self::factors([self::app('phoneApp', 'Phone app')], [], 10));
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/passkeySetUps', 429, A::refusal('overLimit', 'Too many requests just now.'));

        $this->from('/portal/security/sign-in')->post('/portal/security/passkey-set-ups')->assertRedirect('http://localhost/portal/security/sign-in');

        $this->assertMatchesRegularExpression('#data-testid="secondFactors".*data-testid="refusal".*Too many requests just now\..*Phone app.*data-testid="recoveryCodeCount"#s', (string) $this->get('/portal/security/sign-in')->getContent());
    }

    public function test_the_pages_own_tab_redraws_every_part_it_draws(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptFactors(self::factors([], [], 0, true));

        $html = (string) $this->get('/portal/security/sign-in')->getContent();

        $this->assertMatchesRegularExpression('#data-mh-target="tabHead tabStrip tabPanel" data-mh-tab\s+id="tab-portal-security-signIn"\s*aria-current="page"\s*>How you sign in</a>#', $html);
        $panel = InPlace::part($html, 'tabPanel');
        foreach ([ShowSignInSecurity::SET_UP_DUE, ShowSignInSecurity::SIGN_IN, ShowSignInSecurity::SECOND_FACTORS, ShowSignInSecurity::RECOVERY_CODES] as $part) {
            $this->assertMatchesRegularExpression('#id="'.$part.'" data-mh-part#', $panel, 'The tab draws '.$part.' again.');
        }
        preg_match_all('#<section [^>]*class="card#', $html, $cards);
        preg_match_all('#<section id="[^"]+" data-mh-part class="card#', $html, $partCards);
        $this->assertSame(count($cards[0]), count($partCards[0]), 'Every card the page draws is a part.');
    }

    public function test_the_pages_that_held_the_second_factors_and_the_passkeys_are_gone(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();

        $this->get('/portal/security/second-factors')->assertNotFound();
        $this->get('/portal/security/passkeys')->assertNotFound();
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/secondFactors'));
    }

    /**
     * Script the person's second factors for the next read of them.
     *
     * @param  array<string, mixed>  $factors  The answer, as {@see SignInSecurityTestCase::factors()} gives it.
     */
    private function scriptFactors(array $factors): void
    {
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/secondFactors', 200, $factors);
    }

    /**
     * An authenticator app as the API answers it.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $name  What the person calls it.
     * @param  ?string  $lastUsedAt  When a code of it was last accepted; null when none was.
     * @return array<string, mixed>
     */
    private static function app(string $word, string $name, ?string $lastUsedAt = null): array
    {
        return ['id' => A::id($word), 'etag' => '"rd49194037ebb09e029fe817b17449d7f"', 'name' => $name, 'createdAt' => A::MOMENT, 'lastUsedAt' => $lastUsedAt];
    }

    /**
     * A passkey as the API lists it.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $name  What the person calls it.
     * @param  bool  $worksHere  Whether it belongs to the frontend's address, or to the server's.
     * @param  ?string  $lastUsedAt  When it was last used; null when it never was.
     * @param  bool  $signsIn  Whether it signs the person in by itself; false for one that is a second factor alone.
     * @return array<string, mixed>
     */
    private static function passkey(string $word, string $name, bool $worksHere, ?string $lastUsedAt = null, bool $signsIn = true): array
    {
        return ['id' => A::id($word), 'etag' => '"r985048d42afe19020b15682a3f8448e6"', 'name' => $name, 'origin' => $worksHere ? 'http://localhost' : 'https://server.mh.test', 'worksHere' => $worksHere, 'signsIn' => $signsIn, 'createdAt' => A::MOMENT, 'lastUsedAt' => $lastUsedAt];
    }
}
