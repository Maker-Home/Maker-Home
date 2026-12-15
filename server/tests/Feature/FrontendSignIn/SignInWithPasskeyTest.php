<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignIn;

use App\Contracts\People\SuspensionRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\RateLimits\SecurityEventType;
use App\Models\People\Person;
use App\Models\SecondFactor\Passkey;
use App\Models\SignIn\SignInSession;
use App\Services\SecondFactor\PasskeySignIns;
use App\Services\SignInPages\SignInFlows;
use App\Support\ActedBy;
use App\Support\FirstParty\FirstPartyCall;
use App\Support\Refusal;
use App\Support\SecondFactor\FactorSetUp;
use App\Support\SignInPages\SignInPagesSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * Signing in with a passkey alone through a first-party frontend (docs/design.md SEC-70, SEC-2, SEC-16,
 * SEC-20, P12): the challenge names nobody and requires user verification; a right answer from a passkey
 * made at the frontend's address, registered discoverable and with user verification, signs the browser
 * in whole, with the passkey as the way and no second factor asked; and every other answer is refused in
 * the one way a wrong password is, counted by its source and held past the free tries.
 */
final class SignInWithPasskeyTest extends FrontendSignInTestCase
{
    private const string BEGIN = '/api/v1/frontendSignIns/passkeyChallenges';

    private const string ANSWER = '/api/v1/frontendSignIns/passkeys';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->forgetInstance(PasskeySignIns::class);
    }

    public function test_the_challenge_names_nobody_and_requires_user_verification(): void
    {
        $begun = $this->begin(null);

        $begun->assertStatus(200);
        $this->assertSame('required', $begun->json('passkeyOptions.userVerification'));
        $this->assertSame([], $begun->json('passkeyOptions.allowCredentials') ?? []);
        $this->assertSame((string) parse_url($this->frontend->origin, PHP_URL_HOST), $begun->json('passkeyOptions.rpId'));
        $this->assertIsString($begun->json('passkeyOptions.challenge'));
    }

    public function test_a_right_answer_signs_the_browser_in_whole_with_the_passkey_as_the_way(): void
    {
        $made = $this->withPasskeyHere();
        [$handle, $options] = $this->challenge(null);

        $answer = $this->answer($handle, $made['device']->answer($options));

        $answer->assertStatus(200)->assertJsonPath('state', 'signedIn');
        $this->assertNotSame($handle, $this->handleOf($answer), 'The browser is given a new handle at sign-in.');
        $sessions = $this->openSessionsOf($made['person']);
        $this->assertCount(1, $sessions);
        $session = (new SignInSession)->newQuery()->whereKey($sessions[0]->id)->firstOrFail();
        $this->assertNotNull($session->passkey_proven_at, 'The sign-in session records the passkey as its way.');
        $this->assertNotNull($session->secondFactorProvenAt(), 'The second factor stands proven.');
        $this->assertNull($session->password_proven_at, 'No password was typed.');
        $code = $this->askCode($this->handleOf($answer));
        $code['response']->assertStatus(200)->assertJsonStructure(['code']);
        $this->assertNotSame([], $this->announced(HookName::SignInNewDevice), 'A sign-in from a new browser is announced, as a password\'s is.');
        $this->assertSame(0, $this->wrongPasswordEvents(), 'A right passkey is not counted as a refusal.');
    }

    public function test_a_passkey_registered_before_its_registration_was_recorded_is_refused_as_a_wrong_password_is(): void
    {
        $made = $this->withPasskeyHere();
        $passkey = (new Passkey)->newQuery()->where('person_id', $made['person']->id)->firstOrFail();
        DB::transaction(static fn (): bool => $passkey->forceFill(['registered_with_user_verification' => null, 'discoverable' => null])->save());

        $this->assertRefused($this->signInWith($made['device']), $made['person'], 'the passkey is a second factor alone');
    }

    public function test_a_passkey_registered_without_user_verification_is_refused(): void
    {
        $made = $this->withPasskeyHere(verifiesPerson: false);
        $made['device']->verifiesPerson = true;
        $this->assertFalse((new Passkey)->newQuery()->where('person_id', $made['person']->id)->firstOrFail()->registered_with_user_verification);

        $this->assertRefused($this->signInWith($made['device']), $made['person'], 'the passkey is a second factor alone');
    }

    public function test_a_passkey_the_browser_said_is_not_discoverable_is_refused(): void
    {
        $made = $this->withPasskeyHere(discoverable: false);

        $this->assertRefused($this->signInWith($made['device']), $made['person'], 'the passkey is a second factor alone');
    }

    public function test_an_answer_without_user_verification_is_refused(): void
    {
        $made = $this->withPasskeyHere();
        $made['device']->verifiesPerson = false;

        $this->assertRefused($this->signInWith($made['device']), $made['person'], 'the passkeys library refused the answer');
    }

    public function test_an_answer_with_no_user_handle_is_refused(): void
    {
        $made = $this->withPasskeyHere();
        $made['device']->answersAs = '';

        $this->assertRefused($this->signInWith($made['device']), $made['person'], 'the answer\'s user handle is not the passkey\'s person');
        $this->assertSame(1, $this->wrongPasswordEvents(), 'A refused passkey is counted against the caller\'s address as a wrong password is.');
    }

    public function test_an_answer_whose_user_handle_names_another_person_is_refused(): void
    {
        $made = $this->withPasskeyHere();
        $other = $this->withPasskeyHere();
        $made['device']->answersAs = $other['handle'];

        $this->assertRefused($this->signInWith($made['device']), $made['person'], 'the answer\'s user handle is not the passkey\'s person');
        $this->assertSame([], $this->openSessionsOf($other['person']));
    }

    public function test_a_passkey_of_another_address_is_refused(): void
    {
        $made = $this->withPasskeyHere(origin: null);

        $this->assertRefused($this->signInWith($made['device']), $made['person'], 'no passkey of this address answered');
    }

    public function test_an_answer_to_a_challenge_another_browser_was_given_is_refused(): void
    {
        $made = $this->withPasskeyHere();
        [, $options] = $this->challenge(null);

        $this->assertRefused($this->answer($this->newHandle(), $made['device']->answer($options)), $made['person'], 'no challenge waits for it, or it is not an answer to one');
    }

    public function test_an_answer_sent_again_is_refused_once_its_challenge_was_used(): void
    {
        $made = $this->withPasskeyHere();
        [$handle, $options] = $this->challenge(null);
        $credential = $made['device']->answer($options);
        $first = $this->answer($handle, $credential)->assertStatus(200);
        $this->signOut($this->handleOf($first));

        $this->assertRefused($this->answer($handle, $credential), $made['person'], 'no challenge waits for it, or it is not an answer to one');
    }

    public function test_a_suspended_person_is_refused(): void
    {
        $made = $this->withPasskeyHere();
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SuspensionRepository::class)->suspend($made['person'], 'Sample suspension.', ActedBy::person($this->people->person(50))));

        $this->assertRefused($this->signInWith($made['device']), $made['person'], null);
    }

    public function test_wrong_answers_are_counted_by_source_and_held_past_the_free_ones_as_wrong_passwords_are(): void
    {
        $made = $this->withPasskeyHere();
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING, 2);
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORD_LONGEST_WAIT_SECONDS, 30);
        $this->freezeTime();
        $guesser = self::randomAddress('2001:db8:70', '1');
        $this->browserAddress = $guesser;
        foreach (range(1, 3) as $guess) {
            $this->answer($this->newHandle(), '{"id":"x","rawId":"x","type":"public-key","response":{}}')->assertJsonPath('error.code', 'signInRefused');
        }

        [$handle, $options] = $this->challenge(null);
        $held = $this->answer($handle, $made['device']->answer($options));
        $held->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertSame('2', $held->headers->get('Retry-After'));
        $this->assertSame('Too many tries with a passkey from here. Wait 2 seconds, then try again.', $held->json('error.message'));
        $this->assertSame(['passkey'], array_keys((array) $held->json('error.fields')));
        $this->assertSame([], $this->openSessionsOf($made['person']), 'A held answer is not checked.');

        $this->browserAddress = self::randomAddress('2001:db8:71', '1');
        $this->signInWith($made['device'])->assertStatus(200)->assertJsonPath('state', 'signedIn');

        $this->browserAddress = $guesser;
        $this->travel(2)->seconds();
        $this->signInWith($made['device'])->assertStatus(200)->assertJsonPath('state', 'signedIn');
    }

    /**
     * How many wrong passwords are counted as security events against the browser's address.
     */
    private function wrongPasswordEvents(): int
    {
        return (int) DB::table('security_events')->where('type', SecurityEventType::WrongPassword->value)->where('subject', $this->browserAddress)->sum('count');
    }

    /**
     * Begin a sign-in's challenge, as the frontend calls it.
     *
     * @param  ?string  $handle  The browser's handle; null to state none.
     * @return TestResponse<Response>
     */
    private function begin(?string $handle): TestResponse
    {
        return $this->callOperation('POST', self::BEGIN, null, $this->through($handle));
    }

    /**
     * Begin a challenge: the handle the browser keeps and the options for its passkey call.
     *
     * @param  ?string  $handle  The browser's handle; null for a browser that has none yet.
     * @return array{0: string, 1: array<array-key, mixed>}
     */
    private function challenge(?string $handle): array
    {
        $begun = $this->begin($handle)->assertStatus(200);
        $options = $begun->json('passkeyOptions');
        $this->assertIsArray($options);

        return [$this->handleOf($begun), $options];
    }

    /**
     * Send an answer, as the frontend passes it on.
     *
     * @param  string  $handle  The browser's handle.
     * @param  string  $credential  The browser's public-key credential, as JSON.
     * @return TestResponse<Response>
     */
    private function answer(string $handle, string $credential): TestResponse
    {
        return $this->callOperation('POST', self::ANSWER, ['answer' => $credential], $this->through($handle));
    }

    /**
     * A new browser's whole sign-in with a device: the challenge begun and answered.
     *
     * @param  SoftwareAuthenticator  $device  The device.
     * @return TestResponse<Response>
     */
    private function signInWith(SoftwareAuthenticator $device): TestResponse
    {
        [$handle, $options] = $this->challenge(null);

        return $this->answer($handle, $device->answer($options));
    }

    /**
     * Assert an answer was refused in the one way, the same words for every reason, and signed nobody in.
     *
     * @param  TestResponse<Response>  $answer  The answer.
     * @param  Person  $person  The person whose passkey it was.
     * @param  ?string  $reason  What did not hold, as the log says it; null where the check passed and the person may not sign in.
     */
    private function assertRefused(TestResponse $answer, Person $person, ?string $reason): void
    {
        $answer->assertStatus(422)->assertJsonPath('error.code', 'signInRefused');
        $this->assertSame(SignInFlows::PASSKEY_REFUSED, $answer->json('error.message'));
        $this->assertSame(['passkey' => SignInFlows::PASSKEY_REFUSED], self::withoutTags($answer->json('error.fields')));
        $this->assertSame([], $this->openSessionsOf($person));
        $logged = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['message'] === 'Passkey sign-in refused'));
        $this->assertSame($reason, $logged === [] ? null : $logged[count($logged) - 1]['context']['reason'] ?? null, 'The log says what did not hold, which the answer never does.');
    }

    /**
     * A person with a sign-in and a passkey registered from a software authenticator at an address: the
     * frontend's by default, or the server's own for null.
     *
     * @param  string|false|null  $origin  The frontend's origin; false for the test's frontend; null for the server's pages.
     * @param  bool  $verifiesPerson  Whether the device verifies the person at registration.
     * @param  ?bool  $discoverable  What the device says of whether its credential is discoverable.
     * @return array{person: Person, device: SoftwareAuthenticator, handle: string}
     */
    private function withPasskeyHere(string|false|null $origin = false, bool $verifiesPerson = true, ?bool $discoverable = true): array
    {
        $origin = $origin === false ? $this->frontend->origin : $origin;
        $person = $this->people->withSignIn();
        $request = Request::create('/', 'POST');
        if ($origin !== null) {
            $request->attributes->set(FirstPartyCall::ORIGIN_ATTRIBUTE, $origin);
        }
        $this->swap('request', $request);
        $device = new SoftwareAuthenticator($origin ?? rtrim((string) config('app.url'), '/'));
        $device->verifiesPerson = $verifiesPerson;
        $device->discoverable = $discoverable;
        $registration = $this->factors->beginPasskey($person);
        $user = $registration->forBrowser['user'] ?? null;
        $this->assertIsArray($user);
        $this->assertInstanceOf(FactorSetUp::class, $this->factors->registerPasskey($person, 'Phone', $registration->kept, $device->register($registration->forBrowser)));

        return ['person' => $person, 'device' => $device, 'handle' => (string) $user['id']];
    }
}
