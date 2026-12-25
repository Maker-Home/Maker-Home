<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TaskListKey;
use App\Jobs\NoShows\AnnounceRegistrationBlocksEnded;
use App\Models\NoShows\RegistrationBlock;
use App\Models\Registrations\Registration;
use App\Services\NoShows\NoShowsTaskList;
use App\Services\NoShows\RegistrationBlockEndAnnouncements;
use App\Services\NoShows\RegistrationBlockNotices;
use App\Services\Sessions\SessionDays;
use App\Support\NoShows\NoShowSettings;
use App\Support\Tasks\TaskListDeclarations;
use Carbon\CarbonImmutable;
use Tests\ApiTestCase;
use Tests\Support\Database\CountsStatements;

/**
 * Deciding a block from registering, and excusing a no-show: an approval runs for the days its step gives and tells the
 * person once, a decline lets the next no-show wait, an excuse withdraws the waiting block, and the daily job tells of
 * a block that ran out once (EVT-21).
 */
final class RegistrationBlockDecisionsTest extends RegistrationBlocksTestCase
{
    use CountsStatements;

    public function test_a_page_of_four_blocks_of_four_people_costs_the_statements_of_one(): void
    {
        foreach (range(1, 4) as $number) {
            $this->waitingBlock();
        }
        $as = $this->reader();
        // The list is newest first, so the page holds the test's own blocks alone.
        $page = fn (int $limit): \Closure => fn (): mixed => $this->callOperation('GET', '/api/v1/registrationBlocks?limit='.$limit, headers: $as)->assertStatus(200);
        $page(1)()->assertJsonCount(1, 'items');
        $one = $this->statementCount($page(1));

        $this->assertCount(4, array_unique(array_column(array_column((array) $page(4)()->json('items'), 'person'), 'id')), 'Four blocks, each of a person of their own.');
        $this->assertSame($one, $this->statementCount($page(4)));
    }

    public function test_an_approval_runs_for_its_steps_days_to_the_start_of_a_day_tells_the_person_once_and_keeps_what_they_hold(): void
    {
        [$person, $block] = $this->waitingBlock();
        $held = $this->registered($this->aClass(40), $person);
        $as = [...$this->decider(), 'Idempotency-Key' => 'approve-'.$block->public_id];
        $waiting = $this->read($block, $as)->assertStatus(200);
        $this->assertSame(['pending', 2, 30], [$waiting->json('status'), $waiting->json('noShowCount'), $waiting->json('days')]);
        $this->assertSame(self::iso($this->dayStartAfter(30)), $waiting->json('endsAt'), 'While it waits, what an approval would write now.');

        $approved = $this->approve($block, $as)->assertStatus(200);
        $repeat = $this->approve($block, $as)->assertStatus(200);
        $this->workNoShows();

        $this->assertSame($approved->json(), $repeat->json(), 'A repeat answers the first approval.');
        $this->assertSame(['active', 30, self::iso($this->dayStartAfter(30))], [$approved->json('status'), $approved->json('days'), $approved->json('endsAt')]);
        $stored = $this->fresh($block);
        $this->assertSame(['approved', 30], [$stored->state->value, $stored->days]);
        $this->assertTrue($stored->ends_at?->equalTo($this->dayStartAfter(30)));
        $this->assertSame('00:00', $this->app->make(SessionDays::class)->local($stored->ends_at)->format('H:i'));
        $sent = $this->noticesOfBlock(RegistrationBlockNotices::BLOCKED, $block);
        $this->assertSame([[$person->id, ['day' => $this->app->make(SessionDays::class)->local($stored->ends_at)->format('l j F')]]], ApiTestCase::withoutTags($sent));
        $this->assertSame(1, $this->hooksOfBlock('registrationBlock.approved', $block));
        $this->assertNull($this->stored(Registration::class)->whereKey($held->id)->sole()->canceled_at, 'What they hold stays theirs.');
    }

    public function test_a_second_approval_a_decline_after_one_and_an_approval_after_the_no_show_was_excused_are_refused(): void
    {
        [, $block] = $this->waitingBlock();
        $path = '/api/v1/registrationBlocks/'.$block->public_id;
        $this->callOperationFromRead('POST', $path.'/approve', ['days' => 365], $this->decider())->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperationFromRead('POST', $path.'/decline', ['reason' => ''], $this->decider())->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame('pending', $this->fresh($block)->state->value, 'A field it does not take, or a blank reason, is refused.');
        $this->approve($block, $this->decider())->assertStatus(200);
        $this->approve($block, $this->decider())->assertStatus(409)->assertJsonPath('error.code', 'registrationBlockDecided')
            ->assertJsonPath('error.message', 'You can\'t decide this block, because it was already decided or withdrawn.');
        $this->decline($block, $this->decider())->assertStatus(409)->assertJsonPath('error.code', 'registrationBlockDecided');
        $this->assertSame('approved', $this->fresh($block)->state->value);
        $this->assertNull($this->fresh($block)->decline_reason);

        [, $other, $missed] = $this->waitingBlock();
        $this->excuse($missed[1], $this->member(null));
        $this->approve($other, $this->decider())->assertStatus(409)->assertJsonPath('error.code', 'registrationBlockDecided');
        $this->assertNull($this->fresh($other)->days, 'Nothing of an approval is written.');
        $this->assertNotSame('approved', $this->fresh($other)->state->value);
    }

    public function test_an_approval_refused_because_the_no_show_stopped_counting_leaves_the_block_withdrawn_off_the_task_list(): void
    {
        [, $block] = $this->waitingBlock();
        $this->settings->set(NoShowSettings::WINDOW_DAYS, 1);

        $this->approve($block, $this->decider())->assertStatus(409)->assertJsonPath('error.code', 'registrationBlockDecided');
        $this->workNoShows();

        $this->assertSame('withdrawn', $this->fresh($block)->state->value, 'The withdrawal the approval found stands.');
        $this->assertSame('withdrawn', $this->read($block, $this->reader())->assertStatus(200)->json('status'));
        $this->assertNull($this->app->make(NoShowsTaskList::class)->find($block->publicId()));
        $before = $this->fresh($block)->updated_at;

        $this->approve($block, $this->decider())->assertStatus(409)->assertJsonPath('error.code', 'registrationBlockDecided');
        $this->assertSame(0, $this->workNoShows(), 'A block withdrawn before the call leaves nothing to settle.');
        $this->assertEquals($before, $this->fresh($block)->updated_at);
        $this->assertSame([null, null], [$this->fresh($block)->days, $this->fresh($block)->decided_by_person_id]);
    }

    public function test_a_decline_keeps_its_reason_tells_nobody_and_lets_the_next_no_show_wait(): void
    {
        [$person, $block, $missed] = $this->waitingBlock(classes: 3);
        [$admin, $as] = $this->signedIn([Permission::EventsRegistrationClearNoShowExcuse, Permission::EventsRegistrationExcuseNoShow, Permission::EventsNoShowAppealDecline, Permission::EventsRegistrationBlockApprove, Permission::EventsRegistrationBlockDecline, Permission::EventsRegistrationBlockEnd, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);

        $this->decline($block, $as)->assertStatus(200)->assertJsonPath('status', 'declined')->assertJsonPath('declineReason', 'Called ahead both times.')
            ->assertJsonPath('decidedBy.id', $admin->public_id)->assertJsonPath('days', null)->assertJsonPath('endsAt', null);
        $this->workNoShows();

        $this->assertSame([], $this->noticesOfBlock(RegistrationBlockNotices::BLOCKED, $block), 'Nobody is told.');
        $this->assertSame([[$missed[1]->id, 'declined'], [$missed[2]->id, 'pending']], $this->blocksOf($person));
    }

    public function test_only_a_block_that_holds_is_ended_once_with_the_person_told(): void
    {
        [$person, $block] = $this->waitingBlock();
        $this->end($block, $this->decider())->assertStatus(409)->assertJsonPath('error.code', 'registrationBlockDecided')
            ->assertJsonPath('error.message', 'You can\'t end this block, because it isn\'t active.');
        $this->approve($block, $this->decider())->assertStatus(200);
        $this->travel(2)->days();

        [$admin, $as] = $this->signedIn([Permission::EventsRegistrationClearNoShowExcuse, Permission::EventsRegistrationExcuseNoShow, Permission::EventsNoShowAppealDecline, Permission::EventsRegistrationBlockApprove, Permission::EventsRegistrationBlockDecline, Permission::EventsRegistrationBlockEnd, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $ended = $this->end($block, $as)->assertStatus(200);
        $this->end($block, $as)->assertStatus(409)->assertJsonPath('error.code', 'registrationBlockDecided');
        $this->workNoShows();

        $this->assertSame(['ended', $admin->public_id, 'Spoke with them; it will not happen again.', self::iso(CarbonImmutable::now())], [$ended->json('status'), $ended->json('endedBy.id'), $ended->json('endReason'), $ended->json('endsAt')]);
        $this->assertNotNull($this->fresh($block)->end_announced_at);
        $this->assertSame([[$person->id, ['why' => RegistrationBlockNotices::ENDED_EARLY]]], ApiTestCase::withoutTags($this->noticesOfBlock(RegistrationBlockNotices::ENDED, $block)));
        $this->assertSame(1, $this->hooksOfBlock('registrationBlock.ended', $block));
        $this->assertSame(0, $this->app->make(RegistrationBlockEndAnnouncements::class)->announce(), 'Ended early is announced already.');

        [, $ranOut] = $this->waitingBlock();
        $this->approve($ranOut, $this->decider())->assertStatus(200);
        $this->travel(31)->days();
        $this->end($ranOut, $this->decider())->assertStatus(409)->assertJsonPath('error.code', 'registrationBlockDecided');
        $this->assertNull($this->fresh($ranOut)->ended_by_person_id);
    }

    public function test_an_excuse_withdraws_the_waiting_block_clearing_brings_one_back_and_neither_ends_one_approved(): void
    {
        [$person, $block, $missed] = $this->waitingBlock();
        [$admin, $as] = $this->signedIn([Permission::EventsRegistrationClearNoShowExcuse, Permission::EventsRegistrationExcuseNoShow, Permission::EventsNoShowAppealDecline, Permission::EventsRegistrationBlockApprove, Permission::EventsRegistrationBlockDecline, Permission::EventsRegistrationBlockEnd, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        // Registered while the block waits, since an approved one refuses a registration.
        $attended = $this->registered($this->aClass(60), $person);

        $this->excuseThrough($missed[1], $as)->assertStatus(200)->assertJsonPath('id', $missed[1]->public_id);
        $excused = $this->stored(Registration::class)->whereKey($missed[1]->id)->sole();
        $this->assertSame([$admin->id, 'Was in hospital that week.'], [$excused->no_show_excused_by_person_id, $excused->no_show_excuse_reason]);
        $this->assertSame('withdrawn', $this->fresh($block)->state->value);

        $this->clearThrough($missed[1], $as)->assertStatus(200)->assertJsonPath('id', $missed[1]->public_id);
        $this->assertNull($this->stored(Registration::class)->whereKey($missed[1]->id)->sole()->no_show_excused_at);
        $this->assertSame([[$missed[1]->id, 'withdrawn'], [$missed[1]->id, 'pending']], $this->blocksOf($person));

        $again = $this->stored(RegistrationBlock::class)->where('person_id', $person->id)->where('state', 'pending')->sole();
        $this->approve($again, $as)->assertStatus(200);
        $this->excuseThrough($missed[1], $as)->assertStatus(200);
        $this->assertSame('active', $this->read($again, $this->reader())->assertStatus(200)->json('status'), 'An excuse ends no approved block.');

        $this->excuseThrough($attended, $as)->assertStatus(422)->assertJsonPath('error.code', 'notANoShow')
            ->assertJsonPath('error.message', 'You can\'t excuse this registration, because it isn\'t a no-show.');
        $this->assertNull($this->stored(Registration::class)->whereKey($attended->id)->sole()->no_show_excused_at);
    }

    public function test_an_excuse_cleared_on_a_no_show_older_than_the_window_makes_no_block_and_a_recent_one_at_step_two_still_does(): void
    {
        $this->settings->set(NoShowSettings::WINDOW_DAYS, 12);
        [$person, , $missed] = $this->waitingBlock();
        $this->excuseThrough($missed[1], $this->decider())->assertStatus(200);
        $this->travel(14)->days();

        $this->clearThrough($missed[1], $this->decider())->assertStatus(200);

        $this->assertSame([$missed[1]->id, true, 2], $this->steps($person)[1], 'It counts again, at its own step.');
        $this->assertSame([[$missed[1]->id, 'withdrawn']], $this->blocksOf($person), 'Its class ended before the window, so it gets no block.');

        $recent = [$this->registered($this->aClass(3), $person), $this->registered($this->aClass(10), $person)];
        $this->submit($this->classOf($recent[0]));
        $this->submit($this->classOf($recent[1]));

        $this->assertSame([[$missed[1]->id, 'withdrawn'], [$recent[1]->id, 'pending']], $this->blocksOf($person));
    }

    public function test_the_boards_task_list_holds_a_waiting_block_with_its_person_until_it_is_decided(): void
    {
        [$person, $block] = $this->waitingBlock();
        $taskList = $this->app->make(NoShowsTaskList::class);
        $declaration = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::NoShows);
        $this->assertSame(['No-shows to confirm', ['Board member']], [$declaration?->name, $declaration?->startingRoles]);

        $item = $taskList->find($block->publicId());
        $this->assertNotNull($item);
        $this->assertSame(['registrationBlock', $person->id], [$item->type->value, $item->person?->id]);
        $this->approve($block, $this->decider())->assertStatus(200);
        $this->assertNull($taskList->find($block->publicId()));
    }

    public function test_the_daily_job_tells_of_a_block_that_ran_out_once(): void
    {
        [$person, $block] = $this->waitingBlock();
        $this->approve($block, $this->decider())->assertStatus(200);
        $this->workNoShows();
        $this->travelTo($this->dayStartAfter(30)->addMinute());

        $this->app->call([new AnnounceRegistrationBlocksEnded, 'handle']);
        $this->app->call([new AnnounceRegistrationBlocksEnded, 'handle']);
        $this->workNoShows();

        $this->assertSame([[$person->id, ['why' => RegistrationBlockNotices::RAN_OUT]]], ApiTestCase::withoutTags($this->noticesOfBlock(RegistrationBlockNotices::ENDED, $block)));
        $this->assertSame(1, $this->hooksOfBlock('registrationBlock.ended', $block));
        $this->assertNotNull($this->fresh($block)->end_announced_at);
        $this->assertSame('ended', $this->read($block, $this->reader())->json('status'));
    }

    /**
     * A moment as the API writes it.
     *
     * @param  \DateTimeInterface  $moment  The moment.
     */
    private static function iso(\DateTimeInterface $moment): string
    {
        return CarbonImmutable::instance($moment)->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
