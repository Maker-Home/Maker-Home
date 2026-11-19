<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\People\PersonRecords;
use App\Contracts\People\Suspensions;
use App\Contracts\Permissions\ScopeSubjects;
use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Contracts\SignIn\SignInSessions;
use App\Contracts\SignIn\SinglePurposeLinks;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\SignIn\SignInSessionType;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Services\RateLimits\SourceLimiter;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\ActedBy;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\PublicIdGenerator;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use App\Support\Seams\SinglePurposeLinkTypes;
use App\Support\SignIn\LinkSubject;
use App\Support\SignIn\LinkSubjects;
use App\Support\SignIn\SignInSettings;
use App\Support\SignIn\SinglePurposeLinkSettings;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Laravel\Passport\PersonalAccessTokenFactory;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\MemoryLogger;
use Tests\Support\SignIn\LinkSampleOperations;
use Tests\Support\TableText;

/**
 * Single-purpose links (docs/design.md SEC-32, API-19, API-24, R56): a link is issued for one record
 * and exchanged, through `exchangeSinglePurposeLink`, for a token of its type's scope that reaches that
 * record and nothing else of anyone's, the receiver's own records included; a link works, at the exchange
 * and at every call of its token, only while its record stands and still goes to whom it was sent; once
 * means one act, not one opening; any secret that does not work is one answer, counted as a wrong guess;
 * a link for an address with no person stands for that address; its token is ended by `endLinkSession`
 * or by the earliest of its ends; and its secret is kept nowhere.
 *
 * The records links are for belong to later parts, so a person stands in for each here: a case's link
 * goes to the person, or to the person the test names as its receiver, and an address's to an address
 * that is no person's.
 */
final class SinglePurposeLinksTest extends SignInTestCase
{
    /** The address a link for an address goes to. */
    private const string ADDRESS = 'someone@example.org';

    /** Whether the records of the links stand. */
    private bool $standing = true;

    /** @var array<string, Person> Whom a record's link goes to, where that is not the record's own person, by the record's id. */
    private array $receivers = [];

    /** The address the records of a link for an address go to now. */
    private string $address = self::ADDRESS;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $people = $this->app->make(PersonRecords::class);
        // The parts that own these types register their own; a person stands in for each record here.
        $this->app->instance(LinkSubjects::class, new LinkSubjects);
        $this->app->instance(SinglePurposeLinkTypes::class, new SinglePurposeLinkTypes);
        $this->app->forgetInstance(SinglePurposeLinkService::class);
        $this->app->forgetInstance(SinglePurposeLinks::class);
        $subjects = $this->app->make(LinkSubjects::class);
        $types = $this->app->make(SinglePurposeLinkTypes::class);
        foreach ([SinglePurposeLinkSubject::RecoveryCase, SinglePurposeLinkSubject::SubscriptionRequest] as $subject) {
            $subjects->add($subject, function (string $id) use ($people): ?LinkSubject {
                $person = $people->find($id);

                return $person === null ? null : new LinkSubject($person, $this->receivers[$id] ?? $person);
            });
        }
        $subjects->add(SinglePurposeLinkSubject::MessageAddress, function (string $id) use ($people): ?LinkSubject {
            $person = $people->find($id);

            return $person === null ? null : new LinkSubject($person, null, $this->address);
        });
        foreach ([SinglePurposeLinkType::PayOverdue, SinglePurposeLinkType::ConfirmSubscription, SinglePurposeLinkType::ManageSubscriptions] as $type) {
            $types->own($type, fn (string $id): bool => $this->standing);
        }
        LinkSampleOperations::register();
    }

    public function test_a_link_is_exchanged_for_a_token_of_its_scope_answered_as_declared_and_not_stored(): void
    {
        $person = $this->people->person();
        $secret = $this->issue(SinglePurposeLinkType::PayOverdue, $person);

        $response = $this->exchange($secret);

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['token', 'expiresAt', 'type', 'recordId'], array_keys((array) $response->json()));
        $response->assertJsonPath('type', 'payOverdue')->assertJsonPath('recordId', $person->public_id);
        $session = $this->linkSession();
        $this->assertSame($person->id, $session->person_id);
        $this->assertNull($session->address);
        $this->assertSame(SignInSessionType::Link, $session->type);
        $this->assertSame($session->expires_at?->getTimestamp(), CarbonImmutable::parse((string) $response->json('expiresAt'))->getTimestamp());
        $this->assertEqualsWithDelta(now()->addSeconds($this->settings->integer(SinglePurposeLinkSettings::TOKEN_SECONDS))->getTimestamp(), $session->expires_at?->getTimestamp(), 2);
        $this->assertSame(1, DB::table('link_exchanges')->where('sign_in_session_id', $session->id)->count());
        $this->assertSame(['payOverdue', $person->public_id], [$this->linkBy($secret)->type, $this->linkBy($secret)->subject]);

        $token = ['Authorization' => 'Bearer '.$response->json('token')];
        $this->callOperation('GET', '/api/v1/linkSubjects/'.$person->public_id, headers: $token)
            ->assertStatus(200)->assertJsonPath('id', $person->public_id);
    }

    public function test_a_links_token_calls_only_the_operations_of_its_scope_and_only_for_its_subject(): void
    {
        $person = $this->people->person();
        $other = $this->people->person();
        $token = $this->tokenFor(SinglePurposeLinkType::PayOverdue, $person);

        $this->callOperation('GET', '/api/v1/linkSubjects/'.$other->public_id, headers: $token)
            ->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $token)
            ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/signInSessions', headers: $token)
            ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');

        $confirming = $this->tokenFor(SinglePurposeLinkType::ConfirmSubscription, $person);
        $this->callOperation('GET', '/api/v1/linkSubjects/'.$person->public_id, headers: $confirming)
            ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }

    public function test_the_token_s_subject_is_the_record_its_link_was_issued_for_and_no_other_token_has_one(): void
    {
        $record = $this->people->person();
        $receiver = $this->people->person();
        $this->receivers[$record->public_id] = $receiver;
        $this->tokenFor(SinglePurposeLinkType::PayOverdue, $record);
        $session = $this->linkSession();
        $subjects = $this->app->make(ScopeSubjects::class);

        $this->assertSame($receiver->id, $session->person_id, 'The session is the receiver\'s.');
        $subject = $subjects->subjectOf(new Caller(CredentialType::Link, $receiver->publicId(), $session->publicId(), [TokenScope::PayLink]));
        $this->assertInstanceOf(Person::class, $subject);
        $this->assertTrue($subject->is($record), 'The subject is the record, not the person the link went to.');
        $this->assertNull($subjects->subjectOf($this->callers->caller($receiver)));
        $this->assertNull($subjects->subjectOf(Caller::nobody()));
    }

    public function test_a_links_token_reaches_its_record_and_not_the_receivers_own_records(): void
    {
        $record = $this->people->person();
        $receiver = $this->people->person();
        $this->receivers[$record->public_id] = $receiver;

        $token = $this->tokenFor(SinglePurposeLinkType::PayOverdue, $record);

        $this->callOperation('GET', '/api/v1/linkSubjects/'.$record->public_id, headers: $token)
            ->assertStatus(200)->assertJsonPath('id', $record->public_id);
        $this->callOperation('GET', '/api/v1/linkSubjects/'.$receiver->public_id, headers: $token)
            ->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_a_link_for_an_address_stands_for_the_address_and_is_held_to_its_scope(): void
    {
        $record = $this->people->person();
        $token = $this->tokenFor(SinglePurposeLinkType::ManageSubscriptions, $record);
        $session = $this->linkSession();

        $this->assertNull($session->person_id);
        $this->assertSame(self::ADDRESS, $session->address);
        $link = $this->app->make(SinglePurposeLinkService::class)->linkOf($session);
        $this->assertSame([null, self::ADDRESS], [$link?->person_id, $link?->address]);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $token)
            ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/people/'.$record->public_id.'/signInSessions', headers: $token)
            ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/linkSubjects/'.$record->public_id, headers: $this->tokenFor(SinglePurposeLinkType::ConfirmSubscription, $record))
            ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }

    public function test_a_link_for_an_address_reaches_its_subject_and_nothing_else(): void
    {
        $record = $this->people->person();
        $other = $this->people->person();
        $token = $this->tokenFor(SinglePurposeLinkType::ManageSubscriptions, $record);

        $this->callOperation('GET', '/api/v1/linkSubjects/'.$record->public_id, headers: $token)
            ->assertStatus(200)->assertJsonPath('id', $record->public_id);
        $this->callOperation('GET', '/api/v1/linkSubjects/'.$other->public_id, headers: $token)
            ->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_a_link_for_an_address_writes_an_audit_entry_that_names_the_link_and_no_person(): void
    {
        $token = $this->tokenFor(SinglePurposeLinkType::ManageSubscriptions, $this->people->person());
        $session = $this->linkSession();

        $this->callOperation('DELETE', '/api/v1/linkSessions/current', headers: $token)->assertStatus(204);

        $entry = DB::table('audit_entries')->where('record_type', 'signInSession')->where('record_public_id', $session->public_id)->where('action', 'updated')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['link', 'link', null, $session->public_id], [$entry->actor_type, $entry->credential_type, $entry->actor_person_id, $entry->sign_in_session_id]);
        $this->assertNotNull($this->stored($session)->ended_at);
        $this->callOperation('DELETE', '/api/v1/linkSessions/current', headers: $token)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
    }

    public function test_a_link_for_a_person_writes_an_audit_entry_that_names_the_person_and_the_link_s_session(): void
    {
        $person = $this->people->person();
        $token = $this->tokenFor(SinglePurposeLinkType::PayOverdue, $person);
        $session = $this->linkSession();

        $this->callOperation('DELETE', '/api/v1/linkSessions/current', headers: $token)->assertStatus(204);

        $entry = DB::table('audit_entries')->where('record_type', 'signInSession')->where('record_public_id', $session->public_id)->where('action', 'updated')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['person', 'link', $person->public_id, $session->public_id], [$entry->actor_type, $entry->credential_type, $entry->actor_person_id, $entry->sign_in_session_id]);
    }

    public function test_ending_a_links_token_is_for_a_links_token_alone_takes_no_input_and_is_not_stored(): void
    {
        $person = $this->people->person();
        $secret = $this->issue(SinglePurposeLinkType::PayOverdue, $person);
        $token = ['Authorization' => 'Bearer '.$this->exchange($secret)->assertStatus(201)->json('token')];
        $later = ['Authorization' => 'Bearer '.$this->exchange($secret)->assertStatus(201)->json('token')];

        $this->callOperation('DELETE', '/api/v1/linkSessions/current', ['everywhere' => true], $token)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['everywhere']]]);
        $this->callOperation('DELETE', '/api/v1/linkSessions/current', headers: $this->callers->signedIn($person)['headers'])
            ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('DELETE', '/api/v1/linkSessions/current')->assertStatus(401)->assertJsonPath('error.code', 'noCredential');

        $ended = $this->callOperation('DELETE', '/api/v1/linkSessions/current', headers: $token)->assertStatus(204);

        $this->assertSame('no-store', $ended->headers->get('Cache-Control'));
        $this->callOperation('GET', '/api/v1/linkSubjects/'.$person->public_id, headers: $token)->assertStatus(401);
        $this->callOperation('GET', '/api/v1/linkSubjects/'.$person->public_id, headers: $later)->assertStatus(200);
    }

    public function test_a_link_that_works_once_is_opened_any_number_of_times_and_stops_when_its_act_is_done(): void
    {
        $person = $this->people->person();
        $secret = $this->issue(SinglePurposeLinkType::ConfirmSubscription, $person);

        $scanner = $this->exchange($secret)->assertStatus(201);
        $own = $this->exchange($secret)->assertStatus(201);
        $scanned = ['Authorization' => 'Bearer '.$scanner->json('token')];
        $pressed = ['Authorization' => 'Bearer '.$own->json('token')];
        $this->callOperation('GET', '/api/v1/linkSubjects/'.$person->public_id, headers: $pressed)
            ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');

        // The act is done: its owner answers that the request no longer stands, in the act's own transaction.
        $this->standing = false;

        foreach ([$pressed, $scanned] as $token) {
            $this->callOperation('GET', '/api/v1/linkSubjects/'.$person->public_id, headers: $token)
                ->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        }
        $this->exchange($secret)->assertStatus(401)->assertJsonPath('error.code', 'linkRefused');
        $this->assertSame(2, $this->exchangesOf($secret), 'Each opening is recorded.');
    }

    public function test_a_token_of_a_scope_the_server_does_not_know_is_refused_as_no_credential_on_a_live_link_session(): void
    {
        $person = $this->people->person();
        $this->tokenFor(SinglePurposeLinkType::PayOverdue, $person);
        $known = Passport::$scopes;
        // A token signed while the server still knew a scope it no longer has.
        Passport::tokensCan([...$known, 'retiredScope' => 'retiredScope']);
        try {
            $retired = $this->linkSession()->createToken('retired', ['retiredScope'])->accessToken;
        } finally {
            Passport::$scopes = $known;
        }

        $this->callOperation('GET', '/api/v1/linkSubjects/'.$person->public_id, headers: ['Authorization' => 'Bearer '.$retired])
            ->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
    }

    public function test_a_token_stops_the_moment_its_record_stops_standing(): void
    {
        $person = $this->people->person();
        $token = $this->tokenFor(SinglePurposeLinkType::PayOverdue, $person);
        $this->callOperation('GET', '/api/v1/linkSubjects/'.$person->public_id, headers: $token)->assertStatus(200);

        $this->standing = false;

        $this->callOperation('GET', '/api/v1/linkSubjects/'.$person->public_id, headers: $token)
            ->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->assertFalse($this->app->make(SignInSessions::class)->isLive($this->stored($this->linkSession())));
    }

    public function test_a_link_whose_record_changed_hands_since_it_was_sent_is_refused_and_its_token_stops(): void
    {
        $record = $this->people->person();
        $this->receivers[$record->public_id] = $this->people->person();
        $secret = $this->issue(SinglePurposeLinkType::PayOverdue, $record);
        $token = $this->tokenFor(SinglePurposeLinkType::PayOverdue, $record);
        $this->callOperation('GET', '/api/v1/linkSubjects/'.$record->public_id, headers: $token)->assertStatus(200);

        // The case's payer changes: a link mailed to the former payer goes to nobody it was sent to.
        $this->receivers[$record->public_id] = $this->people->person();

        $this->exchange($secret)->assertStatus(401)->assertJsonPath('error.code', 'linkRefused');
        $this->callOperation('GET', '/api/v1/linkSubjects/'.$record->public_id, headers: $token)
            ->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->assertSame(0, $this->exchangesOf($secret));

        $address = $this->people->person();
        $forAddress = $this->issue(SinglePurposeLinkType::ManageSubscriptions, $address);
        $this->address = 'someone.else@example.org';
        $this->exchange($forAddress)->assertStatus(401)->assertJsonPath('error.code', 'linkRefused');
        $this->address = self::ADDRESS;
        $this->exchange($forAddress)->assertStatus(201);
    }

    public function test_a_link_whose_record_no_longer_stands_or_that_ran_out_is_refused_in_the_same_words(): void
    {
        $person = $this->people->person();
        $secret = $this->issue(SinglePurposeLinkType::PayOverdue, $person);
        $sessionsBefore = DB::table('sign_in_sessions')->where('type', 'link')->count();
        $unknown = $this->exchange('NoLinkHasThisSecretAtAll0123456789abcdefghi');

        $this->standing = false;
        $gone = $this->exchange($secret);
        $this->standing = true;
        $this->travel($this->settings->integer(SinglePurposeLinkSettings::lifetime(SinglePurposeLinkType::PayOverdue)) + 1)->seconds();
        $ranOut = $this->exchange($secret);

        foreach ([$unknown, $gone, $ranOut] as $refused) {
            $refused->assertStatus(401)->assertJsonPath('error.code', 'linkRefused');
            $this->assertSame($unknown->json('error'), $refused->json('error'));
        }
        $this->assertSame(0, $this->exchangesOf($secret));
        $this->assertSame($sessionsBefore, DB::table('sign_in_sessions')->where('type', 'link')->count());
    }

    public function test_a_link_to_a_person_suspended_since_is_refused(): void
    {
        $person = $this->people->person();
        $secret = $this->issue(SinglePurposeLinkType::PayOverdue, $person);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Suspensions::class)->suspend($person, 'A test.', ActedBy::person($this->people->person())));

        $this->exchange($secret)->assertStatus(401)->assertJsonPath('error.code', 'linkRefused');
    }

    public function test_secrets_that_do_not_work_are_counted_against_the_address_and_limited(): void
    {
        $this->settings->set(RateLimitSettings::BAD_CREDENTIAL_PER_MINUTE, 2);
        $this->travelTo(now()->startOfHour()->addMinutes(10));
        $secret = $this->issue(SinglePurposeLinkType::PayOverdue, $this->people->person());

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
        $secret = $this->issue(SinglePurposeLinkType::PayOverdue, $this->people->person());

        $this->callOperation('POST', '/api/v1/linkExchanges', ['secret' => $secret, 'personId' => $this->people->person()->public_id])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['personId']]]);
        $this->callOperation('POST', '/api/v1/linkExchanges', [])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['secret']]]);
        $this->assertSame(0, $this->exchangesOf($secret));
    }

    public function test_a_links_session_is_in_no_list_of_sign_in_sessions_and_lives_only_to_its_limits(): void
    {
        $signedIn = $this->callers->signedIn();
        $person = $signedIn['person'];
        $this->tokenFor(SinglePurposeLinkType::PayOverdue, $person);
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

    public function test_a_link_that_ends_before_the_tokens_setting_ends_its_session_with_it(): void
    {
        $person = $this->people->person();
        $secret = $this->issue(SinglePurposeLinkType::PayOverdue, $person);
        $linkEnd = CarbonImmutable::parse($this->linkBy($secret)->expires_at);
        $this->travelTo($linkEnd->subSeconds(600));

        $response = $this->exchange($secret)->assertStatus(201);

        $this->assertSame($linkEnd->getTimestamp(), CarbonImmutable::parse((string) $response->json('expiresAt'))->getTimestamp());
        $token = ['Authorization' => 'Bearer '.$response->json('token')];
        $this->callOperation('GET', '/api/v1/linkSubjects/'.$person->public_id, headers: $token)->assertStatus(200);
        $this->travelTo($linkEnd->addSecond());
        $this->callOperation('GET', '/api/v1/linkSubjects/'.$person->public_id, headers: $token)
            ->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
    }

    public function test_a_token_used_steadily_is_refused_past_its_end(): void
    {
        $person = $this->people->person();
        $this->travelTo(now()->startOfMinute());
        $start = now()->toImmutable();
        $token = $this->tokenFor(SinglePurposeLinkType::PayOverdue, $person);
        $tokenSeconds = $this->settings->integer(SinglePurposeLinkSettings::TOKEN_SECONDS);
        $step = $this->settings->integer(SinglePurposeLinkSettings::IDLE_SECONDS) - 60;

        for ($at = $step; $at < $tokenSeconds; $at += $step) {
            $this->travelTo($start->addSeconds($at));
            $this->callOperation('GET', '/api/v1/linkSubjects/'.$person->public_id, headers: $token)->assertStatus(200);
        }
        $this->travelTo($start->addSeconds($tokenSeconds + 1));

        $this->callOperation('GET', '/api/v1/linkSubjects/'.$person->public_id, headers: $token)
            ->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
    }

    public function test_a_token_ends_at_the_earliest_of_its_setting_its_links_end_and_the_signed_tokens_own_end(): void
    {
        $this->settings->set(SinglePurposeLinkSettings::TOKEN_SECONDS, 7_200);
        $this->settings->set(SignInSettings::PERSONAL_TOKEN_SECONDS, 3_600);
        $this->app->forgetInstance(PersonalAccessTokenFactory::class);
        $person = $this->people->person();
        $this->travelTo(now()->startOfMinute());

        $response = $this->exchange($this->issue(SinglePurposeLinkType::PayOverdue, $person))->assertStatus(201);

        // The token library gives the signed token's life in whole seconds, as its end on the machine's clock
        // less the machine's clock read again a moment later, which the stopped clock cannot reach: when a
        // second turns between the two reads, the life it gives is one second short.
        $end = now()->addSeconds(3_600)->getTimestamp();
        $answered = CarbonImmutable::parse((string) $response->json('expiresAt'))->getTimestamp();
        $this->assertContains($answered, [$end - 1, $end], 'The signed token\'s own end is the earliest.');
        $this->assertSame($answered, $this->stored($this->linkSession())->expires_at?->getTimestamp(), 'The session keeps the end it answered.');
    }

    public function test_every_session_exchanged_from_one_link_is_counted_as_one_source(): void
    {
        $person = $this->people->person();
        $secret = $this->issue(SinglePurposeLinkType::ManageSubscriptions, $person);
        $this->exchange($secret)->assertStatus(201);
        $first = $this->linkSession();
        $this->exchange($secret)->assertStatus(201);
        $second = $this->linkSession();
        $this->assertNotSame($first->public_id, $second->public_id);
        $limiter = $this->app->make(SourceLimiter::class);

        foreach ([$first, $second] as $session) {
            $request = Request::create('/api/v1/anything');
            (new AddressFacts('198.51.100.7'))->keepOn($request);
            (new Caller(CredentialType::Link, null, $session->publicId(), [TokenScope::SubscriptionsLink]))->keepOn($request);
            $this->assertSame(
                [[CountedBy::Token, $this->linkBy($secret)->public_id, $this->settings->integer(RateLimitSettings::perSource(RateLimitClass::SignedInMember))]],
                $limiter->countsFor(RateLimitClass::SignedInMember, $request),
            );
        }
    }

    public function test_no_factor_is_ever_proven_in_a_links_session_that_names_a_person(): void
    {
        $person = $this->people->person();
        $this->tokenFor(SinglePurposeLinkType::PayOverdue, $person);
        $session = $this->stored($this->linkSession());
        $this->assertSame($person->id, $session->person_id);
        $checks = $this->app->make(SecondFactorChecks::class);

        foreach ([
            static fn (): mixed => $checks->checkCode($session, '000000'),
            static fn (): mixed => $checks->checkRecoveryCode($session, 'sample-recovery-code'),
        ] as $check) {
            $this->assertThrows($check, \LogicException::class, 'No factor is ever proven in a session of the type link');
        }
        $this->assertNull($this->stored($session)->secondFactorProvenAt());
    }

    public function test_the_secret_and_the_token_are_in_no_log_no_record_no_audit_entry_and_no_job(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->forgetInstance(SinglePurposeLinkService::class);
        $this->app->forgetInstance(SinglePurposeLinks::class);
        $this->app->forgetInstance(SinglePurposeLinks::class);
        $person = $this->people->person();

        $secret = $this->issue(SinglePurposeLinkType::PayOverdue, $person);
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

        $this->assertSame('unavailable', $this->refusalCode($links->issue(SinglePurposeLinkType::StopDonation, $person->public_id)), 'No part finds donations yet.');
        $this->assertSame('notFound', $this->refusalCode($links->issue(SinglePurposeLinkType::PayOverdue, $this->app->make(PublicIdGenerator::class)->next()->value)));
        $this->assertSame('notFound', $this->refusalCode($links->issue(SinglePurposeLinkType::PayOverdue, 'not an id')));
        $this->standing = false;
        $this->assertSame('notFound', $this->refusalCode($links->issue(SinglePurposeLinkType::PayOverdue, $person->public_id)));
        $this->assertSame($before, DB::table('single_purpose_links')->count());

        $this->standing = true;
        $secret = $links->issue(SinglePurposeLinkType::PayOverdue, $person->public_id);
        $this->assertIsString($secret);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $secret, '256 random bits in base64url.');
        $this->assertSame(1, $this->entries('singlePurposeLink', $this->linkBy($secret)->public_id, 'created'));
    }

    public function test_the_answers_to_a_screen_say_when_a_link_was_opened(): void
    {
        $person = $this->people->person();
        $links = $this->app->make(SinglePurposeLinkService::class);
        $this->assertNull($links->lastExchangedAt(SinglePurposeLinkType::PayOverdue, $person->public_id));
        $this->travelTo(now()->startOfMinute());

        $this->tokenFor(SinglePurposeLinkType::PayOverdue, $person);

        $this->assertEquals(now()->toImmutable(), $links->lastExchangedAt(SinglePurposeLinkType::PayOverdue, $person->public_id));
        $this->assertNull($links->lastExchangedAt(SinglePurposeLinkType::ConfirmSubscription, $person->public_id));
    }

    /**
     * Issue a link for a person's record, as the worker that sends its message would.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     * @param  Person  $record  The record.
     */
    private function issue(SinglePurposeLinkType $type, Person $record): string
    {
        $secret = $this->app->make(SinglePurposeLinks::class)->issue($type, $record->public_id);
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
     * The headers of a token a new link of a type for a record was exchanged for.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     * @param  Person  $record  The record.
     * @return array<string, string>
     */
    private function tokenFor(SinglePurposeLinkType $type, Person $record): array
    {
        $response = $this->exchange($this->issue($type, $record))->assertStatus(201);

        return ['Authorization' => 'Bearer '.$response->json('token')];
    }

    /**
     * The link a secret was issued as, by its fingerprint.
     *
     * @param  string  $secret  The secret.
     * @return object{public_id: string, type: string, subject: string, fingerprint: string, id: int, expires_at: string}
     */
    private function linkBy(string $secret): object
    {
        /** @var object{public_id: string, type: string, subject: string, fingerprint: string, id: int, expires_at: string} */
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
        return (new SignInSession)->newQuery()->where('type', SignInSessionType::Link->value)->orderByDesc('id')->firstOrFail();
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
