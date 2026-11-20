<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\SecondFactors\FinishSecondFactors;
use App\Services\Admin\Reauthentications;
use Illuminate\Session\EncryptedStore;
use Psr\Log\LoggerInterface;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\MemoryLogger;

/**
 * A person's own authenticator apps and recovery codes on the frontend's pages
 * (App\Http\Controllers\Portal\SecondFactors, docs/design.md SEC-2, D199): the page that lists them, an
 * app set up through a reauthentication and confirmed with its first code, a refused code, an app removed, new
 * codes made, and Done. A new app's secret and its QR code are on the page that answers the press that
 * begins the set-up and nowhere else; recovery codes on the page that answers the press that makes them;
 * a typed code is never flashed, kept with a form or logged.
 */
final class SecondFactorsTest extends PortalTestCase
{
    /** A new app's secret, as beginAuthenticatorSetUp answers it. */
    private const string SECRET = 'JBSW Y3DP EHPK 3PXP JBSW Y3DP';

    /** A set-up's id. */
    private const string SET_UP_ID = '9f2c4e7a1b3d5f60718293a4b5c6d7e8';

    /** A code typed from the app. */
    private const string CODE = '493817';

    /** A recovery code, as the API answers it. */
    private const string RECOVERY_CODE = 'k7Qp-2mXw-9fRt';

    /** The QR code, as the server draws it. */
    private const string QR = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 2 2" role="img" aria-label="QR code"><path fill="black" d="M0 0h1v1H0z"/></svg>';

    public function test_the_page_lists_the_apps_the_passkeys_and_the_codes_left(): void
    {
        $this->signInAsMember();
        $this->scriptFactors([self::app('phoneApp', 'Phone')], [self::passkey('laptopKey', 'Laptop'), self::passkey('fobKey', 'Fob')], 7);

        $page = $this->get('/portal/security/secondFactors');

        self::assertPortalPage($page);
        $page->assertSee('data-testid="secondFactors"', false)->assertSee('Phone')->assertSee('You have 7 recovery codes left.');
        $page->assertSeeInOrder(['data-testid="passkeysCount"', 'Laptop', 'Fob', 'Manage passkeys and security keys'], false);
        $page->assertSee('action="'.route('portal.secondFactors.remove', ['authenticatorId' => A::id('phoneApp')]).'"', false);
        $page->assertSee('href="http://localhost/portal/security/passkeys"', false)->assertSee('Add a passkey or security key');
        $page->assertSeeInOrder(['<h1 class="page-title">Second factors</h1>', '>Add an authenticator app</button>', 'data-testid="secondFactors"'], false)->assertSee('Generate new recovery codes');
        $page->assertDontSee('href="'.route('portal.secondFactors.done').'"', false)->assertDontSee('data-testid="codesNeedAFactor"', false);
        $page->assertDontSee('data-testid="setUpDue"', false)->assertDontSee('data-testid="noRecoveryCodes"', false);
    }

    public function test_a_set_up_due_and_no_codes_left_are_said(): void
    {
        $this->signInAsMember();
        $this->scriptFactors([], [], 0, true);
        $this->scriptFactors([self::app('phoneApp', 'Phone')], [], 0);

        $page = $this->get('/portal/security/secondFactors');

        self::assertPortalPage($page);
        $page->assertSee('data-testid="setUpDue"', false)->assertSee('You have no authenticator app set up.')->assertSee('You have no passkey or security key.');
        $page->assertSee('You teach a class. You need a second factor to take its attendance')->assertDontSee('admin role');
        $page->assertSee('data-testid="codesNeedAFactor"', false)->assertSee('Recovery codes come with a second factor. Set one up first.')->assertDontSee('Generate new recovery codes');
        $page->assertDontSee('data-testid="noRecoveryCodes"', false)->assertDontSee('recovery codes left')->assertDontSee('You have 0 recovery codes left.');

        $this->get('/portal/security/secondFactors')->assertSee('data-testid="noRecoveryCodes"', false)->assertSee('You have no recovery codes left.')
            ->assertDontSee('You have 0 recovery codes left.')->assertDontSee('data-testid="codesNeedAFactor"', false)->assertDontSee('data-testid="setUpDue"', false);
    }

    public function test_a_set_up_due_for_a_role_holder_names_their_admin_role(): void
    {
        $this->signInAsMember(permissions: ['system.role.view']);
        $this->scriptFactors([], [], 0, true);

        $page = $this->get('/portal/security/secondFactors');

        $page->assertSee('data-testid="setUpDue"', false)->assertSee('You have an admin role. Your admin access starts once you set up a second factor')->assertDontSee('attendance');
    }

    public function test_a_read_the_api_refuses_is_the_refusal_page_in_its_words(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', $this->path('secondFactors'), 429, A::refusal('overLimit', 'Too many requests just now.'));

        self::assertPortalPage($this->get('/portal/security/secondFactors')->assertSee('Too many requests just now.'), 429);
    }

    public function test_the_pages_ask_for_a_sign_in(): void
    {
        $this->get('/portal/security/secondFactors')->assertRedirect();
        $this->assertSame([], $this->api->callsTo('GET', $this->path('secondFactors')));
    }

    public function test_an_app_is_begun_through_a_reauthentication_and_its_secret_is_shown_once_and_kept_nowhere(): void
    {
        $log = $this->memoryLog();
        $this->signInAsMember();
        $this->scriptFactors([], [], 0);
        $begun = ['setUpId' => self::SET_UP_ID, 'secret' => self::SECRET, 'qrCode' => self::QR, 'expiresAt' => A::MOMENT];

        $answer = $this->sendThroughReauthentication('POST', $this->path('authenticatorSetUps'), 200, $begun, '/portal/security/secondFactors', 'POST', '/portal/security/secondFactors/authenticatorSetUps', [], 'beginAuthenticatorSetUp', ['personId' => $this->personId]);

        self::assertPortalPage($answer);
        $answer->assertSee('data-testid="authenticatorSecret"', false)->assertSee('value="'.self::SECRET.'"', false);
        $answer->assertSee('src="data:image/svg+xml;base64,'.base64_encode(self::QR).'"', false)->assertSee('data-testid="authenticatorQr"', false);
        $answer->assertDontSee('<svg xmlns', false);
        $answer->assertSee('name="setUpId" value="'.self::SET_UP_ID.'"', false)->assertSee('action="'.route('portal.secondFactors.confirm').'"', false);
        $this->assertNothingKept([self::SECRET, base64_encode(self::QR), 'M0 0h1v1H0z'], $log);
        $this->get('/portal/security/secondFactors')->assertDontSee(self::SECRET);
    }

    public function test_an_app_confirmed_shows_the_new_codes_once_and_keeps_them_nowhere(): void
    {
        $log = $this->memoryLog();
        $this->signInAsMember();
        $this->scriptFactors([self::app('phoneApp', 'Phone')], [], 10);
        $this->api->answer('POST', $this->path('authenticators'), 201, ['authenticator' => self::app('phoneApp', 'Phone'), 'recoveryCodes' => [self::RECOVERY_CODE, 'b3Zn-8vLc-4hQe']]);

        $answer = $this->post('/portal/security/secondFactors/authenticators', ['setUpId' => self::SET_UP_ID, 'name' => 'Phone', 'code' => self::CODE]);

        self::assertPortalPage($answer, 201);
        $answer->assertSee('data-testid="recoveryCodes"', false)->assertSee(self::RECOVERY_CODE)->assertSee('b3Zn-8vLc-4hQe')->assertSee('Phone is now set up as a second factor.');
        $answer->assertSee('href="'.route('portal.secondFactors.done').'"', false);
        $this->assertSame(['setUpId' => self::SET_UP_ID, 'name' => 'Phone', 'code' => self::CODE], $this->api->callsTo('POST', $this->path('authenticators'))[0]['body']);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/reauthenticationRequests'), 'Confirming asks no reauthentication.');
        $this->assertNothingKept([self::RECOVERY_CODE, self::CODE], $log);
        $this->get('/portal/security/secondFactors')->assertDontSee(self::RECOVERY_CODE);
    }

    public function test_a_confirm_the_server_answers_again_with_no_codes_shows_none_and_says_where_new_ones_are_made(): void
    {
        $this->signInAsMember();
        $this->api->answer('POST', $this->path('authenticators'), 201, ['authenticator' => self::app('phoneApp', 'Phone'), 'recoveryCodes' => []]);

        $answer = $this->post('/portal/security/secondFactors/authenticators', ['setUpId' => self::SET_UP_ID, 'name' => 'Phone', 'code' => self::CODE]);

        self::assertPortalPage($answer, 201);
        $answer->assertSee('Phone is now set up as a second factor.')->assertSee('are not shown again')->assertDontSee('data-testid="recoveryCodes"', false)->assertDontSee('These are your new recovery codes');
    }

    public function test_a_wrong_code_comes_back_to_the_form_with_no_secret_and_the_code_kept_nowhere_with_debug_on(): void
    {
        config(['app.debug' => true]);
        $log = $this->memoryLog();
        $this->signInAsMember();
        $this->api->answer('POST', $this->path('authenticators'), 400, A::refusal('malformed', 'That code did not work.', ['code' => 'Type the code your app shows now.']));

        $answer = $this->post('/portal/security/secondFactors/authenticators', ['setUpId' => self::SET_UP_ID, 'name' => 'Phone', 'code' => self::CODE]);

        $answer->assertRedirect(route('portal.secondFactors.confirmForm', ['setUpId' => self::SET_UP_ID]));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/reauthenticationRequests'));
        $this->assertNothingKept([self::CODE], $log);
        $page = $this->get('/portal/security/secondFactors/authenticatorSetUps/'.self::SET_UP_ID);
        self::assertPortalPage($page);
        $page->assertSee('That code did not work.')->assertSee('Type the code your app shows now.')->assertSee('data-testid="secretShownOnce"', false);
        $page->assertDontSee('data-testid="authenticatorSecret"', false)->assertDontSee('data-testid="authenticatorQr"', false)->assertDontSee(self::CODE);
        $page->assertSee('value="Phone"', false);
        $this->assertMatchesRegularExpression('/<input[^>]*class="[^"]*is-invalid[^"]*"[^>]*id="authenticatorCode"[^>]*value=""/', (string) $page->getContent());
        $page->assertSee('name="setUpId" value="'.self::SET_UP_ID.'"', false);
    }

    public function test_a_set_up_that_no_longer_waits_is_begun_again_from_the_second_factors_page(): void
    {
        $this->signInAsMember();
        $this->scriptFactors([], [], 0);
        $this->api->answer('POST', $this->path('authenticators'), 404, A::refusal('notFound', 'This set-up is not waiting any more. Begin again.'));

        $answer = $this->post('/portal/security/secondFactors/authenticators', ['setUpId' => self::SET_UP_ID, 'name' => 'Phone', 'code' => self::CODE]);

        $answer->assertRedirect(route('portal.secondFactors'));
        $this->get('/portal/security/secondFactors')->assertSee('This set-up is not waiting any more. Begin again.');
    }

    public function test_a_confirmation_refused_for_the_second_factor_is_shown_and_never_kept_for_later(): void
    {
        $this->signInAsMember();
        $this->api->answer('POST', $this->path('authenticators'), 403, A::refusal('secondFactorNeeded', 'Give your second factor again.'));

        $this->post('/portal/security/secondFactors/authenticators', ['setUpId' => self::SET_UP_ID, 'name' => 'Phone', 'code' => self::CODE])
            ->assertRedirect(route('portal.secondFactors.confirmForm', ['setUpId' => self::SET_UP_ID]));

        $this->assertEmpty(session(Reauthentications::SESSION_KEY), 'No form holding a code waits.');
        $this->assertStringNotContainsString(self::CODE, $this->storedEntry());
        $this->api->answer('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain());
        $this->get('/portal/security/secondFactors/authenticatorSetUps/'.self::SET_UP_ID)
            ->assertSee('Give your second factor again.')
            ->assertSee('data-testid="confirmDialog"', false);
        $this->assertStringNotContainsString(self::CODE, $this->storedEntry(), 'The page kept for the dialog holds no code.');
    }

    public function test_an_app_is_removed_through_a_reauthentication(): void
    {
        $this->signInAsMember();
        $this->scriptFactors([], [], 0);
        $app = A::id('phoneApp');

        $answer = $this->sendThroughReauthentication('DELETE', $this->path('authenticators/'.$app), 204, null, '/portal/security/secondFactors', 'DELETE', '/portal/security/secondFactors/authenticators/'.$app, [], 'removeAuthenticator', ['personId' => $this->personId, 'authenticatorId' => $app]);

        $answer->assertRedirect(route('portal.secondFactors'));
        $this->get('/portal/security/secondFactors')->assertSee('The app was removed. Its codes no longer work.');
    }

    public function test_a_refused_removal_comes_back_in_the_apis_words(): void
    {
        $this->signInAsMember();
        $this->scriptFactors([self::app('phoneApp', 'Phone')], [], 10);
        $app = A::id('phoneApp');
        $this->api->answer('DELETE', $this->path('authenticators/'.$app), 404, A::refusal('notFound', 'There is no such app.'));

        $this->delete('/portal/security/secondFactors/authenticators/'.$app)->assertRedirect(route('portal.secondFactors'));

        $this->get('/portal/security/secondFactors')->assertSee('There is no such app.')->assertDontSee('A developer\'s message the page never shows.');
    }

    public function test_new_codes_are_made_through_a_reauthentication_and_shown_once_and_kept_nowhere(): void
    {
        $log = $this->memoryLog();
        $this->signInAsMember();
        $this->scriptFactors([self::app('phoneApp', 'Phone')], [], 10);

        $answer = $this->sendThroughReauthentication('POST', $this->path('recoveryCodeSets'), 201, ['codes' => [self::RECOVERY_CODE]], '/portal/security/secondFactors', 'POST', '/portal/security/secondFactors/recoveryCodes', [], 'makeRecoveryCodes', ['personId' => $this->personId]);

        self::assertPortalPage($answer, 201);
        $answer->assertSee('data-testid="recoveryCodes"', false)->assertSee(self::RECOVERY_CODE)->assertSee('The ones you had before stop working.');
        $this->assertNothingKept([self::RECOVERY_CODE], $log);
        $this->get('/portal/security/secondFactors')->assertDontSee(self::RECOVERY_CODE);
    }

    public function test_codes_for_a_person_with_no_second_factor_are_refused_beside_their_button(): void
    {
        $this->signInAsMember();
        $this->scriptFactors([], [], 0);
        $this->api->answer('POST', $this->path('recoveryCodeSets'), 409, A::refusal('noSecondFactor', 'Set up a second factor first.'));

        $this->post('/portal/security/secondFactors/recoveryCodes')->assertRedirect(route('portal.secondFactors'));

        $this->assertMatchesRegularExpression('/data-testid="recoveryCodeCount".*Set up a second factor first\./s', (string) $this->get('/portal/security/secondFactors')->getContent());
    }

    public function test_done_goes_on_once_to_the_page_a_sign_in_kept(): void
    {
        $this->signInAsMember();
        $this->withSession([FinishSecondFactors::AFTER_SET_UP => '/admin/people?view=all']);

        $this->get('/portal/security/secondFactors/done')->assertRedirect('/admin/people?view=all');
        $this->get('/portal/security/secondFactors/done')->assertRedirect(route('portal.secondFactors'));
    }

    public function test_continue_is_offered_only_while_a_sign_in_waits_for_the_set_up(): void
    {
        $this->signInAsMember();
        $this->scriptFactors([], [], 0, true);
        $this->withSession([FinishSecondFactors::AFTER_SET_UP => '/admin']);

        $page = $this->get('/portal/security/secondFactors');

        self::assertPortalPage($page);
        $page->assertSee('<a class="btn btn-primary" href="'.route('portal.secondFactors.done').'" data-testid="secondFactorsDone">Continue</a>', false);
    }

    public function test_done_never_leads_off_the_frontend(): void
    {
        $this->signInAsMember();
        $this->withSession([FinishSecondFactors::AFTER_SET_UP => '//elsewhere.example/page']);

        $this->get('/portal/security/secondFactors/done')->assertRedirect(route('portal.secondFactors'));
    }

    /**
     * Script the person's second factors as readSecondFactors answers them.
     *
     * @param  list<array<string, mixed>>  $apps  Their apps.
     * @param  list<array<string, mixed>>  $passkeys  Their passkeys.
     * @param  int  $unused  How many recovery codes they have left.
     * @param  bool  $setUpDue  Whether a set-up is due.
     */
    private function scriptFactors(array $apps, array $passkeys, int $unused, bool $setUpDue = false): void
    {
        $this->api->answer('GET', $this->path('secondFactors'), 200, ['etag' => '"r3b6c3af503a0aa87100350cd00e492cf"', 'authenticators' => $apps, 'passkeys' => $passkeys, 'unusedRecoveryCodes' => $unused, 'setUpDue' => $setUpDue]);
    }

    /**
     * An authenticator app as the API answers it.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $name  What the person calls it.
     * @return array<string, mixed>
     */
    private static function app(string $word, string $name): array
    {
        return ['id' => A::id($word), 'etag' => '"rd49194037ebb09e029fe817b17449d7f"', 'name' => $name, 'createdAt' => A::MOMENT];
    }

    /**
     * A passkey as the API lists it.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $name  What the person calls it.
     * @return array<string, mixed>
     */
    private static function passkey(string $word, string $name): array
    {
        return ['id' => A::id($word), 'etag' => '"rd49194037ebb09e029fe817b17449d7f"', 'name' => $name, 'origin' => 'https://frontend.mh.test', 'worksHere' => true, 'createdAt' => A::MOMENT, 'lastUsedAt' => null];
    }

    /**
     * The API's path of one of the person's own resources.
     *
     * @param  string  $rest  What follows the person's id.
     */
    private function path(string $rest): string
    {
        return '/api/v1/people/'.$this->personId.'/'.$rest;
    }

    /**
     * A logger that records in memory, in place of the frontend's.
     */
    private function memoryLog(): MemoryLogger
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);

        return $log;
    }

    /**
     * Assert that none of these values is in the browser's session, its entry as stored, or the log.
     *
     * @param  list<string>  $values  The values.
     * @param  MemoryLogger  $log  The log.
     */
    private function assertNothingKept(array $values, MemoryLogger $log): void
    {
        $session = serialize($this->app['session.store']->all());
        $entry = $this->storedEntry();
        $logged = serialize($log->entries());
        foreach ($values as $value) {
            $this->assertStringNotContainsString($value, $session);
            $this->assertStringNotContainsString($value, $entry);
            $this->assertStringNotContainsString($value, $logged);
        }
    }

    /**
     * The browser's session's entry as it was written to the session store, decrypted.
     */
    private function storedEntry(): string
    {
        $session = $this->app->make('session.store');
        $this->assertInstanceOf(EncryptedStore::class, $session);
        $entry = $session->getEncrypter()->decrypt((string) $session->getHandler()->read($session->getId()));
        $this->assertIsString($entry);

        return $entry;
    }
}
