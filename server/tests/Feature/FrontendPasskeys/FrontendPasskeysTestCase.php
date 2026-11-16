<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendPasskeys;

use App\Contracts\People\SecondFactorStates;
use App\Contracts\ReauthenticationVerifier;
use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Enums\Catalogue\HookName;
use App\Models\People\Person;
use App\Models\SecondFactor\Passkey;
use App\Models\SignIn\SignInSession;
use App\Services\SecondFactor\SecondFactorCheckService;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SecondFactor\WrongAnswers;
use App\Support\SecondFactor\FactorSetUp;
use App\Support\SecondFactor\PasskeyAddress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\FirstParty\FirstPartyTestCase;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\MemoryLogger;
use Tests\Support\SecondFactor\SoftwareAuthenticator;
use Tests\Support\SecondFactor\StoredValueSearch;

/**
 * The base of the integration tests of the tag `frontendPasskeys`: its operations through the whole
 * kernel, called through a first-party frontend of the test's own with a marked key, the person's token and
 * the browser's handle, as the frontend calls them. Reauthentications are given unless a test takes them back,
 * hooks are recorded and the log is kept in memory.
 */
abstract class FrontendPasskeysTestCase extends FirstPartyTestCase
{
    protected ScriptedReauthentications $reauthentications;

    protected MemoryLogger $log;

    protected SecondFactorService $factors;

    /** @var array<string, string> The set-up last begun for each person, by their id. */
    private array $setUpIds = [];

    /** The tables a secret or a code could leak into. */
    private const array LEAK_TABLES = ['audit_entries', 'audit_sensitive_values', 'log_entries', 'hook_outbox', 'security_events', 'jobs'];

    /**
     * Each leak table's highest id when the test began.
     *
     * @var array<string, int>
     */
    private array $before = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        foreach ([SecondFactorService::class, SecondFactorStates::class, SecondFactorCheckService::class, SecondFactorChecks::class, WrongAnswers::class] as $holds) {
            $this->app->forgetInstance($holds);
        }
        $this->reauthentications = new ScriptedReauthentications;
        $this->reauthentications->given = true;
        $this->app->instance(ReauthenticationVerifier::class, $this->reauthentications);
        $this->factors = $this->app->make(SecondFactorService::class);
        foreach (self::LEAK_TABLES as $table) {
            $this->before[$table] = (int) DB::table($table)->max('id');
        }
    }

    /**
     * A person signed in, with a token, and a browser of this test's frontend signed in to the same
     * sign-in session.
     *
     * @param  bool  $secondFactor  Whether the person has a second factor, proven in the session.
     * @param  ?Person  $person  Who signs in; a new person when null.
     * @return array{person: Person, session: SignInSession, handle: string, headers: array<string, string>}
     */
    protected function signedInBrowser(bool $secondFactor = true, ?Person $person = null): array
    {
        $signedIn = $this->callers->signedIn($person, null, $secondFactor);
        $handle = $this->frontends->signedInHandle($this->frontend, $signedIn['session']);

        return [
            'person' => $signedIn['person'],
            'session' => $signedIn['session'],
            'handle' => $handle,
            'headers' => $this->frontend->headers($handle, $signedIn['headers']),
        ];
    }

    /**
     * Begin a set-up through the operation, and answer it.
     *
     * @param  array{person: Person, headers: array<string, string>}  $browser  The browser.
     * @return TestResponse<Response>
     */
    protected function beginSetUp(array $browser): TestResponse
    {
        $begun = $this->callOperation('POST', $this->setUpsPath($browser['person']), headers: $browser['headers']);
        $setUpId = $begun->json('setUpId');
        if (is_string($setUpId)) {
            $this->setUpIds[$browser['person']->public_id] = $setUpId;
        }

        return $begun;
    }

    /**
     * The id of the set-up last begun for a person through {@see beginSetUp()}, which registering names;
     * an id no set-up has where none was begun.
     *
     * @param  array{person: Person}  $browser  The browser.
     */
    protected function setUpIdOf(array $browser): string
    {
        return $this->setUpIds[$browser['person']->public_id] ?? str_repeat('a', 32);
    }

    /**
     * The options a set-up's answer gives the browser.
     *
     * @param  TestResponse<Response>  $begun  The answer of `beginPasskeySetUp`.
     * @return array<array-key, mixed>
     */
    protected function optionsOf(TestResponse $begun): array
    {
        $begun->assertStatus(201);
        $options = json_decode((string) $begun->json('options'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($options);

        return $options;
    }

    /**
     * Begin a set-up and register what a device makes for it, through the operations.
     *
     * @param  array{person: Person, headers: array<string, string>}  $browser  The browser.
     * @param  SoftwareAuthenticator  $device  The device.
     * @param  string  $name  What the person calls it.
     * @return TestResponse<Response>
     */
    protected function registerThrough(array $browser, SoftwareAuthenticator $device, string $name = 'Laptop'): TestResponse
    {
        $options = $this->optionsOf($this->beginSetUp($browser));

        return $this->callOperation('POST', $this->passkeysPath($browser['person']), ['setUpId' => $this->setUpIdOf($browser), 'name' => $name, 'answer' => $device->register($options)], $browser['headers']);
    }

    /**
     * A passkey made on the server's own pages for a person, at the server's address: the request in hand
     * is one no first-party step passed.
     *
     * @param  Person  $person  The person.
     */
    protected function serverPasskey(Person $person): Passkey
    {
        $this->app->instance('request', Request::create('/'));
        $device = new SoftwareAuthenticator($this->app->make(PasskeyAddress::class)->serverOrigin());
        $registration = $this->factors->beginPasskey($person);
        $setUp = $this->factors->registerPasskey($person, 'Server key', $registration->kept, $device->register($registration->forBrowser));
        $this->assertInstanceOf(FactorSetUp::class, $setUp);

        return $this->factors->findPasskey($person, $setUp->id->value) ?? throw new \LogicException('The passkey just made is on file.');
    }

    /**
     * The path of a person's set-ups.
     *
     * @param  Person  $person  The person.
     */
    protected function setUpsPath(Person $person): string
    {
        return '/api/v1/people/'.$person->public_id.'/passkeySetUps';
    }

    /**
     * The path of a person's passkeys, or of one of them.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $passkeyId  One passkey's id; null for the collection.
     */
    protected function passkeysPath(Person $person, ?string $passkeyId = null): string
    {
        return '/api/v1/people/'.$person->public_id.'/passkeys'.($passkeyId === null ? '' : '/'.$passkeyId);
    }

    /**
     * The hooks of a name announced so far, with what each was about.
     *
     * @param  HookName  $hook  The hook.
     * @return list<array<string, string|int|bool|null>>
     */
    protected function announced(HookName $hook): array
    {
        $about = [];
        foreach ($this->hooks->announced as [$name, $facts]) {
            if ($name === $hook) {
                $about[] = $facts;
            }
        }

        return $about;
    }

    /**
     * What of a passkey's answer would show wherever the answer was written: the two values the browser
     * made, which hold no character a JSON text or a log line would escape.
     *
     * @param  string  $answer  The answer, as JSON.
     * @return list<string>
     */
    protected function answerValues(string $answer): array
    {
        $credential = json_decode($answer, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($credential);
        $response = $credential['response'] ?? null;
        $this->assertIsArray($response);

        return [(string) $response['clientDataJSON'], (string) $response['attestationObject']];
    }

    /**
     * Fail if any row this test wrote where a secret could leak, any log line, the browser's session entry
     * or any of the texts holds one of the values.
     *
     * @param  list<string>  $values  The secrets and codes.
     * @param  list<string>  $handles  The browsers whose session entries are read.
     * @param  list<string>  $texts  More texts, such as pages or reported exceptions.
     */
    protected function assertNowhere(array $values, array $handles, array $texts = []): void
    {
        $everything = ['the log' => (string) json_encode($this->log->entries())];
        foreach (self::LEAK_TABLES as $table) {
            $everything[$table] = (string) json_encode(DB::table($table)->where('id', '>', $this->before[$table])->get());
        }
        foreach ($handles as $handle) {
            $everything['the session of '.$handle] = $this->sessionHeld($handle);
        }
        foreach ($texts as $n => $text) {
            $everything['text '.$n] = $text;
        }
        foreach ($values as $value) {
            foreach ($everything as $where => $text) {
                $this->assertFalse(StoredValueSearch::holds($text, $value), "A secret or a code is in {$where}.");
            }
        }
    }
}
