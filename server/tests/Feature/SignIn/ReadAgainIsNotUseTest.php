<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\People\PersonRecords;
use App\Contracts\SignIn\SignInSessions;
use App\Contracts\SignIn\SinglePurposeLinks;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SignInSessionType;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\SignIn\Client;
use App\Models\SignIn\SignInSession;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\Api\ReadAgain;
use App\Support\Refusal;
use App\Support\Seams\SinglePurposeLinkTypes;
use App\Support\SignIn\LinkSubject;
use App\Support\SignIn\LinkSubjects;
use App\Support\SignIn\SignInSettings;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\SignIn\LinkSampleOperations;

/**
 * A call marked as no person's, `MH-Read-Again: 1`, such as a page reading itself again (docs/design.md
 * SEC-21, API-15): it is checked and answered as any other call, with every credential, and it does not
 * stamp the sign-in session as used. So with nothing but such calls a role's powers lapse at their idle
 * limit and the session itself ends at its own, its renewal value refused; one call a person made keeps
 * both. Only the exact value `1` marks a call. The limits are read from the settings, with the clock
 * moved past them.
 */
final class ReadAgainIsNotUseTest extends SignInTestCase
{
    /** The header that marks a call. */
    private const array MARKED = [ReadAgain::HEADER => '1'];

    private SignInSessions $sessions;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->sessions = $this->app->make(SignInSessions::class);
    }

    public function test_a_marked_call_leaves_the_session_s_last_use_and_an_unmarked_one_or_another_value_moves_it(): void
    {
        $signedIn = $this->callers->signedIn();
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(200);
        $used = $this->lastUsed($signedIn['session']);

        $this->travel(60)->seconds();
        $this->callOperation('GET', '/api/v1/tokens/current', headers: [...$signedIn['headers'], ...self::MARKED])->assertStatus(200);
        $this->assertSame($used, $this->lastUsed($signedIn['session']), 'A marked call is no use.');

        foreach ([[], [ReadAgain::HEADER => 'true'], [ReadAgain::HEADER => '0'], [ReadAgain::HEADER => '']] as $headers) {
            $this->travel(60)->seconds();
            $before = $this->lastUsed($signedIn['session']);
            $this->callOperation('GET', '/api/v1/tokens/current', headers: [...$signedIn['headers'], ...$headers])->assertStatus(200);
            $this->assertGreaterThan($before, $this->lastUsed($signedIn['session']), 'A call not marked with exactly 1 is use.');
        }
    }

    public function test_with_marked_calls_alone_a_role_s_powers_lapse_at_their_idle_limit_and_one_unmarked_call_keeps_them(): void
    {
        $idle = $this->settings->integer(SignInSettings::ROLE_POWERS_IDLE_SECONDS);
        $this->assertLessThan($this->settings->integer(SignInSettings::ROLE_POWERS_SECONDS), 2 * $idle, 'The powers last longer than the test runs.');
        $quiet = $this->systemAdmin();
        $kept = $this->systemAdmin();
        $this->callOperation('GET', '/api/v1/people', headers: [...$quiet['headers'], ...self::MARKED])->assertStatus(200);

        $this->travel(intdiv($idle * 3, 5))->seconds();
        $this->callOperation('GET', '/api/v1/people', headers: [...$quiet['headers'], ...self::MARKED])->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people', headers: $kept['headers'])->assertStatus(200);
        $this->travel(intdiv($idle * 3, 5))->seconds();

        $this->callOperation('GET', '/api/v1/people', headers: [...$quiet['headers'], ...self::MARKED])
            ->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->callOperation('GET', '/api/v1/people', headers: [...$kept['headers'], ...self::MARKED])->assertStatus(200);
    }

    public function test_with_marked_calls_alone_the_session_ends_at_its_idle_limit_and_its_renewal_value_is_refused(): void
    {
        $idle = $this->settings->integer(SignInSettings::IDLE_SECONDS);
        $this->assertLessThan($this->settings->integer(SignInSettings::GREATEST_AGE_SECONDS), 2 * $idle, 'The session lasts longer than the test runs.');
        $quiet = $this->callers->signedIn();
        $kept = $this->callers->signedIn();

        $this->travel(intdiv($idle * 3, 5))->seconds();
        $this->callOperation('GET', '/api/v1/tokens/current', headers: [...$quiet['headers'], ...self::MARKED])->assertStatus(200);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $kept['headers'])->assertStatus(200);
        $this->travel(intdiv($idle * 3, 5))->seconds();

        $this->callOperation('GET', '/api/v1/tokens/current', headers: [...$quiet['headers'], ...self::MARKED])
            ->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->tokenAddress($this->renewForm($quiet))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->callOperation('GET', '/api/v1/tokens/current', headers: [...$kept['headers'], ...self::MARKED])->assertStatus(200);
        $this->tokenAddress($this->renewForm($kept))->assertStatus(200);
    }

    public function test_a_browser_s_a_personal_and_a_link_s_token_and_a_key_alone_are_each_answered_alike_marked_and_not(): void
    {
        $signedIn = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken();
        $subject = $this->people->person();
        $link = $this->linkToken($subject->public_id);
        $key = $this->app->make(IntegrationKeyService::class)->make('Sample key', [Permission::SystemJobView, Permission::SystemScheduledJobView], null, null, $this->systemAdmin()['person']->publicId());
        $calls = [
            'browser' => ['/api/v1/people/'.$signedIn['person']->public_id, $signedIn['headers'], $signedIn['session']],
            'personal' => ['/api/v1/tokens/current', $personal['headers'], $personal['session']],
            'link' => ['/api/v1/linkSubjects/'.$subject->public_id, $link['headers'], $link['session']],
            'key' => ['/api/v1/schedulableJobs', ['MH-Integration-Key' => $key->text->text()], null],
        ];

        foreach ($calls as $credential => [$path, $headers, $session]) {
            $plain = $this->callOperation('GET', $path, headers: $headers);
            $used = $session === null ? null : $this->lastUsed($session);
            $this->travel(5)->seconds();
            $marked = $this->callOperation('GET', $path, headers: [...$headers, ...self::MARKED]);

            $this->assertSame(200, $plain->getStatusCode(), $credential.' is answered.');
            $this->assertSame([$plain->getStatusCode(), $plain->json(), $plain->headers->get('Cache-Control')], [$marked->getStatusCode(), $marked->json(), $marked->headers->get('Cache-Control')], $credential.' is answered alike.');
            $this->assertSame($used, $session === null ? null : $this->lastUsed($session), $credential.'\'s marked call is no use.');
        }
    }

    /**
     * When a session was last used, as a moment in seconds.
     *
     * @param  SignInSession  $session  The session.
     */
    private function lastUsed(SignInSession $session): int
    {
        return $this->sessions->lastUsedAt($this->stored($session))->getTimestamp();
    }

    /**
     * The form that renews a signed-in caller's token at the token address.
     *
     * @param  array{client: Client, secret: string, refreshToken: string}  $signedIn  The caller.
     * @return array<string, string>
     */
    private function renewForm(array $signedIn): array
    {
        return [
            'grant_type' => 'refresh_token',
            'client_id' => $signedIn['client']->public_id,
            'client_secret' => $signedIn['secret'],
            'refresh_token' => $signedIn['refreshToken'],
        ];
    }

    /**
     * A pay link's token for a person's record, exchanged through the operation, with the session it made.
     * A person stands in for the record, as in the links' own tests.
     *
     * @param  string  $personId  The person's public id.
     * @return array{headers: array<string, string>, session: SignInSession}
     */
    private function linkToken(string $personId): array
    {
        $people = $this->app->make(PersonRecords::class);
        $this->app->instance(LinkSubjects::class, new LinkSubjects);
        $this->app->instance(SinglePurposeLinkTypes::class, new SinglePurposeLinkTypes);
        $this->app->forgetInstance(SinglePurposeLinkService::class);
        $this->app->forgetInstance(SinglePurposeLinks::class);
        $this->app->make(LinkSubjects::class)->add(SinglePurposeLinkSubject::RecoveryCase, static function (string $id) use ($people): ?LinkSubject {
            $person = $people->find($id);

            return $person === null ? null : new LinkSubject($person, $person);
        });
        $this->app->make(SinglePurposeLinkTypes::class)->own(SinglePurposeLinkType::PayOverdue, static fn (string $id): bool => true);
        LinkSampleOperations::register();
        $secret = $this->app->make(SinglePurposeLinks::class)->issue(SinglePurposeLinkType::PayOverdue, $personId);
        if ($secret instanceof Refusal) {
            $this->fail('The link was refused: '.$secret->devMessage);
        }
        $exchanged = $this->exchange($secret)->assertStatus(201);

        return ['headers' => ['Authorization' => 'Bearer '.$exchanged->json('token')], 'session' => $this->latestLinkSession()];
    }

    /**
     * Exchange a link's secret through the operation.
     *
     * @param  string  $secret  The secret.
     * @return TestResponse<Response>
     */
    private function exchange(string $secret): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/linkSessions', ['secret' => $secret]);
    }

    /**
     * The link's session made last.
     */
    private function latestLinkSession(): SignInSession
    {
        return (new SignInSession)->newQuery()->where('type', SignInSessionType::Link->value)->orderByDesc('id')->firstOrFail();
    }
}
