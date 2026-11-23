<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessReason;
use App\Models\Access\AccessRecord;
use App\Models\Areas\Area;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Services\Access\AccessDecision;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Access\AccessQuestion;
use App\Support\People\DetailsChange;
use Carbon\CarbonImmutable;
use Database\Fixtures\AreaFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * The access check (docs/design.md ACC-1, ACC-2, ACC-3, ACC-8, ACC-13, MEM-6, PAY-23, SEC-10): each
 * state a person can be in is answered with its two lines word for word, in all six fields, always 200;
 * the display name is shown, cut to fit, and never the legal name; nobody's credential is one answer,
 * whichever way it is nobody's, a text of the shape a printed code had among them; every check is one
 * record, a second scan included; and one check makes a fixed number of statements however many people
 * are on record.
 */
final class CheckAccessTest extends AccessTestCase
{
    /**
     * The statements one check of a member's code makes, once its key has called in the last ten
     * seconds: the API layer's, whether the key was made for hardware among them, the badge's one read of
     * its enrollment and the claim of its moment, the class pass's one read by its fingerprint, the access
     * card's one read by its digest,
     * the person's read, their standing's reads (the terms given back with the paid-through day moved
     * back and the terms voided and given back whole among them, and the changes of plan, whose grace counts
     * by the day, the admins' extensions of grace read with the spans), what their plans grant from that
     * standing (the plan each membership is on that day, read as the changes of plan and the plans, the
     * areas the plans grant and their hours), the key's row, the record, its audit entry and the values of
     * it kept apart.
     */
    private const int STATEMENTS_OF_ONE_CHECK = 49;

    public function test_each_state_is_answered_with_its_two_lines_word_for_word_and_recorded(): void
    {
        $reader = $this->reader();
        /** @var list<array{0: ?Person, 1: bool, 2: string, 3: string, 4: string}> $rows */
        $rows = [
            [$this->states->inGoodStanding('Sample Member One'), true, '', 'Sample Member One', 'Go ahead'],
            [$this->states->inGrace('Sample Member Two'), true, '', 'Sample Member Two', 'Payment overdue'],
            [null, false, 'credentialUnknown', 'Code not known', 'Ask for a new one'],
            [$this->states->suspended('Sample Member Three'), false, 'suspended', 'Access suspended', 'Ask an admin'],
            [$this->states->nonmember('Sample Member Four'), false, 'noMembership', 'No membership', 'Join to use this'],
            [$this->states->pending('Sample Member Five'), false, 'membershipPending', 'Not a member yet', 'Finish joining'],
            [$this->states->lapsed('Sample Member Six'), false, 'membershipLapsed', 'Dues not paid', 'Pay to use this'],
        ];

        foreach ($rows as [$person, $allowed, $reason, $line1, $line2]) {
            $before = $this->lastRecord();
            $code = $person === null ? $this->newCode() : $this->codeOf($person);

            $response = $this->check($code, $reader);

            $response->assertStatus(200);
            $this->assertSame(['allowed' => $allowed, 'reason' => $reason, 'line1' => $line1, 'line2' => $line2, 'sessionId' => '', 'seconds' => 0, 'missingAgreements' => []], ApiTestCase::withoutTags($response->json()));
            $records = $this->recordsAfter($before);
            $this->assertCount(1, $records);
            $this->assertSame([$person?->id, $person === null ? null : AccessCredentialType::Badge, $allowed, $reason === '' ? null : AccessReason::from($reason)], [
                $records[0]->person_id, $records[0]->credential_type, $records[0]->allowed, $records[0]->reason,
            ]);
            if (! $allowed && $person !== null) {
                $words = preg_split('/\s+/', $person->display_name) ?: [];
                foreach ([$words[0], $words[count($words) - 1]] as $word) {
                    $this->assertStringNotContainsString($word, (string) $response->getContent(), 'A refusal holds nothing of the name.');
                }
            }
        }
    }

    public function test_a_long_name_and_a_name_of_one_word_are_cut_to_fit_a_line(): void
    {
        $reader = $this->reader();
        $long = $this->states->inGoodStanding('Samplewithaveryverylongfirstname Middle Lastname');
        $one = $this->states->inGrace('Singlewordnamethatgoesonandon');

        $this->check($this->codeOf($long), $reader)->assertStatus(200)->assertJsonPath('line1', 'Samplewithaveryvery…')->assertJsonPath('line2', 'Go ahead');
        $this->check($this->codeOf($one), $reader)->assertStatus(200)->assertJsonPath('line1', 'Singlewordnamethatg…')->assertJsonPath('line2', 'Payment overdue');
        $this->assertSame(20, mb_strlen('Samplewithaveryvery…'));
    }

    public function test_an_allowed_answer_shows_the_display_name_and_nothing_of_the_legal_name(): void
    {
        $reader = $this->reader();
        $person = $this->states->inGoodStanding('Legalfirst Legallast');
        $this->app->make(PersonRecords::class)->changeDetails($person, new DetailsChange(displayName: 'Shown Name'));

        $response = $this->check($this->codeOf($person), $reader)->assertStatus(200);

        $this->assertSame(['Shown Name', 'Go ahead'], [$response->json('line1'), $response->json('line2')]);
        $this->assertStringNotContainsString('Legal', (string) $response->getContent());
    }

    public function test_a_second_scan_is_answered_as_the_first_and_recorded_again(): void
    {
        $reader = $this->reader();
        $person = $this->states->inGoodStanding();
        $before = $this->lastRecord();

        $first = $this->check($this->codeOf($person), $reader)->assertStatus(200)->json();
        $second = $this->check($this->codeOf($person), $reader)->assertStatus(200)->json();

        $this->assertSame($first, $second);
        $this->assertCount(2, $this->recordsAfter($before));
    }

    public function test_the_record_names_the_key_that_asked_and_none_where_a_signed_in_admin_asked(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers']);
        $person = $this->states->inGoodStanding();
        $key = $this->app->make(IntegrationKeyService::class)->find($made['id']);
        $this->assertInstanceOf(IntegrationKey::class, $key);

        $before = $this->lastRecord();
        $this->check($this->codeOf($person), $made['headers'])->assertStatus(200)->assertJsonPath('allowed', true);
        $this->check($this->codeOf($person), $admin['headers'])->assertStatus(200)->assertJsonPath('allowed', true);

        $records = $this->recordsAfter($before);
        $this->assertSame([$key->id, null], [$records[0]->integration_key_id, $records[1]->integration_key_id]);
        $entries = DB::table('audit_entries')->where('record_type', 'accessRecord')->whereIn('record_public_id', [$records[0]->public_id, $records[1]->public_id])->orderBy('sequence')->get();
        $this->assertCount(2, $entries, 'Each record is written through the audit path.');
        $this->assertSame($admin['person']->public_id, $entries->last()?->actor_person_id);
    }

    public function test_nobodys_credential_is_one_answer_one_record_one_log_line_and_the_same_work(): void
    {
        $reader = $this->reader();
        $this->check($this->newCode(), $reader)->assertStatus(200)->assertJsonPath('reason', 'credentialUnknown');

        $answers = [];
        $statements = [];
        $records = [];
        $logs = [];
        foreach (['not a code at all', $this->newCode(), $this->formerPrintedCode()] as $credential) {
            $before = $this->lastRecord();
            $logged = count($this->log->entries());
            $statements[] = $this->statementsOf(function () use ($credential, $reader, &$answers): void {
                $answers[] = $this->check($credential, $reader)->assertStatus(200)->getContent();
            });
            $written = $this->recordsAfter($before);
            $this->assertCount(1, $written);
            $records[] = array_diff_key($written[0]->getAttributes(), array_flip(['id', 'public_id', 'checked_at', 'created_at', 'updated_at']));
            $logs[] = array_values(array_filter(array_slice($this->log->entries(), $logged), static fn (array $entry): bool => $entry['message'] === 'Access checked'));
        }

        $this->assertSame('{"allowed":false,"reason":"credentialUnknown","line1":"Code not known","line2":"Ask for a new one","sessionId":"","seconds":0,"missingAgreements":[]}', $answers[0]);
        $this->assertSame([$answers[0], $answers[0]], [$answers[1], $answers[2]], 'Equal bodies.');
        $this->assertSame([$records[0], $records[0]], [$records[1], $records[2]], 'Equal records, but for their ids and moments.');
        $this->assertNull($records[0]['person_id']);
        $this->assertNull($records[0]['credential_type']);
        $this->assertSame([$statements[0], $statements[0]], [$statements[1], $statements[2]], 'The same number of statements.');
        $this->assertCount(1, $logs[0]);
        $this->assertSame([$logs[0], $logs[0]], [$logs[1], $logs[2]], 'Equal log lines.');
        $this->assertArrayNotHasKey('personId', $logs[0][0]['context']);
    }

    public function test_one_check_makes_a_fixed_number_of_statements_with_one_person_on_record_and_with_many(): void
    {
        // The clock stands still: a key's last call is stamped at most once in ten seconds, so a slow run
        // that took that long to make the people between the two counts would save the second its stamp.
        $this->freezeTime();
        $reader = $this->reader();
        // The reader is placed nowhere, so the agreements every area at the top lists are asked: one more of the test's own.
        $top = $this->app->make(AreaFixture::class)->area();
        $this->signedAgreements->requireOn((new Area)->newQuery()->where('public_id', $top->id)->firstOrFail(), $this->signedAgreements->agreement());
        $member = $this->states->inGoodStanding();
        $this->check($this->codeOf($member), $reader)->assertStatus(200);

        $code = $this->codeOf($member);
        $alone = $this->statementsOf(fn (): mixed => $this->check($code, $reader)->assertStatus(200)->assertJsonPath('allowed', true));
        for ($i = 0; $i < 25; $i++) {
            $this->codeOf($this->states->inGoodStanding());
            $this->codeOf($this->states->lapsed());
        }
        $code = $this->codeOf($member);
        $many = $this->statementsOf(fn (): mixed => $this->check($code, $reader)->assertStatus(200)->assertJsonPath('allowed', true));

        $this->assertSame([self::STATEMENTS_OF_ONE_CHECK, self::STATEMENTS_OF_ONE_CHECK], [$alone, $many]);
    }

    public function test_the_decider_asked_about_a_past_moment_answers_from_that_days_standing(): void
    {
        $person = $this->states->lapsed();
        // An area of the test's own that lists no agreement, so only the standing differs.
        $area = $this->app->make(AreaFixture::class)->area();
        $place = (new Area)->newQuery()->where('public_id', $area->id)->firstOrFail();
        $decision = $this->app->make(AccessDecision::class);
        $now = CarbonImmutable::now();

        $then = $decision->decide(new AccessQuestion($person, $now->subDays(45), true, place: $place, chain: $place->chain()));
        $today = $decision->decide(new AccessQuestion($person, $now, true, place: $place, chain: $place->chain()));

        $this->assertTrue($then->allowed, 'Forty-five days ago the membership was paid up.');
        $this->assertSame([AccessReason::MembershipLapsed], $today->reasons);
    }

    public function test_a_text_of_the_shape_a_printed_code_had_is_nobodys_as_any_unknown_text_is(): void
    {
        $reader = $this->reader();
        $before = $this->lastRecord();

        $answer = $this->check($this->formerPrintedCode(), $reader)->assertStatus(200);

        $this->assertSame(['allowed' => false, 'reason' => 'credentialUnknown', 'line1' => 'Code not known', 'line2' => 'Ask for a new one', 'sessionId' => '', 'seconds' => 0, 'missingAgreements' => []], ApiTestCase::withoutTags($answer->json()));
        $records = $this->recordsAfter($before);
        $this->assertCount(1, $records);
        $this->assertSame([null, null, false, AccessReason::CredentialUnknown], [$records[0]->person_id, $records[0]->credential_type, $records[0]->allowed, $records[0]->reason]);
    }

    public function test_a_merge_moves_a_persons_records_to_the_person_kept(): void
    {
        $reader = $this->reader();
        $merged = $this->states->inGoodStanding();
        $kept = $this->states->inGoodStanding();
        $this->check($this->codeOf($merged), $reader)->assertStatus(200);
        $record = $this->stored(AccessRecord::class)->where('person_id', $merged->id)->sole();

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame($kept->id, $this->stored(AccessRecord::class)->whereKey($record->id)->value('person_id'));
        $this->assertSame(0, $this->stored(AccessRecord::class)->where('person_id', $merged->id)->count());
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'accessRecord')->where('record_public_id', $record->public_id)->where('action', 'updated')->count());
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
        // The listener stays for the rest of the test, so what it saw is set aside for a later count.
        $seen->exchangeArray([]);

        return $made;
    }
}
