<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Models\Access\AccessRecord;
use App\Models\Areas\Area as Place;
use App\Models\Badges\BadgeEnrollment;
use App\Models\People\Person;
use App\Services\Badges\BadgeEnrollments;
use App\Support\RateLimits\RateLimitSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Badges\PhoneKey;

/**
 * Asking the access check without acting (docs/design.md ACC-14, ACC-8, ACC-13, ACC-9, SEC-10): an ask by a
 * code and an ask about a person at the same place answer what a start there answers, for each standing,
 * allowed with and without the grace notice, and for a code not known, run out, a place out of service, a
 * tool in use and a key in a demonstration, with no session in the answer. An ask writes its one record,
 * marked as an ask, and its log line, at a fixed number of statements, and nothing else: no session, no
 * claim of a code, no hook. A code asked about still opens at the reader. A code not known is a failure of
 * the key. The person's own session is asked about as free. Who is in the building, a person's scans and
 * the access record's list read the asks as their own rules say. Both forms at once, neither, a person or a
 * place with start, a place named by hardware, and a person the caller may not see are each refused: a
 * person is answered only to a caller who sees both their account and their age, the classes an answer
 * tells. A new phone's notice is left to the start that follows an ask, and so is the hook.
 */
final class AskAccessTest extends ToolSessionsTestCase
{
    /**
     * The statements one ask about a person at an area makes, once its key has called in the last ten
     * seconds: the API layer's, the area's read and whether the caller's holding reaches it, the person's
     * read, whether the caller may see each class of their fields (the key's maker's holdings read for each),
     * whether the key was made for hardware, the area's chain, the person's standing and what their plans
     * grant, the agreements the area lists and the person's signatures of them, the place's age lines and certifications, the record, its audit entry and the values
     * of it kept apart. A start's are held by the check's own test, unchanged.
     */
    private const int STATEMENTS_OF_ONE_ASK = 121;

    public function test_an_ask_by_a_code_and_about_a_person_answers_what_a_start_there_answers_for_each_standing(): void
    {
        $asker = $this->asker();
        $answered = [];
        foreach ([
            $this->states->inGoodStanding(), $this->states->inGrace(), $this->states->suspended(),
            $this->states->nonmember(), $this->states->pending(), $this->states->lapsed(),
        ] as $person) {
            $toolId = $this->tool();
            $reader = $this->readerAt($toolId);

            $byCode = $this->askByCode($this->codeOf($person), $reader['headers'])->assertStatus(200);
            $byPerson = $this->askAbout($person, $asker, ['toolId' => $toolId])->assertStatus(200);
            $started = $this->scan($person, $reader);

            $this->assertSame(self::decided($started), self::decided($byCode), 'By a code at the reader.');
            $this->assertSame(self::decided($started), self::decided($byPerson), 'About the person at the tool.');
            $this->assertSame(['', 0, '', 0], [$byCode->json('sessionId'), $byCode->json('seconds'), $byPerson->json('sessionId'), $byPerson->json('seconds')]);
            $answered[] = [$started->json('reason'), $started->json('line2')];
        }

        $this->assertSame([['', 'Go ahead'], ['', 'Payment overdue'], ['suspended', 'Ask an admin'], ['noMembership', 'Join to use this'], ['membershipPending', 'Finish joining'], ['membershipLapsed', 'Pay to use this']], $answered);
    }

    public function test_an_ask_answers_what_a_start_answers_for_a_code_not_known_run_out_a_place_out_of_service_a_tool_in_use_and_a_demonstration(): void
    {
        $asker = $this->asker();
        $toolId = $this->tool();
        $reader = $this->readerAt($toolId);

        $unknown = $this->newCode();
        $this->assertSame(self::decided($this->check($this->newCode(), $reader['headers'])), self::decided($this->askByCode($unknown, $reader['headers'])));
        $this->assertSame('credentialUnknown', $this->askByCode($unknown, $reader['headers'])->json('reason'));

        $runOut = $this->states->inGoodStanding();
        $asked = $this->askByCode($this->oldCodeOf($runOut, 16), $reader['headers']);
        $this->assertSame(self::decided($this->check($this->oldCodeOf($runOut, 16), $reader['headers'])), self::decided($asked));
        $this->assertSame('badgeExpired', $asked->json('reason'));

        $holder = $this->states->inGoodStanding();
        $other = $this->states->inGoodStanding();
        $this->scan($holder, $reader)->assertJsonPath('allowed', true);
        $inUse = $this->askAbout($other, $asker, ['toolId' => $toolId]);
        $this->assertSame(self::decided($this->scan($other, $this->readerAt($toolId))), self::decided($inUse));
        $this->assertSame(self::decided($inUse), self::decided($this->askByCode($this->codeOf($other), $reader['headers'])));
        $this->assertSame('inUse', $inUse->json('reason'));

        $marked = $this->tool();
        $atMarked = $this->readerAt($marked);
        $this->callOperationFromRead('POST', '/api/v1/tools/'.$marked.'/takeOutOfService', ['reason' => 'Lens cleaning'], $this->manager['headers'])->assertStatus(200);
        $person = $this->states->inGoodStanding();
        $outOfService = $this->askAbout($person, $asker, ['toolId' => $marked]);
        $this->assertSame(self::decided($this->scan($person, $atMarked)), self::decided($outOfService));
        $this->assertSame(self::decided($outOfService), self::decided($this->askByCode($this->codeOf($person), $atMarked['headers'])));
        $this->assertSame('outOfService', $outOfService->json('reason'));

        $shown = $this->setUpReader($this->manager['headers']);
        $endsAt = CarbonImmutable::now('UTC')->addMinutes(20)->format('Y-m-d\TH:i:s\Z');
        $this->callOperationFromRead('POST', '/api/v1/hardware/'.$shown['id'].'/startDemonstration', ['name' => 'frontDoor', 'endsAt' => $endsAt], $this->manager['headers'])->assertStatus(200);
        $inDemonstration = $this->askByCode($this->codeOf($person), $shown['headers']);
        $this->assertSame(self::decided($this->check($this->codeOf($person), $shown['headers'])), self::decided($inDemonstration));
        $this->assertSame('keyInDemonstration', $inDemonstration->json('reason'));
    }

    public function test_an_ask_writes_its_one_record_and_log_line_and_opens_no_session_and_announces_nothing(): void
    {
        $asker = $this->asker();
        $toolId = $this->tool();
        $reader = $this->readerAt($toolId);
        $person = $this->states->inGoodStanding();
        $sessions = $this->sessionCount();
        $before = $this->lastRecord();
        $logged = count($this->log->entries());

        $this->askByCode($this->codeOf($person), $reader['headers'])->assertJsonPath('allowed', true);
        $this->askAbout($person, $asker, ['toolId' => $toolId])->assertJsonPath('allowed', true);

        $records = $this->recordsAfter($before);
        $this->assertSame([[AccessAction::Ask, $person->id, AccessCredentialType::Badge, true], [AccessAction::Ask, $person->id, null, true]], array_map(
            static fn (AccessRecord $record): array => [$record->action, $record->person_id, $record->credential_type, $record->allowed],
            $records,
        ));
        $this->assertSame($this->toolOf($toolId)->id, $records[1]->tool_id, 'The place the ask named is kept.');
        $this->assertSame($sessions, $this->sessionCount(), 'No session is opened.');
        $this->assertSame([], $this->announcedAt($toolId), 'Nothing is announced.');
        $lines = array_values(array_filter(array_slice($this->log->entries(), $logged), static fn (array $entry): bool => $entry['message'] === 'Access checked'));
        $this->assertSame(['ask', 'ask'], array_map(static fn (array $line): mixed => $line['context']['action'] ?? null, $lines));

        $logged = count($this->log->entries());
        $this->scan($person, $reader)->assertJsonPath('allowed', true);
        $lines = array_values(array_filter(array_slice($this->log->entries(), $logged), static fn (array $entry): bool => $entry['message'] === 'Access checked'));
        $this->assertSame(['start'], array_map(static fn (array $line): mixed => $line['context']['action'] ?? null, $lines), 'A start says so too.');
        $this->assertSame([HookName::SessionStarted->value], $this->announcedAt($toolId), 'The start that follows is announced.');
    }

    public function test_a_new_phones_notice_stays_owed_after_an_ask_and_is_given_by_the_start_that_follows(): void
    {
        $key = $this->reader();
        $code = $this->oldCodeOf($this->states->inGoodStanding(), 1);

        $this->askByCode($code, $key)->assertJsonPath('allowed', true)->assertJsonPath('line2', 'Go ahead');

        $this->check($code, $key)->assertJsonPath('allowed', true)->assertJsonPath('line2', 'New phone enrolled');
    }

    public function test_a_badge_code_asked_about_still_opens_at_the_reader_once(): void
    {
        $reader = $this->readerAt($this->tool());
        $code = $this->codeOf($this->states->inGoodStanding());

        $this->askByCode($code, $reader['headers'])->assertJsonPath('allowed', true);
        $this->askByCode($code, $reader['headers'])->assertJsonPath('allowed', true);

        $this->check($code, $reader['headers'])->assertJsonPath('allowed', true);
        $this->check($code, $reader['headers'])->assertJsonPath('reason', 'badgeReplayed');
    }

    public function test_a_code_not_known_asked_about_is_a_failure_of_the_key(): void
    {
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::AccessCheck), 1);
        $key = $this->reader();

        $this->askByCode($this->newCode(), $key)->assertStatus(200)->assertJsonPath('reason', 'credentialUnknown');

        $this->askByCode($this->codeOf($this->states->inGoodStanding()), $key)->assertStatus(429);
    }

    public function test_another_persons_session_is_in_use_and_the_persons_own_is_asked_about_as_free_and_left_as_it_was(): void
    {
        $asker = $this->asker();
        $toolId = $this->tool(['sessionMode' => 'onAndOff']);
        $reader = $this->readerAt($toolId);
        $holder = $this->states->inGoodStanding();
        $sessionId = (string) $this->scan($holder, $reader)->json('sessionId');
        $session = $this->storedSession($sessionId);

        $this->askAbout($holder, $asker, ['toolId' => $toolId])->assertJsonPath('allowed', true);
        $this->askByCode($this->codeOf($holder), $reader['headers'])->assertJsonPath('allowed', true)->assertJsonPath('sessionId', '');
        $this->askAbout($this->states->inGoodStanding(), $asker, ['toolId' => $toolId])->assertJsonPath('reason', 'inUse');

        $after = $this->storedSession($sessionId);
        $this->assertSame([null, $session->ends_by->format('c')], [$after->ended_at, $after->ends_by->format('c')], 'The session runs on as it was.');
    }

    public function test_who_is_in_the_building_a_persons_scans_and_the_list_read_the_asks_by_their_own_rules(): void
    {
        $asker = $this->asker();
        $areaId = $this->area();
        $person = $this->states->inGoodStanding();
        $reader = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage, Area::Members->value => Level::View], [Permission::AccessPresenceView]);

        $this->askAbout($person, $asker, ['areaId' => $areaId])->assertJsonPath('allowed', true);
        $record = $this->recordsAfter($this->lastRecord() - 1)[0];

        $presences = $this->callOperation('GET', '/api/v1/presences?areaId='.$areaId, headers: $reader['headers'])->assertStatus(200);
        $this->assertSame([], $presences->json('items'), 'An ask is never presence.');
        $activity = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/activity?types=scan', headers: $reader['headers'])->assertStatus(200);
        $this->assertSame([], $activity->json('items'), 'An ask is no scan.');
        $listed = $this->callOperation('GET', '/api/v1/accessRecords?personId='.$person->public_id, headers: $reader['headers'])->assertStatus(200);
        $this->assertSame([[$record->public_id, 'ask', $areaId]], array_map(static fn (array $item): array => [$item['id'], $item['action'], $item['area']['id'] ?? null], (array) $listed->json('items')));
        $this->callOperation('GET', '/api/v1/accessRecords?action=start&personId='.$person->public_id, headers: $reader['headers'])->assertStatus(200)->assertJsonPath('items', []);
        $this->callOperation('GET', '/api/v1/accessRecords?action=ask&personId='.$person->public_id, headers: $reader['headers'])->assertStatus(200)->assertJsonCount(1, 'items');
    }

    public function test_one_ask_makes_a_fixed_number_of_statements_with_one_person_on_record_and_with_many(): void
    {
        $asker = $this->asker();
        $areaId = $this->area();
        $this->signedAgreements->requireOn((new Place)->newQuery()->where('public_id', $areaId)->firstOrFail(), $this->signedAgreements->agreement());
        $member = $this->states->inGoodStanding();
        $this->askAbout($member, $asker, ['areaId' => $areaId])->assertStatus(200);

        $alone = $this->statementsOf(fn (): mixed => $this->askAbout($member, $asker, ['areaId' => $areaId])->assertJsonPath('allowed', true));
        for ($i = 0; $i < 25; $i++) {
            $this->states->inGoodStanding();
            $this->states->lapsed();
        }
        $many = $this->statementsOf(fn (): mixed => $this->askAbout($member, $asker, ['areaId' => $areaId])->assertJsonPath('allowed', true));

        $this->assertSame([self::STATEMENTS_OF_ONE_ASK, self::STATEMENTS_OF_ONE_ASK], [$alone, $many]);
    }

    public function test_both_forms_neither_a_person_or_a_place_with_start_and_a_place_named_by_hardware_are_refused(): void
    {
        $asker = $this->asker();
        $toolId = $this->tool();
        $areaId = $this->area();
        $reader = $this->readerAt($toolId);
        $person = $this->states->inGoodStanding();
        $code = $this->codeOf($person);
        $before = $this->lastRecord();
        $send = fn (array $body, array $as): TestResponse => $this->callOperation('POST', '/api/v1/access/check', $body, $as);

        $send(['credential' => $code, 'personId' => $person->public_id, 'action' => 'ask', 'toolId' => $toolId], $asker)->assertStatus(400);
        $send(['action' => 'ask', 'toolId' => $toolId], $asker)->assertStatus(400);
        $send(['personId' => $person->public_id, 'action' => 'ask'], $asker)->assertStatus(400);
        $send(['personId' => $person->public_id, 'action' => 'ask', 'toolId' => $toolId, 'areaId' => $areaId], $asker)->assertStatus(400);
        $send(['personId' => $person->public_id, 'action' => 'start', 'toolId' => $toolId], $asker)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $send(['credential' => $code, 'action' => 'start', 'toolId' => $toolId], $asker)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $send(['credential' => $code, 'action' => 'ask', 'toolId' => $toolId], $reader['headers'])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $send(['credential' => $code, 'action' => 'ask', 'areaId' => $areaId], $reader['headers'])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');

        $this->assertSame([], $this->recordsAfter($before), 'Nothing refused is recorded.');
        $this->check($code, $reader['headers'])->assertJsonPath('allowed', true);
    }

    public function test_a_person_is_answered_only_to_a_caller_who_sees_both_their_account_and_their_age(): void
    {
        $toolId = $this->tool();
        $person = $this->states->inGoodStanding();
        $accountOnly = $this->asker([Permission::AccessAccessCheck, Permission::AccessToolSessionEnd, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);
        $nobody = $this->callOperation('POST', '/api/v1/access/check', ['personId' => $this->ids->next()->value, 'action' => 'ask', 'toolId' => $toolId], $accountOnly)->assertStatus(422);
        $before = $this->lastRecord();

        $unseen = $this->askAbout($person, $accountOnly, ['toolId' => $toolId])->assertStatus(422);
        $byDevice = $this->askAbout($person, $this->readerAt($toolId)['headers'], ['toolId' => $toolId])->assertStatus(422);
        $byCheckOnly = $this->askAbout($person, $this->reader(), ['toolId' => $toolId])->assertStatus(422);

        $this->assertSame(self::refusal($nobody), self::refusal($unseen), 'A person whose age the caller may not see is answered as nobody.');
        $this->assertSame(['unknownReference', 'unknownReference', 'unknownReference'], [$unseen->json('error.code'), $byDevice->json('error.code'), $byCheckOnly->json('error.code')]);
        $this->assertSame([], $this->recordsAfter($before), 'Nothing is recorded for a person not seen.');
        $this->askAbout($person, $this->asker(), ['toolId' => $toolId])->assertStatus(200)->assertJsonPath('allowed', true);
    }

    public function test_a_person_or_a_place_the_caller_may_not_reach_is_answered_as_an_id_that_names_nothing(): void
    {
        $toolId = $this->tool();
        $person = $this->states->inGoodStanding();
        $blind = $this->reader();
        $before = $this->lastRecord();

        $unseen = $this->askAbout($person, $blind, ['toolId' => $toolId])->assertStatus(422);
        $nobody = $this->callOperation('POST', '/api/v1/access/check', ['personId' => $this->ids->next()->value, 'action' => 'ask', 'toolId' => $toolId], $blind)->assertStatus(422);
        $noTool = $this->askAbout($person, $this->asker(), ['toolId' => $this->ids->next()->value])->assertStatus(422);

        $this->assertSame(self::refusal($nobody), self::refusal($unseen), 'A person the caller may not see is answered as nobody.');
        $this->assertSame('unknownReference', $unseen->json('error.code'));
        $this->assertSame(['toolId'], array_keys((array) $noTool->json('error.fields')));
        $this->assertSame([], $this->recordsAfter($before));

        $retired = $this->tool();
        $this->callOperationFromRead('DELETE', '/api/v1/tools/'.$retired, headers: $this->manager['headers'])->assertSuccessful();
        $this->askAbout($person, $this->asker(), ['toolId' => $retired])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
    }

    /**
     * A key made for no hardware that holds the check and sees people's accounts and ages, as a booking
     * tool's is: it reads personal data, so it is made with an end.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function asker(array $permissions = [Permission::AccessAccessCheck, Permission::AccessToolSessionEnd, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersDateOfBirthView]): array
    {
        $maker = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage, Area::Members->value => Level::Manage], [Permission::ReportsReportRunExportPersonalData]);
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Sample booking tool '.$this->ids->next()->value,
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
            'expiresAt' => CarbonImmutable::now('UTC')->addDays(30)->format('Y-m-d\\TH:i:s\\Z'),
        ], $maker['headers'])->assertStatus(201);

        return ['MH-Integration-Key' => (string) $made->json('key')];
    }

    /**
     * The names of the hooks announced about a tool, the oldest first.
     *
     * @param  string  $toolId  The tool's public id.
     * @return list<string>
     */
    private function announcedAt(string $toolId): array
    {
        return array_values(array_map(strval(...), DB::table('hook_outbox')->where('ids->toolId', $toolId)->orderBy('id')->pluck('name')->all()));
    }

    /**
     * Ask by a code.
     *
     * @param  string  $code  What was scanned.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  array<string, string>  $place  The tool or the area named, if any.
     * @return TestResponse<Response>
     */
    private function askByCode(string $code, array $as, array $place = []): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/access/check', ['credential' => $code, 'action' => 'ask', ...$place], $as);
    }

    /**
     * Ask about a person at a place.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  array<string, string>  $place  The tool or the area named.
     * @return TestResponse<Response>
     */
    private function askAbout(Person $person, array $as, array $place): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/access/check', ['personId' => $person->public_id, 'action' => 'ask', ...$place], $as);
    }

    /**
     * Make an area through the operation.
     *
     * @return string Its id.
     */
    private function area(): string
    {
        return (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value], $this->manager['headers'])->assertStatus(201)->json('id');
    }

    /**
     * A badge's code of a person made some seconds ago, by a phone newly enrolled for them.
     *
     * @param  Person  $person  Whose it is.
     * @param  int  $secondsAgo  How long ago it was made.
     */
    private function oldCodeOf(Person $person, int $secondsAgo): string
    {
        $key = PhoneKey::make();
        $enrollment = $this->app->make(BadgeEnrollments::class)->enroll($person, $key->publicKey(), 'Sample phone');
        $this->assertInstanceOf(BadgeEnrollment::class, $enrollment);

        return $key->code($person->public_id, $enrollment->public_id, CarbonImmutable::now()->getTimestamp() - $secondsAgo);
    }

    /**
     * What an answer decided: every field but the session's.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @return array<string, mixed>
     */
    private static function decided(TestResponse $response): array
    {
        $response->assertStatus(200);

        return array_diff_key(ApiTestCase::withoutTags((array) $response->json()), ['sessionId' => true, 'seconds' => true]);
    }

    /**
     * What a refusal says, without the request's own id.
     *
     * @param  TestResponse<Response>  $response  The refusal.
     * @return array<string, mixed>
     */
    private static function refusal(TestResponse $response): array
    {
        $error = (array) $response->json('error');
        unset($error['requestId']);

        return ['status' => $response->getStatusCode(), 'error' => $error];
    }

    /**
     * How many statements some work sends to the database.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        /** @var \ArrayObject<int, string> $seen */
        $seen = new \ArrayObject;
        DB::listen(static function (QueryExecuted $query) use ($seen): void {
            $seen->append($query->sql);
        });
        $work();
        $made = $seen->count();
        $seen->exchangeArray([]);

        return $made;
    }
}
