<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\ActorContext;
use App\Contracts\HookAnnouncer;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\People\SuspensionRepository;
use App\Contracts\Permissions\SystemAdmins;
use App\Contracts\SettingsReader;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Models\SignIn\SignInSession;
use App\Services\SignIn\SigningKeys;
use App\Support\SettingDeclarations;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\PersonFixture;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\RecordingHookAnnouncer;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * The base of the sign-in part's integration tests: the real caller identifier, Passport's real
 * addresses, the run's own signing pair and the real permission function, with hooks recorded, every
 * setting at its default as a value a test can change, and a person acting for the fixtures' writes.
 * A role is given through the permissions part's own services ({@see systemAdmin()}).
 */
abstract class SignInTestCase extends ApiTestCase
{
    protected RecordingHookAnnouncer $hooks;

    protected StaticSettings $settings;

    protected CallerFixture $callers;

    protected PersonFixture $people;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $keys = $this->app->make(SigningKeys::class);
        if (! $keys->exist()) {
            $keys->make();
        }
        $this->hooks = new RecordingHookAnnouncer($this->app->make(ConnectionInterface::class));
        $this->swap(HookAnnouncer::class, $this->hooks);
        // The run's first test migrates, and what that makes holds the announcer that was bound then.
        foreach ([SuspensionRepository::class, PersonRepository::class, SignInAddressRepository::class, PersonMerger::class, SignInSessionRepository::class] as $holdsAnnouncer) {
            $this->app->forgetInstance($holdsAnnouncer);
        }
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->settings = new StaticSettings($values);
        $this->swap(SettingsReader::class, $this->settings);
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());
        $this->callers = $this->app->make(CallerFixture::class);
        $this->people = $this->app->make(PersonFixture::class);
    }

    /**
     * Call an operation, as the base class does, each call as a request of its own: Passport keeps
     * what it found about a client for the rest of a request, and a web request has an application of
     * its own.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        Once::flush();

        return parent::callOperation($method, $uri, $body, $headers);
    }

    /**
     * Post a form to the token address, as a client does, as a request of its own.
     *
     * @param  array<string, string>  $form  The form.
     * @param  array<string, string>  $headers  Headers to send beside it, such as a frontend's key and the address it states.
     * @return TestResponse<Response>
     */
    protected function tokenAddress(array $form, array $headers = []): TestResponse
    {
        Once::flush();
        $server = ['HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', '/oauth/token', $form, [], [], $server);
    }

    /**
     * A person made a system admin through the permissions part's own service, signed in with a second
     * factor just proven, so their role's powers are live in the session.
     *
     * @return array{person: Person, session: SignInSession, client: Client, secret: string, token: string, refreshToken: string, headers: array<string, string>}
     */
    protected function systemAdmin(): array
    {
        $person = $this->people->withSignIn();
        $this->app->make(SystemAdmins::class)->grant($person);

        return $this->callers->admin($person);
    }

    /**
     * A session read again from the database.
     *
     * @param  SignInSession  $session  The session as the test holds it.
     */
    protected function stored(SignInSession $session): SignInSession
    {
        return (new SignInSession)->newQuery()->whereKey($session->id)->firstOrFail();
    }

    /**
     * How many audit entries the trail holds about one record, of one action.
     *
     * @param  string  $recordType  The type, such as `signInSession`.
     * @param  string  $publicId  The record's public id.
     * @param  string  $action  `created`, `updated` or `deleted`.
     */
    protected function entries(string $recordType, string $publicId, string $action): int
    {
        return DB::table('audit_entries')->where('record_type', $recordType)->where('record_public_id', $publicId)->where('action', $action)->count();
    }
}
