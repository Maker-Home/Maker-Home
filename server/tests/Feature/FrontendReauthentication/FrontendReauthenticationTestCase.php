<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendReauthentication;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\SignInAddressRepository;
use App\Models\People\Person;
use App\Models\SignIn\Reauthentication;
use App\Models\SignIn\SignInSession;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SignInPages\Passwords;
use App\Support\SecondFactor\FactorSetUp;
use App\Support\SecondFactor\PasskeyAddress;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\FirstParty\FirstPartyTestCase;
use Tests\Support\SecondFactor\SoftwareAuthenticator;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * The base of the frontendReauthentication tag's tests: a person signed in, a token a client got for their sign-in
 * session, and a browser's handle opened through a marked key and signed in to that session, so each call
 * goes through the whole kernel as a first-party frontend's dialog makes it. The handle a call is
 * answered with is the one the browser keeps for the next, as the frontend's cookie keeps it. Messages are
 * recorded, not sent, and refused inside a transaction, as the real notifier refuses one.
 */
abstract class FrontendReauthenticationTestCase extends FirstPartyTestCase
{
    /** The password every person of these tests is given. */
    protected const string PASSWORD = 'a password that is long enough here';

    protected RecordingNotifier $notifier;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->notifier = new RecordingNotifier;
        $this->swap(Notifier::class, new OutsideTransactionNotifier($this->notifier, $this->app->make(ConnectionInterface::class)));
    }

    /**
     * A person with a password, signed in, with a token and a browser signed in through the frontend.
     *
     * @param  bool  $secondFactor  Whether the person has an authenticator app and signed in with it.
     * @param  ?Person  $person  Who; a new person with a sign-in address when null.
     * @return array{person: Person, session: SignInSession, token: array<string, string>, handle: string}
     */
    protected function browser(bool $secondFactor = false, ?Person $person = null): array
    {
        $person ??= $this->people->withSignIn();
        $this->app->make(Passwords::class)->set($person, self::PASSWORD);
        $signedIn = $this->callers->signedIn($person, secondFactor: $secondFactor);

        return [
            'person' => $signedIn['person'],
            'session' => $signedIn['session'],
            'token' => $signedIn['headers'],
            'handle' => $this->frontends->signedInHandle($this->frontend, $signedIn['session']),
        ];
    }

    /**
     * Call an operation of the tag as the browser's frontend does, keeping the handle the answer gives.
     *
     * @param  array{person: Person, session: SignInSession, token: array<string, string>, handle: string}  $browser  The browser.
     * @param  string  $path  The path under `/api/v1`.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @return TestResponse<Response>
     */
    protected function dialog(array &$browser, string $path, ?array $body = null): TestResponse
    {
        $response = $this->callOperation('POST', '/api/v1'.$path, $body, $this->frontend->headers($browser['handle'], $browser['token']));
        $handle = $response->headers->get('MH-Browser-Session');
        if (is_string($handle)) {
            $browser['handle'] = $handle;
        }

        return $response;
    }

    /**
     * Begin a reauthentication, answered 200.
     *
     * @param  array{person: Person, session: SignInSession, token: array<string, string>, handle: string}  $browser  The browser.
     * @param  string  $operationId  The operation it is for.
     * @param  array<string, string>  $pathParameters  Its path parameters.
     * @return TestResponse<Response>
     */
    protected function begin(array &$browser, string $operationId = 'registerClient', array $pathParameters = []): TestResponse
    {
        $begun = $this->dialog($browser, '/frontendReauthentications', ['operationId' => $operationId, 'pathParameters' => (object) $pathParameters]);
        $begun->assertStatus(200);

        return $begun;
    }

    /**
     * Fresh recovery codes for a person who has a second factor.
     *
     * @param  Person  $person  The person.
     * @return list<string>
     */
    protected function recoveryCodes(Person $person): array
    {
        return $this->app->make(SecondFactorService::class)->newRecoveryCodes($person);
    }

    /**
     * Register a passkey for a person at an address, as the second factor part does for a request made
     * there.
     *
     * @param  Person  $person  The person.
     * @param  string  $origin  The address; the frontend's, or the server's own.
     */
    protected function passkeyAt(Person $person, string $origin): SoftwareAuthenticator
    {
        $request = Request::create('https://server.example.org/api/v1/people', 'POST');
        if ($origin === $this->frontend->origin) {
            $request->attributes->set(PasskeyAddress::FIRST_PARTY_ORIGIN, $origin);
        }
        $this->swap('request', $request);
        $device = new SoftwareAuthenticator($origin);
        $factors = $this->app->make(SecondFactorService::class);
        $registration = $factors->beginPasskey($person);
        $this->assertInstanceOf(FactorSetUp::class, $factors->registerPasskey($person, 'Security key', $registration->kept, $device->register($registration->forBrowser)));

        return $device;
    }

    /**
     * The server's own address, where a passkey made on its own pages belongs.
     */
    protected function serverOrigin(): string
    {
        return $this->app->make(PasskeyAddress::class)->serverOrigin();
    }

    /**
     * A reauthentication, read afresh by its public id.
     *
     * @param  string  $publicId  The reauthentication's id.
     */
    protected function reauthentication(string $publicId): Reauthentication
    {
        return (new Reauthentication)->newQuery()->where('public_id', $publicId)->firstOrFail();
    }

    /**
     * The newest message of a type sent to an address: its link, with the secret.
     *
     * @param  string  $key  The notice.
     * @param  Person  $person  Whose sign-in address it went to.
     */
    protected function linkSentTo(string $key, Person $person): string
    {
        $address = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($person)?->value;
        $sent = $this->notifier->to($key, $address);
        $this->assertNotSame([], $sent, "A {$key} went to the address.");
        $link = $sent[count($sent) - 1]->secrets['link'] ?? null;
        $this->assertIsString($link);

        return $link;
    }

    /**
     * The secret a link carries in its query.
     *
     * @param  string  $link  The link's full address.
     */
    protected static function secretOf(string $link): string
    {
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        $secret = $query['secret'] ?? '';

        return is_string($secret) ? $secret : '';
    }
}
