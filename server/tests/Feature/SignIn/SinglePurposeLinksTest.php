<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\People\PersonRecords;
use App\Contracts\People\Suspensions;
use App\Contracts\Permissions\ScopeSubjects;
use App\Contracts\SignIn\SignInSessions;
use App\Contracts\SignIn\SinglePurposeLinks;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialKind;
use App\Enums\SignIn\SignInSessionKind;
use App\Enums\SignIn\SinglePurposeLinkKind;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\Api\Caller;
use App\Support\PublicIdGenerator;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use App\Support\Seams\SinglePurposeLinkKinds;
use App\Support\SignIn\LinkSubject;
use App\Support\SignIn\LinkSubjects;
use App\Support\SignIn\SinglePurposeLinkSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\MemoryLogger;
use Tests\Support\SignIn\LinkSampleOperations;
use Tests\Support\TableText;

/**
 * Single-purpose links (docs/design.md SEC-32, API-19, API-24, R56): a link is issued for one record
 * and exchanged, through `exchangeSinglePurposeLink`, for a token of its kind's scope that reaches that
 * record and nothing else of anyone's; any secret that does not work is one answer, counted as a wrong
 * guess; a link for an address with no person stands for that address; and its secret is kept nowhere.
 *
 * The records links are for belong to later parts, so a person stands in for each here: a case's link
 * goes to the person, an address's to an address that is no person's.
 */
final class SinglePurposeLinksTest extends SignInTestCase
{
    /** The address a link for an address goes to. */
    private const string ADDRESS = 'someone@example.org';

    /** Whether the records of the links stand. */
    private bool $standing = true;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $people = $this->app->make(PersonRecords::class);
        $subjects = $this->app->make(LinkSubjects::class);
        $kinds = $this->app->make(SinglePurposeLinkKinds::class);
        foreach ([SinglePurposeLinkSubject::RecoveryCase, SinglePurposeLinkSubject::SubscriptionRequest] as $subject) {
            $subjects->add($subject, static function (string $id) use ($people): ?LinkSubject {
                $person = $people->find($id);

                return $person === null ? null : new LinkSubject($person, $person);
            });
        }
        $subjects->add(SinglePurposeLinkSubject::MessageAddress, static function (string $id) use ($people): ?LinkSubject {
            $person = $people->find($id);

            return $person === null ? null : new LinkSubject($person, null, self::ADDRESS);
        });
        foreach ([SinglePurposeLinkKind::PayOverdue, SinglePurposeLinkKind::ConfirmSubscription, SinglePurposeLinkKind::ManageSubscriptions] as $kind) {
            $kinds->own($kind, fn (string $id): bool => $this->standing);
        }
        LinkSampleOperations::register();
    }

    public function test_a_link_is_exchanged_for_a_token_of_its_scope_answered_as_declared_and_not_stored(): void
    {
        $person = $this->people->person();
        $secret = $this->issue(SinglePurposeLinkKind::PayOverdue, $person);

        $response = $this->exchange($secret);

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['token', 'expiresAt', 'kind', 'recordId'], array_keys((array) $response->json()));
        $response->assertJsonPath('kind', 'payOverdue')->assertJsonPath('recordId', $person->public_id);
        $session = $this->linkSession();
        $this->assertSame($person->id, $session->person_id);
        $this->assertNull($session->address);
        $this->assertSame(SignInSessionKind::Link, $session->kind);
        $this->assertSame($session->expires_at?->getTimestamp(), CarbonImmutable::parse((string) $response->json('expiresAt'))->getTimestamp());
        $this->assertEqualsWithDelta(now()->addSeconds($this->settings->integer(SinglePurposeLinkSettings::TOKEN_SECONDS))->getTimestamp(), $session->expires_at?->getTimestamp(), 2);
        $this->assertSame(1, DB::table('link_exchanges')->where('sign_in_session_id', $session->id)->count());
        $this->assertSame(['payOverdue', $person->public_id], [$this->linkBy($secret)->kind, $this->linkBy($secret)->subject]);

        $token = ['Authorization' => 'Bearer '.$response->json('token')];
        $this->callOperation('GET', '/api/v1/linkSubjects/'.$person->public_id, headers: $token)
            ->assertStatus(200)->assertJsonPath('id', $person->public_id);
    }

    public function test_a_links_token_calls_only_the_operations_of_its_scope_and_only_for_its_subject(): void
    {
        $person = $this->people->person();
        $other = $this->people->person();
        $token = $this->tokenFor(SinglePurposeLinkKind::PayOverdue, $person);

        $this->callOperation('GET', '/api/v1/linkSubjects/'.$other->public_id, headers: $token)
            ->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $token)
            ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/signInSessions', headers: $token)
            ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');

        $confirming = $this->tokenFor(SinglePurposeLinkKind::ConfirmSubscription, $person);
        $this->callOperation('GET', '/api/v1/linkSubjects/'.$person->public_id, headers: $confirming)
            ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }

    public function test_the_token_s_subject_is_the_record_its_link_was_issued_for_and_no_other_token_has_one(): void
    {
        $person = $this->people->person();
        $this->tokenFor(SinglePurposeLinkKind::PayOverdue, $person);
        $session = $this->linkSession();
        $subjects = $this->app->make(ScopeSubjects::class);

        $subject = $subjects->subjectOf(new Caller(CredentialKind::Link, $person->publicId(), $session->publicId(), [TokenScope::PayLink]));
        $this->assertInstanceOf(Person::class, $subject);
        $this->assertTrue($subject->is($person));
        $this->assertNull($subjects->subjectOf($this->callers->caller($person)));
        $this->assertNull($subjects->subjectOf(Caller::nobody()));
    }

    public function test_a_link_for_an_address_stands_for_the_address_and_is_held_to_its_scope(): void
    {
        $record = $this->people->person();
        $token = $this->tokenFor(SinglePurposeLinkKind::ManageSubscriptions, $record);
        $session = $this->linkSession();

        $this->assertNull($session->person_id);
        $this->assertSame(self::ADDRESS, $session->address);
        $link = $this->app->make(SinglePurposeLinkService::class)->linkOf($session);
        $this->assertSame([null, self::ADDRESS], [$link?->person_id, $link?->address]);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $token)
            ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/people/'.$record->public_id.'/signInSessions', headers: $token)
            ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/linkSubjects/'.$record->public_id, headers: $this->tokenFor(SinglePurposeLinkKind::ConfirmSubscription, $record))
            ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }

    public function test_a_link_for_an_address_reaches_its_subject_and_nothing_else(): void
    {
        $record = $this->people->person();
        $other = $this->people->person();
        $token = $this->tokenFor(SinglePurposeLinkKind::ManageSubscriptions, $record);

        $this->callOperation('GET', '/api/v1/linkSubjects/'.$record->public_id, headers: $token)
            ->assertStatus(200)->assertJsonPath('id', $record->public_id);
        $this->callOperation('GET', '/api/v1/linkSubjects/'.$other->public_id, headers: $token)
            ->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_a_link_for_an_address_writes_an_audit_entry_that_names_the_link_and_no_person(): void
    {
        $token = $this->tokenFor(SinglePurposeLinkKind::ManageSubscriptions, $this->people->person());
        $session = $this->linkSession();

        $this->callOperation('DELETE', '/api/v1/linkSessions/current', headers: $token)->assertStatus(204);

        $entry = DB::table('audit_entries')->where('record_kind', 'signInSession')->where('record_public_id', $session->public_id)->where('action', 'updated')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['link', 'link', null, $session->public_id], [$entry->actor_kind, $entry->credential_kind, $entry->actor_person_id, $entry->sign_in_session_id]);
        $this->assertNotNull($this->stored($session)->ended_at);
        $this->callOperation('DELETE', '/api/v1/linkSessions/current', headers: $token)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
    }

    public function test_a_link_for_a_person_writes_an_audit_entry_that_names_the_person_and_the_link_s_session(): void
    {
        $person = $this->people->person();
        $token = $this->tokenFor(SinglePurposeLinkKind::PayOverdue, $person);
        $session = $this->linkSession();

        $this->callOperation('DELETE', '/api/v1/linkSessions/current', headers: $token)->assertStatus(204);

        $entry = DB::table('audit_entries')->where('record_kind', 'signInSession')->where('record_public_id', $session->public_id)->where('action', 'updated')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['person', 'link', $person->public_id, $session->public_id], [$entry->actor_kind, $entry->credential_kind, $entry->actor_person_id, $entry->sign_in_session_id]);
    }

    public function test_a_used_once_only_link_is_refused_and_one_that_works_again_is_not(): void
    {
        $person = $this->people->person();
        $once = $this->issue(SinglePurposeLinkKind::ConfirmSubscription, $person);
        $again = $this->issue(SinglePurposeLinkKind::PayOverdue, $person);

        $this->exchange($once)->assertStatus(201);
        $this->exchange($once)->assertStatus(401)->assertJsonPath('error.code', 'linkRefused');
        $this->exchange($again)->assertStatus(201);
        $this->exchange($again)->assertStatus(201);

        $this->settings->set(SinglePurposeLinkSettings::worksOnce(SinglePurposeLinkKind::PayOverdue), true);
        $this->exchange($again)->assertStatus(401)->assertJsonPath('error.code', 'linkRefused');
        $this->assertSame([1, 2], [$this->exchangesOf($once), $this->exchangesOf($again)]);
    }

    public function test_a_link_whose_record_no_longer_stands_or_that_ran_out_is_refused_in_the_same_words(): void
    {
        $person = $this->people->person();
        $secret = $this->issue(SinglePurposeLinkKind::PayOverdue, $person);
        $sessionsBefore = DB::table('sign_in_sessions')->where('kind', 'link')->count();
        $unknown = $this->exchange('NoLinkHasThisSecretAtAll0123456789abcdefghi');

        $this->standing = false;
        $gone = $this->exchange($secret);
        $this->standing = true;
        $this->travel($this->settings->integer(SinglePurposeLinkSettings::lifetime(SinglePurposeLinkKind::PayOverdue)) + 1)->seconds();
        $ranOut = $this->exchange($secret);

        foreach ([$unknown, $gone, $ranOut] as $refused) {
            $refused->assertStatus(401)->assertJsonPath('error.code', 'linkRefused');
            $this->assertSame($unknown->json('error'), $refused->json('error'));
        }
        $this->assertSame(0, $this->exchangesOf($secret));
        $this->assertSame($sessionsBefore, DB::table('sign_in_sessions')->where('kind', 'link')->count());
    }

    public function test_a_link_to_a_person_suspended_since_is_refused(): void
    {
        $person = $this->people->person();
        $secret = $this->issue(SinglePurposeLinkKind::PayOverdue, $person);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Suspensions::class)->suspend($person, 'A test.', $this->people->person()));

        $this->exchange($secret)->assertStatus(401)->assertJsonPath('error.code', 'linkRefused');
    }

    public function test_secrets_that_do_not_work_are_counted_against_the_address_and_limited(): void
    {
        $this->settings->set(RateLimitSettings::BAD_CREDENTIAL_PER_MINUTE, 2);
        $this->travelTo(now()->startOfHour()->addMinutes(10));
        $secret = $this->issue(SinglePurposeLinkKind::PayOverdue, $this->people->person());

        $this->exchange('AWrongGuessAtALinkSecret0000000000000000001')->assertStatus(401)->assertJsonPath('error.code', 'linkRefused');
        $this->exchange('AWrongGuessAtALinkSecret0000000000000000002')->assertStatus(401)->assertJsonPath('error.code', 'linkRefused');
        $this->exchange('AWrongGuessAtALinkSecret0000000000000000003')->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->exchange($secret)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertSame(0, $this->exchangesOf($secret));

        $this->travel(61)->seconds();
        $this->exchange($secret)->assertStatus(201);
    }

    public function test_an_undeclared_input_field_is_refused(): void
    {
        $secret = $this->issue(SinglePurposeLinkKind::PayOverdue, $this->people->person());

        $this->callOperation('POST', '/api/v1/linkExchanges', ['secret' => $secret, 'personId' => $this->people->person()->public_id])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['personId']]]);
        $this->callOperation('POST', '/api/v1/linkExchanges', [])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['secret']]]);
        $this->assertSame(0, $this->exchangesOf($secret));
    }

    public function test_a_links_session_is_in_no_list_of_sign_in_sessions_and_lives_only_to_its_limits(): void
    {
        $signedIn = $this->callers->signedIn();
        $person = $signedIn['person'];
        $this->tokenFor(SinglePurposeLinkKind::PayOverdue, $person);
        $link = $this->linkSession();

        $sessions = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/signInSessions', headers: $signedIn['headers'])->assertStatus(200);
        $this->assertSame([$signedIn['session']->public_id], array_column((array) $sessions->json('items'), 'id'));
        $tokens = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/personalTokens', headers: $signedIn['headers'])->assertStatus(200);
        $this->assertSame([], $tokens->json('items'));
        $this->callOperation('DELETE', '/api/v1/people/'.$person->public_id.'/signInSessions/'.$link->public_id, headers: $signedIn['headers'])
            ->assertStatus(404);

        $sessions = $this->app->make(SignInSessions::class);
        $this->assertTrue($sessions->isLive($this->stored($link)));
        $this->travel($this->settings->integer(SinglePurposeLinkSettings::IDLE_SECONDS) + 1)->seconds();
        $this->assertFalse($sessions->isLive($this->stored($link)), 'A link\'s session ends when it sits idle.');
    }

    public function test_the_secret_and_the_token_are_in_no_log_no_record_no_audit_entry_and_no_job(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->forgetInstance(SinglePurposeLinkService::class);
        $this->app->forgetInstance(SinglePurposeLinks::class);
        $person = $this->people->person();

        $secret = $this->issue(SinglePurposeLinkKind::PayOverdue, $person);
        $token = (string) $this->exchange($secret)->assertStatus(201)->json('token');

        $this->assertTrue($log->has('info', 'Single-purpose link issued'));
        $this->assertTrue($log->has('info', 'Single-purpose link exchanged'));
        $fingerprint = SinglePurposeLinkService::fingerprint($secret);
        $this->assertSame($fingerprint, $this->linkBy($secret)->fingerprint);
        foreach ([$secret, $token] as $kept) {
            $this->assertStringNotContainsString($kept, json_encode($log->entries(), JSON_THROW_ON_ERROR));
            foreach (['single_purpose_links', 'link_exchanges', 'sign_in_sessions', 'audit_entries', 'jobs', 'idempotency_keys'] as $table) {
                $this->assertFalse(TableText::anyHolds([$table], $kept), "Nothing in {$table} holds it.");
            }
        }
        $this->assertFalse(TableText::anyHolds(['audit_entries'], $fingerprint), 'The audit trail does not hold even the fingerprint.');
    }

    public function test_a_link_is_issued_only_for_a_record_its_part_finds_and_that_stands(): void
    {
        $links = $this->app->make(SinglePurposeLinks::class);
        $person = $this->people->person();
        $before = DB::table('single_purpose_links')->count();

        $this->assertSame('unavailable', $this->refusalCode($links->issue(SinglePurposeLinkKind::StopDonation, $person->public_id)), 'No part finds donations yet.');
        $this->assertSame('notFound', $this->refusalCode($links->issue(SinglePurposeLinkKind::PayOverdue, $this->app->make(PublicIdGenerator::class)->next()->value)));
        $this->assertSame('notFound', $this->refusalCode($links->issue(SinglePurposeLinkKind::PayOverdue, 'not an id')));
        $this->standing = false;
        $this->assertSame('notFound', $this->refusalCode($links->issue(SinglePurposeLinkKind::PayOverdue, $person->public_id)));
        $this->assertSame($before, DB::table('single_purpose_links')->count());

        $this->standing = true;
        $secret = $links->issue(SinglePurposeLinkKind::PayOverdue, $person->public_id);
        $this->assertIsString($secret);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $secret, '256 random bits in base64url.');
        $this->assertSame(1, $this->entries('singlePurposeLink', $this->linkBy($secret)->public_id, 'created'));
    }

    public function test_the_answers_to_a_screen_say_when_a_link_was_opened(): void
    {
        $person = $this->people->person();
        $links = $this->app->make(SinglePurposeLinkService::class);
        $this->assertNull($links->lastExchangedAt(SinglePurposeLinkKind::PayOverdue, $person->public_id));
        $this->travelTo(now()->startOfMinute());

        $this->tokenFor(SinglePurposeLinkKind::PayOverdue, $person);

        $this->assertEquals(now()->toImmutable(), $links->lastExchangedAt(SinglePurposeLinkKind::PayOverdue, $person->public_id));
        $this->assertNull($links->lastExchangedAt(SinglePurposeLinkKind::ConfirmSubscription, $person->public_id));
    }

    /**
     * Issue a link for a person's record, as the worker that sends its message would.
     *
     * @param  SinglePurposeLinkKind  $kind  The kind.
     * @param  Person  $record  The record.
     */
    private function issue(SinglePurposeLinkKind $kind, Person $record): string
    {
        $secret = $this->app->make(SinglePurposeLinks::class)->issue($kind, $record->public_id);
        if ($secret instanceof Refusal) {
            $this->fail('The link was refused: '.$secret->devMessage);
        }

        return $secret;
    }

    /**
     * Exchange a secret through the operation.
     *
     * @param  string  $secret  The secret.
     * @return TestResponse<Response>
     */
    private function exchange(string $secret): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/linkExchanges', ['secret' => $secret]);
    }

    /**
     * The headers of a token a new link of a kind for a record was exchanged for.
     *
     * @param  SinglePurposeLinkKind  $kind  The kind.
     * @param  Person  $record  The record.
     * @return array<string, string>
     */
    private function tokenFor(SinglePurposeLinkKind $kind, Person $record): array
    {
        $response = $this->exchange($this->issue($kind, $record))->assertStatus(201);

        return ['Authorization' => 'Bearer '.$response->json('token')];
    }

    /**
     * The link a secret was issued as, by its fingerprint.
     *
     * @param  string  $secret  The secret.
     * @return object{public_id: string, kind: string, subject: string, fingerprint: string, id: int}
     */
    private function linkBy(string $secret): object
    {
        /** @var object{public_id: string, kind: string, subject: string, fingerprint: string, id: int} */
        return DB::table('single_purpose_links')->where('fingerprint', SinglePurposeLinkService::fingerprint($secret))->firstOrFail();
    }

    /**
     * How many times the link a secret was issued as was exchanged.
     *
     * @param  string  $secret  The secret.
     */
    private function exchangesOf(string $secret): int
    {
        return DB::table('link_exchanges')->where('single_purpose_link_id', $this->linkBy($secret)->id)->count();
    }

    /**
     * The newest link's session.
     */
    private function linkSession(): SignInSession
    {
        return (new SignInSession)->newQuery()->where('kind', SignInSessionKind::Link->value)->orderByDesc('id')->firstOrFail();
    }

    /**
     * The code of a refusal; fails the test for anything else.
     *
     * @param  string|Refusal  $answer  The answer.
     */
    private function refusalCode(string|Refusal $answer): string
    {
        if (! $answer instanceof Refusal) {
            $this->fail('A link was issued.');
        }

        return $answer->code->value;
    }
}
