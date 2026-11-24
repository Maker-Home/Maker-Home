<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Contracts\People\PersonMerger;
use App\Contracts\Queues\QueueReader;
use App\Enums\Queues\QueueRecordType;
use App\Models\NoShows\NoShowAppeal;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\NoShows\NoShowAppealLinks;
use App\Services\NoShows\NoShowAppealNotices;
use App\Services\NoShows\NoShowAppeals;
use App\Services\NoShows\NoShowAppealsTable;
use App\Services\NoShows\NoShowNotices;
use App\Services\NoShows\NoShowReferenceHolder;
use App\Services\NoShows\NoShowsQueue;
use App\Support\NoShows\NoShowSettings;
use App\Support\People\PersonMerge;
use App\Support\Queues\QueueFact;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * Appeals of no-shows, one test for each behavior (docs/design.md EVT-22): the person appeals once, while
 * the no-show counts and appeals of it are open, and each refusal says why in its own words; the appeal is
 * announced without its words, waits in the queue, and lifts nothing; its status follows the excuse, the
 * block's early end, a decline and a check-in made afterwards; the granted and declined notices go to the
 * person and a guardian once; the registration and the person's history carry the appeal; a repeat with
 * the same key answers the first; a merge moves who declined one; the record passes the census and the
 * database holds its rules; and while its migration is pending nobody appeals and nothing of one is read.
 *
 * Its longer tests take seconds, so they are in the group slow, which the default run leaves out and a
 * landing runs: `mh test phpunit integration --group slow`.
 */
final class NoShowAppealsTest extends NoShowAppealsTestCase
{
    /** How many statements the history of a person's no-shows takes, whatever its length. */
    private const int HISTORY_STATEMENTS = 36;

    /** How many statements reading an appeal takes, whatever the person's history. */
    private const int READ_STATEMENTS = 38;

    public function test_the_person_appeals_once_and_the_appeal_waits_is_announced_without_its_words_and_lifts_nothing(): void
    {
        [$person, $block, $missed] = $this->waitingBlock();
        [, $own] = $this->signedIn(person: $person);

        $made = $this->appeal($missed[1], $own)->assertStatus(201)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('status', 'pending')->assertJsonPath('reason', self::REASON)->assertJsonPath('person.id', $person->public_id)
            ->assertJsonPath('registration.id', $missed[1]->public_id)->assertJsonMissingPath('block');
        $appeal = $this->appealOf($missed[1]);
        $this->assertSame($appeal->public_id, $made->json('id'));

        $hook = DB::table('hook_outbox')->where('name', 'noShow.appealed')->whereRaw("ids->>'noShowAppealId' = ?", [$appeal->public_id])->get()->all();
        $this->assertCount(1, $hook);
        $this->assertStringNotContainsString('car broke down', json_encode($hook, JSON_THROW_ON_ERROR), 'The hook carries ids and never the words.');
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%SendNoShowAppealNotice%')->where('payload', 'like', '%'.$appeal->public_id.'%')->count(), 'An appeal made tells nobody.');
        $this->assertSame('pending', $this->fresh($block)->state->value, 'A waiting appeal lifts nothing.');
        $this->approve($block, $this->decider())->assertStatus(200)->assertJsonPath('status', 'active');
        $this->readAppeal($appeal, $this->reader())->assertStatus(200)->assertJsonPath('status', 'pending')->assertJsonPath('block.status', 'active');

        $this->appeal($missed[1], $own)->assertStatus(409)->assertJsonPath('error.code', 'appealClosed')->assertJsonPath('error.message', 'You can\'t appeal this class again.');
        $this->assertSame(1, $this->stored(NoShowAppeal::class)->where('event_registration_id', $missed[1]->id)->count());
    }

    public function test_each_refusal_says_why_in_its_own_words(): void
    {
        $person = $this->member();
        [, $own] = $this->signedIn(person: $person);
        $attended = $this->registered($this->aClass(3), $person);
        $this->appeal($attended, $own)->assertStatus(422)->assertJsonPath('error.code', 'notANoShow')
            ->assertJsonPath('error.message', 'You can\'t appeal this class, because you weren\'t marked as missing it.');

        [, $missed] = $this->missedOne($person);
        $this->excuse($missed, $this->member(null));
        $this->appeal($missed, $own)->assertStatus(409)->assertJsonPath('error.code', 'appealClosed')
            ->assertJsonPath('error.message', 'You can\'t appeal this class, because it no longer counts against you.');

        [, $late] = $this->missedOne($person);
        $submitted = $this->classOf($late)->attendance_submitted_at;
        $this->assertNotNull($submitted);
        $zone = new \DateTimeZone($this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE));
        $lastDay = CarbonImmutable::instance($submitted)->setTimezone($zone)->startOfDay()->addDays(NoShowSettings::DEFAULT_APPEAL_DAYS);
        $this->travelTo($lastDay->addDay()->subSecond());
        $this->assertIsString($this->callOperation('GET', '/api/v1/eventRegistrations/'.$late->public_id, headers: $own)->assertStatus(200)->json('noShow.appealUntil'));
        $this->travelTo($lastDay->addDay());
        $this->appeal($late, $own)->assertStatus(409)->assertJsonPath('error.code', 'appealClosed')
            ->assertJsonPath('error.message', 'You can\'t appeal after '.$lastDay->format('l, F j').'.');
        $this->assertSame(0, $this->stored(NoShowAppeal::class)->whereIn('event_registration_id', [$attended->id, $missed->id, $late->id])->count());
    }

    #[Group('slow')]
    public function test_the_status_follows_the_excuse_the_end_of_the_block_a_decline_and_a_later_check_in(): void
    {
        [$person, $block, $missed] = $this->waitingBlock();
        [, $own] = $this->signedIn(person: $person);
        $this->appeal($missed[1], $own)->assertStatus(201);
        $appeal = $this->appealOf($missed[1]);
        $reader = $this->reader();

        $this->excuseThrough($missed[1], $this->decider())->assertStatus(200)->assertJsonPath('noShow.appeal', ['id' => $appeal->public_id, 'status' => 'granted']);
        $this->readAppeal($appeal, $reader)->assertJsonPath('status', 'granted')->assertJsonPath('block.status', 'withdrawn');
        $this->clearThrough($missed[1], $this->decider())->assertStatus(200);
        $this->readAppeal($appeal, $reader)->assertJsonPath('status', 'pending');
        $blocks = $this->blocksOf($person);
        $this->declineAppeal($appeal, $this->decider())->assertStatus(200)->assertJsonPath('status', 'declined')->assertJsonPath('declineReason', 'Nothing on record backs it.');
        $this->declineAppeal($appeal, $this->decider())->assertStatus(409)->assertJsonPath('error.code', 'appealClosed')
            ->assertJsonPath('error.message', 'You can\'t decline this appeal, because it was already decided or withdrawn.');
        $this->assertSame($blocks, $this->blocksOf($person), 'A decline touches no block.');
        $this->assertSame('withdrawn', $this->fresh($block)->state->value, 'The excuse withdrew the block that waited.');

        [$other, $otherBlock, $otherMissed] = $this->waitingBlock();
        $this->appeal($otherMissed[1], $this->signedIn(person: $other)[1])->assertStatus(201);
        $this->approve($otherBlock, $this->decider())->assertStatus(200);
        $this->end($otherBlock, $this->decider())->assertStatus(200);
        $this->readAppeal($this->appealOf($otherMissed[1]), $this->reader())->assertJsonPath('status', 'granted');

        [$third, $thirdMissed] = $this->missedOne();
        $this->appeal($thirdMissed, $this->signedIn(person: $third)[1])->assertStatus(201);
        $class = $this->classOf($thirdMissed);
        $this->checkIn($class, $thirdMissed, $this->meetings($class)[0], $this->admin())->assertStatus(201);
        $this->workNoShows();
        $this->readAppeal($this->appealOf($thirdMissed), $this->reader())->assertJsonPath('status', 'withdrawn');
    }

    public function test_the_queue_holds_an_appeal_while_it_waits(): void
    {
        [$person, $missed] = $this->missedOne();
        $queue = $this->app->make(NoShowsQueue::class);
        $this->assertInstanceOf(QueueReader::class, $queue);
        $before = $queue->count();
        $this->appeal($missed, $this->signedIn(person: $person)[1])->assertStatus(201);
        $appeal = $this->appealOf($missed);

        $found = $queue->find($appeal->publicId());
        $this->assertNotNull($found);
        $this->assertSame([QueueRecordType::NoShowAppeal, $person->id], [$found->type, $found->person?->id]);
        $this->assertSame($before + 1, $queue->count());
        $this->assertContains($appeal->public_id, array_map(static fn (QueueFact $fact): string => $fact->recordId->value, $queue->items()));

        $this->declineAppeal($appeal, $this->decider())->assertStatus(200);
        $this->assertNull($queue->find($appeal->publicId()));
        $this->assertSame($before, $queue->count());
    }

    #[Group('slow')]
    public function test_a_grant_and_a_decline_tell_the_person_and_a_guardian_once_and_the_no_show_notice_gives_the_guardian_no_secret(): void
    {
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        $this->signAgreement($guardian);
        $this->signAgreement($child, $guardian);
        $class = $this->events->twoPriceClass($this->ground->area(), $this->category, $this->ground->twoPriceCourse($this->money(0), $this->money(0), $this->money(0)), $this->at(3));
        $missed = $this->registrations->registered($class, $child, [], $guardian)->registrations[0];
        $this->submit($class);

        $recorded = $this->sentFor(NoShowNotices::RECORDED, NoShowNotices::RECORDED.'.'.$missed->public_id);
        $this->assertSame([$child->id, $guardian->id], array_map(static fn (array $sent): ?int => $sent[0], $recorded));
        $this->assertStringContainsString(self::FRONTEND.'/noShowAppeals/open?secret=', $recorded[0][1]['link']);
        $this->assertSame(self::FRONTEND.'/portal', $recorded[1][1]['link'], 'The guardian\'s copy carries the portal, and no secret.');
        $this->assertNotSame('', $recorded[0][1]['appealUntil']);

        $as = $this->signedIn(person: $guardian)[1];
        $this->appeal($missed, $as)->assertStatus(201);
        $appeal = $this->appealOf($missed);
        $this->excuseThrough($missed, $this->decider())->assertStatus(200);
        $this->excuseThrough($missed, $this->decider())->assertStatus(200);
        $this->workAppealNotices();
        $granted = $this->sentFor(NoShowAppealNotices::GRANTED, NoShowAppealNotices::GRANTED.'.'.$appeal->public_id);
        $this->assertSame([$child->id, $guardian->id], array_map(static fn (array $sent): ?int => $sent[0], $granted), 'Told once each.');

        [$person, $other] = $this->missedOne();
        $this->appeal($other, $this->signedIn(person: $person)[1])->assertStatus(201);
        $declined = $this->appealOf($other);
        $decider = $this->decider();
        $this->declineAppeal($declined, $decider, 'decline-'.$declined->public_id)->assertStatus(200);
        $this->declineAppeal($declined, $decider, 'decline-'.$declined->public_id)->assertStatus(200)->assertJsonPath('status', 'declined');
        $this->workAppealNotices();
        $told = $this->sentFor(NoShowAppealNotices::DECLINED, NoShowAppealNotices::DECLINED.'.'.$declined->public_id);
        $this->assertSame([$person->id], array_map(static fn (array $sent): ?int => $sent[0], $told));
        $this->assertStringNotContainsString('Nothing on record', implode(' ', $told[0][1]), 'The person is not told why.');
    }

    public function test_a_repeat_with_the_same_key_answers_the_first_appeal(): void
    {
        [$person, $missed] = $this->missedOne();
        [, $own] = $this->signedIn(person: $person);
        $first = $this->appeal($missed, $own, 'appeal-'.$missed->public_id)->assertStatus(201);
        $this->appeal($missed, $own, 'appeal-'.$missed->public_id)->assertStatus(201)->assertJsonPath('id', $first->json('id'));
        $this->assertSame(1, DB::table('hook_outbox')->where('name', 'noShow.appealed')->whereRaw("ids->>'eventRegistrationId' = ?", [$missed->public_id])->count());
    }

    #[Group('slow')]
    public function test_the_registration_and_the_history_carry_the_appeal_in_a_fixed_number_of_statements(): void
    {
        [$person, , $missed] = $this->waitingBlock();
        [, $own] = $this->signedIn(person: $person);
        $this->appeal($missed[1], $own)->assertStatus(201);
        $appeal = $this->appealOf($missed[1]);
        $history = '/api/v1/people/'.$person->public_id.'/noShows';

        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$missed[1]->public_id, headers: $own)->assertStatus(200)->assertJsonPath('noShow.appeal', ['id' => $appeal->public_id, 'status' => 'pending']);
        $this->callOperation('GET', $history, headers: $this->reader())->assertStatus(200)->assertJsonPath('items.0.noShow.appeal.id', $appeal->public_id);
        $few = [$this->statements('GET', $history, $this->reader()), $this->statements('GET', '/api/v1/noShowAppeals/'.$appeal->public_id, $this->reader())];
        $this->missedOne($person);
        $this->missedOne($person);
        $many = [$this->statements('GET', $history, $this->reader()), $this->statements('GET', '/api/v1/noShowAppeals/'.$appeal->public_id, $this->reader())];

        $this->assertSame($few, $many, 'None grows with the person\'s history.');
        $this->assertSame([self::HISTORY_STATEMENTS, self::READ_STATEMENTS], $few);
    }

    public function test_the_record_passes_the_census_and_the_database_holds_one_appeal_a_registration_and_a_whole_decline(): void
    {
        $this->assertSame([], AuditedModelCensus::findings([NoShowAppeal::class]));
        $this->assertSame([], AuditedModelCensus::tableFindings(['no_show_appeals']));
        [$person, $missed] = $this->missedOne();
        $this->appeal($missed, $this->signedIn(person: $person)[1])->assertStatus(201);
        $admin = $this->member(null);

        foreach ([
            "INSERT INTO no_show_appeals (public_id, event_registration_id, reason, created_at, updated_at) VALUES ('x1', {$missed->id}, 'Again', now(), now())",
            "UPDATE no_show_appeals SET declined_at = now() WHERE event_registration_id = {$missed->id}",
            "UPDATE no_show_appeals SET declined_at = now(), declined_by_person_id = {$admin->id} WHERE event_registration_id = {$missed->id}",
            "UPDATE no_show_appeals SET reason = '' WHERE event_registration_id = {$missed->id}",
        ] as $statement) {
            DB::beginTransaction();
            try {
                DB::connection()->getPdo()->exec($statement);
                $this->fail('The database took: '.$statement);
            } catch (\PDOException) {
                $this->addToAssertionCount(1);
            } finally {
                DB::rollBack();
            }
        }
    }

    public function test_a_merge_moves_who_declined_an_appeal(): void
    {
        [$person, $missed] = $this->missedOne();
        $this->appeal($missed, $this->signedIn(person: $person)[1])->assertStatus(201);
        $admin = $this->people->person();
        $this->declineAppeal($this->appealOf($missed), $this->decider($admin))->assertStatus(200);
        $kept = $this->people->person();
        DB::transaction(function () use ($kept, $admin): void {
            $stored = $this->stored(Person::class)->whereKey($kept->id)->sole();
            $stored->fill(['date_of_birth' => $this->stored(Person::class)->whereKey($admin->id)->sole()->date_of_birth]);
            $stored->save();
        });

        $merged = $this->app->make(PersonMerger::class)->merge($kept, $admin, $admin);

        $this->assertInstanceOf(Person::class, $merged, $merged instanceof Refusal ? $merged->devMessage : '');
        $this->assertSame($kept->id, $this->appealOf($missed)->declined_by_person_id);
    }

    #[Group('slow')]
    public function test_while_the_migration_is_pending_nobody_appeals_and_no_appeal_is_read_queued_linked_or_declined(): void
    {
        [, $missed] = $this->missedOne();
        // Made through the service, so no operation of the window has run before it opens.
        $appeal = DB::transaction(fn (): mixed => $this->app->make(NoShowAppeals::class)->appeal($missed, self::REASON));
        $this->assertInstanceOf(NoShowAppeal::class, $appeal);
        [$second, $other] = $this->missedOne();
        $decider = $this->decider();
        $reader = $this->reader();
        $theirs = $this->signedIn(person: $second)[1];

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('DROP TABLE no_show_appeals');
            });
            $this->app->instance(NoShowAppealsTable::class, new NoShowAppealsTable($this->app->make(ConnectionResolverInterface::class)));

            $this->appeal($other, $theirs)->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
            $this->readAppeal($appeal->public_id, $reader)->assertStatus(404);
            $this->declineAppeal($appeal->public_id, $decider)->assertStatus(404);
            $this->callOperation('GET', '/api/v1/eventRegistrations/'.$other->public_id, headers: $theirs)->assertStatus(200)
                ->assertJsonPath('noShow.appeal', null)->assertJsonPath('noShow.appealUntil', null);
            $this->callOperation('GET', '/api/v1/people/'.$second->public_id.'/noShows', headers: $reader)->assertStatus(200);
            $this->assertSame([], array_filter($this->app->make(NoShowsQueue::class)->items(), static fn (QueueFact $fact): bool => $fact->type === QueueRecordType::NoShowAppeal));
            $this->assertNull($this->app->make(NoShowAppealLinks::class)->link($other));
            $this->assertFalse($this->app->make(NoShowAppealLinks::class)->stands($other->public_id));
            $this->excuseThrough($other, $decider)->assertStatus(200);
            $this->app->make(NoShowReferenceHolder::class)->moveReferences(new PersonMerge($this->people->person(), $second, null));
        } finally {
            DB::rollBack();
        }
    }

    /**
     * How many statements one call makes, after the same call once before.
     *
     * @param  string  $method  The method.
     * @param  string  $path  The path.
     * @param  array<string, string>  $as  The caller's headers.
     */
    private function statements(string $method, string $path, array $as): int
    {
        $this->callOperationFromRead($method, $path, headers: $as)->assertStatus(200);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->callOperationFromRead($method, $path, headers: $as)->assertStatus(200);

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }
}
