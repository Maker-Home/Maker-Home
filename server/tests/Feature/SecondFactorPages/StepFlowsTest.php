<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactorPages;

use App\Enums\FrontendSignIn\SecondFactorStepType;
use App\Enums\SecondFactor\SecondFactorType;
use App\Enums\SignInPages\LinkType;
use App\Http\Middleware\SignInPages\SignInPagesGroup;
use App\Models\People\Person;
use App\Services\SecondFactorPages\SignInPresses;
use App\Services\SecondFactorPages\StepFlows;
use App\Services\SignInPages\SignInLinks;
use App\Support\SecondFactor\FactorSetUp;
use App\Support\SecondFactor\PasskeyAddress;
use App\Support\SecondFactorPages\StepOffer;
use App\Support\SecondFactorPages\StepOutcome;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\ApiTestCase;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * The step after the first factor as a flow (docs/design.md SEC-2, SEC-20, API-13, R96, R128, R270): what
 * the sign-in's step and a link's step answer, as the state an operation answers and the address a page
 * goes to, called on the browser's own session through the sign-in pages' group by a probe route this
 * test adds, as a page and an operation both call it. The pages' own tests prove the pages still behave
 * as before; these prove each outcome, and that a press known by the fingerprint the first-party step
 * keeps for a handle it did not know finds the first press's note.
 */
final class StepFlowsTest extends SecondFactorPagesTestCase
{
    /** The probe's path, under the sign-in pages. */
    private const string PROBE = '/signIn/stepFlowProbe/';

    /** The header the probe takes the fingerprint of a press from, to set as the first-party step would. */
    private const string PRESSED_AS_HEADER = 'HTTP_X_PRESSED_AS';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware(SignInPagesGroup::MIDDLEWARE)->prefix('signIn')->group(function (): void {
            Route::get('/stepFlowProbe/{step}', fn (Request $request, string $step): JsonResponse => self::described(
                $this->app->make(StepFlows::class)->begin($request, SecondFactorStepType::from($step)),
            ));
            Route::get('/stepFlowProbe/{step}/ceremony', fn (Request $request, string $step): JsonResponse => new JsonResponse([
                'kept' => $this->app->make(StepFlows::class)->takeCeremony($request, SecondFactorStepType::from($step)) !== null,
            ]));
            Route::post('/stepFlowProbe/{step}/{way}', function (Request $request, string $step, string $way): JsonResponse {
                $pressedAs = $request->headers->get('X-Pressed-As');
                if (is_string($pressedAs)) {
                    $request->attributes->set(StepFlows::PRESSED_AS, $pressedAs);
                }
                $flows = $this->app->make(StepFlows::class);
                $type = SecondFactorStepType::from($step);

                return self::described($flows->answer($request, $type, SecondFactorType::from($way), (string) $request->input('answer'), $flows->takeCeremony($request, $type)));
            });
        });
        $routes = $this->app->make('router')->getRoutes();
        $routes->refreshNameLookups();
        $routes->refreshActionLookups();
    }

    public function test_with_no_sign_in_in_progress_the_step_has_ended_and_says_nothing(): void
    {
        $begun = $this->probe('GET', 'signIn');

        $this->assertSame(['offer' => false, 'state' => null, 'address' => '/signIn', 'code' => 'signInRanOut', 'fields' => [], 'wrong' => false, 'notice' => null], ApiTestCase::withoutTags($begun));
    }

    public function test_a_sign_in_in_progress_is_offered_the_ways_its_person_has_and_no_passkey_challenge_without_one(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithPassword($this->addressOf($made['person']));

        $begun = $this->probe('GET', 'signIn');

        $this->assertSame(['offer' => true, 'ways' => ['authenticatorCode', 'recoveryCode'], 'options' => false], ApiTestCase::withoutTags($begun));
        $this->assertSame(['kept' => false], ApiTestCase::withoutTags($this->probe('GET', 'signIn/ceremony')));
    }

    public function test_an_offer_with_a_passkey_keeps_its_challenge_for_the_answer_of_that_step_alone(): void
    {
        $made = $this->withPasskey();
        $this->signInWithPassword($this->addressOf($made['person']));

        $begun = $this->probe('GET', 'signIn');

        $this->assertTrue($begun['offer']);
        $this->assertContains('passkeyOrSecurityKey', $begun['ways']);
        $this->assertTrue($begun['options']);
        $this->assertSame(['kept' => false], ApiTestCase::withoutTags($this->probe('GET', 'link/ceremony')), 'The challenge is kept under its own step.');
        $this->assertSame(['kept' => true], ApiTestCase::withoutTags($this->probe('GET', 'signIn/ceremony')));
        $this->assertSame(['kept' => false], ApiTestCase::withoutTags($this->probe('GET', 'signIn/ceremony')), 'It is taken once.');
    }

    public function test_a_sign_in_in_progress_that_waited_too_long_is_ended_with_its_line_and_taken_out(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithPassword($this->addressOf($made['person']));
        $this->travel(601)->seconds();

        $answered = $this->probe('POST', 'signIn/authenticatorCode', ['answer' => $this->nextCode($made['secret'])]);

        $this->assertSame(['offer' => false, 'state' => null, 'address' => '/signIn', 'code' => 'signInRanOut', 'fields' => [], 'wrong' => false, 'notice' => 'That sign-in has expired. Sign in again.'], ApiTestCase::withoutTags($answered));
        $this->assertFalse($this->inProgressKept(), 'The sign-in in progress is taken out.');
        $this->assertSame([], $this->sessionsOf($made['person']));
    }

    public function test_a_wrong_code_is_answered_wrong_with_the_field_and_leaves_the_sign_in_waiting(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithPassword($this->addressOf($made['person']));

        $answered = $this->probe('POST', 'signIn/authenticatorCode', ['answer' => $this->wrongCode($made['secret'])]);

        $this->assertSame('malformed', $answered['code']);
        $this->assertTrue($answered['wrong']);
        $this->assertSame('/signIn/secondFactor', $answered['address']);
        $this->assertNull($answered['state']);
        $this->assertNotSame([], $answered['fields']);
        $this->assertTrue($this->inProgressKept(), 'The sign-in in progress still waits.');
        $this->assertSame([], $this->sessionsOf($made['person']));
    }

    public function test_a_right_code_signs_the_browser_in_with_a_new_session_id_and_answers_where_it_goes(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithPassword($this->addressOf($made['person']));
        $before = $this->cookie;

        $answered = $this->probe('POST', 'signIn/authenticatorCode', ['answer' => $this->nextCode($made['secret'])]);

        $this->assertSame(['offer' => false, 'state' => 'signedIn', 'address' => '/signIn/security', 'code' => null, 'fields' => [], 'wrong' => false, 'notice' => null], ApiTestCase::withoutTags($answered));
        $this->assertNotSame($before, $this->cookie, 'The sign-in gives the browser a new session id.');
        $sessions = $this->sessionsOf($made['person']);
        $this->assertCount(1, $sessions);
        $this->assertNotNull($sessions[0]->authenticator_code_proven_at);
        $this->browse('GET', '/signIn/security')->assertStatus(200);
    }

    public function test_a_press_known_by_the_fingerprint_of_a_handle_the_step_did_not_know_finds_the_first_press(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithPassword($this->addressOf($made['person']));
        $handle = (string) $this->cookie;
        $code = $this->nextCode($made['secret']);
        $this->assertSame('signedIn', $this->probe('POST', 'signIn/authenticatorCode', ['answer' => $code])['state']);
        $this->cookie = null;

        $again = $this->probe('POST', 'signIn/authenticatorCode', ['answer' => $code], [self::PRESSED_AS_HEADER => SignInPresses::fingerprintOf($handle)]);

        $this->assertSame('signedIn', $again['state'], 'The same answer under the old handle\'s fingerprint is the first answer.');
        $this->assertSame('/signIn/security', $again['address']);
        $this->browse('GET', '/signIn/security')->assertStatus(200);
        $this->assertCount(1, $this->sessionsOf($made['person']), 'Nothing was started a second time.');
    }

    public function test_under_the_old_handles_fingerprint_another_answer_signs_nobody_in_and_is_counted(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithPassword($this->addressOf($made['person']));
        $handle = (string) $this->cookie;
        $code = $this->nextCode($made['secret']);
        $this->probe('POST', 'signIn/authenticatorCode', ['answer' => $code]);
        $this->cookie = null;
        $badBefore = (int) DB::table('security_events')->where('type', 'badCredential')->sum('count');
        $fingerprint = [self::PRESSED_AS_HEADER => SignInPresses::fingerprintOf($handle)];

        $other = $this->probe('POST', 'signIn/authenticatorCode', ['answer' => $this->wrongCode($made['secret'])], $fingerprint);
        $right = $this->probe('POST', 'signIn/authenticatorCode', ['answer' => $code], $fingerprint);

        $this->assertSame('signInRanOut', $other['code']);
        $this->assertSame('signInRanOut', $right['code'], 'The other answer ended the note.');
        $this->assertSame($badBefore + 1, (int) DB::table('security_events')->where('type', 'badCredential')->sum('count'));
        $this->assertSame('/signIn', $this->pathOf($this->browse('GET', '/signIn/security')));
    }

    public function test_a_stated_fingerprint_that_is_not_one_is_not_read_and_the_session_id_is(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithPassword($this->addressOf($made['person']));
        $code = $this->nextCode($made['secret']);
        $this->probe('POST', 'signIn/authenticatorCode', ['answer' => $code]);

        $again = $this->probe('POST', 'signIn/authenticatorCode', ['answer' => $code], [self::PRESSED_AS_HEADER => 'not a fingerprint']);

        $this->assertSame('signedIn', $again['state'], 'The press is known by the session id it came with, which the first press gave.');
    }

    public function test_a_link_step_with_no_link_open_has_ended_at_the_page_that_says_the_link_does_not_work(): void
    {
        $begun = $this->probe('GET', 'link');
        $answered = $this->probe('POST', 'link/authenticatorCode', ['answer' => '123456']);

        $ended = ['offer' => false, 'state' => null, 'address' => '/signIn/linkNotWorking', 'code' => 'signInRanOut', 'fields' => [], 'wrong' => false, 'notice' => null];
        $this->assertSame($ended, $begun);
        $this->assertSame($ended, $answered);
    }

    public function test_a_link_step_for_a_person_with_no_second_factor_goes_on_to_the_new_password(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkType::Reset);
        $this->cookie = null;
        $this->browse('GET', self::linkPath($issued->address));

        $begun = $this->probe('GET', 'link');

        $this->assertSame(['offer' => false, 'state' => 'newPasswordNeeded', 'address' => '/signIn/newPassword', 'code' => null, 'fields' => [], 'wrong' => false, 'notice' => null], ApiTestCase::withoutTags($begun));
    }

    public function test_a_link_step_offers_the_ways_then_keeps_a_right_answer_for_the_link_and_a_second_press_checks_nothing(): void
    {
        $made = $this->withAuthenticator();
        $issued = $this->app->make(SignInLinks::class)->issue($made['person'], LinkType::Reset);
        $this->cookie = null;
        $this->browse('GET', self::linkPath($issued->address));
        $this->assertSame(['offer' => true, 'ways' => ['authenticatorCode', 'recoveryCode'], 'options' => false], ApiTestCase::withoutTags($this->probe('GET', 'link')));

        $wrong = $this->probe('POST', 'link/authenticatorCode', ['answer' => $this->wrongCode($made['secret'])]);
        $right = $this->probe('POST', 'link/authenticatorCode', ['answer' => $this->nextCode($made['secret'])]);
        $again = $this->probe('POST', 'link/authenticatorCode', ['answer' => $this->wrongCode($made['secret'])]);

        $this->assertSame('malformed', $wrong['code']);
        $this->assertTrue($wrong['wrong']);
        $this->assertSame('/signIn/secondFactor/link', $wrong['address']);
        $passed = ['offer' => false, 'state' => 'newPasswordNeeded', 'address' => '/signIn/newPassword', 'code' => null, 'fields' => [], 'wrong' => false, 'notice' => null];
        $this->assertSame($passed, $right);
        $this->assertSame($passed, $again, 'While the factor is kept for the link, an answer goes on with nothing checked.');
        $this->assertSame([], $this->sessionsOf($made['person']), 'The link step signs nobody in.');
    }

    public function test_a_sign_in_whose_person_has_a_factor_and_no_way_to_give_it_here_ends_saying_why(): void
    {
        $person = $this->withPasskeyElsewhere();
        $this->signInWithPassword($this->addressOf($person));

        $begun = $this->probe('GET', 'signIn');

        $this->assertSame(['offer' => false, 'state' => null, 'address' => '/signIn', 'code' => 'signInRanOut', 'fields' => [], 'wrong' => false, 'notice' => StepFlows::NO_WAY_HERE], ApiTestCase::withoutTags($begun));
        $this->assertFalse($this->inProgressKept(), 'The sign-in in progress is taken out.');
        $this->assertSame([], $this->sessionsOf($person));
    }

    public function test_a_link_step_for_a_person_with_a_factor_and_no_way_to_give_it_here_ends_and_never_goes_to_the_new_password(): void
    {
        $person = $this->withPasskeyElsewhere();
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkType::Reset);
        $this->cookie = null;
        $this->browse('GET', self::linkPath($issued->address));

        $begun = $this->probe('GET', 'link');
        $page = $this->browse('GET', '/signIn/secondFactor/link');

        $this->assertSame(['offer' => false, 'state' => null, 'address' => '/signIn', 'code' => 'signInRanOut', 'fields' => [], 'wrong' => false, 'notice' => StepFlows::NO_WAY_HERE], ApiTestCase::withoutTags($begun));
        $this->assertSame('/signIn', $this->pathOf($page), 'The step\'s page sends the browser to sign in, not round to the new password.');
        $this->assertNotNull($this->app->make(SignInLinks::class)->opened(self::secretOf($issued->address)), 'The link is left unused and still works.');
    }

    /**
     * A person with a password whose one second factor is a passkey made at a frontend's address, so it
     * does not work at the server's, and whose recovery codes are all used: a factor set up, and no way to
     * give it at the sign-in pages.
     */
    private function withPasskeyElsewhere(): Person
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $origin = 'https://front-'.bin2hex(random_bytes(4)).'.example.org';
        $request = Request::create(rtrim((string) config('app.url'), '/').'/api/v1/frontendPasskeys', 'POST');
        $request->attributes->set(PasskeyAddress::FIRST_PARTY_ORIGIN, $origin);
        $this->app->instance('request', $request);
        $device = new SoftwareAuthenticator($origin);
        $registration = $this->factors->beginPasskey($person);
        $setUp = $this->factors->registerPasskey($person, 'Security key', $registration->kept, $device->register($registration->forBrowser));
        $this->assertInstanceOf(FactorSetUp::class, $setUp);
        foreach ($setUp->recoveryCodes as $code) {
            $this->assertTrue($this->factors->useRecoveryCode($person, $code));
        }
        $this->app->instance('request', Request::create(rtrim((string) config('app.url'), '/').'/signIn'));
        $this->assertTrue($this->factors->isSetUp($person));
        $this->assertSame([], $this->factors->passkeysHere($person));

        return $person;
    }

    /**
     * Whether the browser's session still keeps a sign-in in progress.
     */
    private function inProgressKept(): bool
    {
        $values = $this->sessionValues();

        return is_array($values['signInPages'] ?? null) && isset($values['signInPages']['inProgress']);
    }

    /**
     * Call the probe as the browser and read what the flow answered.
     *
     * @param  string  $method  GET to begin, POST to answer.
     * @param  string  $path  The step, and for an answer the way.
     * @param  array<string, string>  $form  The answer.
     * @param  array<string, string>  $server  Server variables to add.
     * @return array<array-key, mixed>
     */
    private function probe(string $method, string $path, array $form = [], array $server = []): array
    {
        $answer = $this->browse($method, self::PROBE.$path, $form, $server);
        $answer->assertStatus(200);
        $described = json_decode((string) $answer->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($described);

        return $described;
    }

    /**
     * What a flow answered, as the probe gives it back.
     *
     * @param  StepOffer|StepOutcome  $answered  The flow's answer.
     */
    private static function described(StepOffer|StepOutcome $answered): JsonResponse
    {
        if ($answered instanceof StepOffer) {
            return new JsonResponse(['offer' => true, 'ways' => $answered->wayValues(), 'options' => $answered->passkeyOptions !== null]);
        }

        return new JsonResponse([
            'offer' => false,
            'state' => $answered->state?->value,
            'address' => $answered->address,
            'code' => $answered->refusal?->codeText(),
            'fields' => $answered->refusal === null ? [] : $answered->refusal->fields,
            'wrong' => $answered->answeredWrong,
            'notice' => $answered->notice,
        ]);
    }
}
