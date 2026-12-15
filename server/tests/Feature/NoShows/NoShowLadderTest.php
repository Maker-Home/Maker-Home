<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Enums\NoShows\RegistrationBlockState;
use App\Enums\Sessions\SessionRegistration;
use App\Models\NoShows\RegistrationBlock;
use App\Models\Registrations\CheckIn;
use App\Models\Sessions\Session;
use App\Services\Audit\MigrationWindow;
use App\Services\NoShows\NoShowAnnouncementsTable;
use App\Services\NoShows\NoShowLadder;
use App\Services\NoShows\NoShowNotices;
use App\Services\NoShows\NoShowSettling;
use App\Support\NoShows\NoShowSettings;
use Database\Fixtures\SessionFixture;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The ladder of no-shows, one test for each behavior (docs/design.md EVT-21): what counts; the step and
 * the window; submitting tells the person once, a guardian too, and announces the hook, once however
 * often the person is settled; one block waits
 * at the second counted no-show and none more at the third; a waiting block withdrawn when an admin
 * checks the person in afterwards or the no-show is excused; a declined no-show asks no block again and
 * the next asks one; and the record of a block passes the census.
 */
final class NoShowLadderTest extends NoShowsTestCase
{
    public function test_a_no_show_counts_where_its_event_has_a_seat_limit_or_the_setting_says_and_never_once_excused(): void
    {
        $person = $this->member();
        $limited = $this->registered($this->aClass(3), $person);
        $open = $this->sessions->event('Open night', [$this->category], SessionFixture::area($this->ground->area()), $this->at(4), ['registration' => SessionRegistration::Here, 'prices.member' => $this->money(0), 'prices.nonmember' => $this->money(0)]);
        $unlimited = $this->registered($open, $person);
        $this->submit($this->stored(Session::class)->whereKey($limited->session_id)->sole());
        $this->submit($open);

        $this->assertSame([[$limited->id, true, 1], [$unlimited->id, false, null]], $this->steps($person));
        $this->settings->set(NoShowSettings::COUNTS_WITHOUT_SEAT_LIMIT, true);
        $this->assertSame([[$limited->id, true, 1], [$unlimited->id, true, 2]], $this->steps($person));
        $this->excuse($limited, $this->member(null));
        $this->assertSame([[$limited->id, false, null], [$unlimited->id, true, 1]], $this->steps($person));
    }

    public function test_a_step_counts_the_counted_no_shows_whose_class_ended_in_the_window_before_its_own(): void
    {
        $person = $this->member();
        $sessions = [$this->aClass(3), $this->aClass(10), $this->aClass(400)];
        $missed = array_map(fn (Session $session): int => $this->registered($session, $person)->id, $sessions);
        foreach ($sessions as $session) {
            $this->submit($session);
        }

        $this->assertSame([[$missed[0], true, 1], [$missed[1], true, 2], [$missed[2], true, 1]], $this->steps($person), 'The third ended more than a year after the second.');
        $this->settings->set(NoShowSettings::WINDOW_DAYS, 400);
        $this->assertSame([[$missed[0], true, 1], [$missed[1], true, 2], [$missed[2], true, 3]], $this->steps($person));
    }

    public function test_submitting_tells_the_person_and_their_guardian_once_and_announces_the_hook(): void
    {
        $session = $this->sessions->twoPriceClass($this->ground->area(), $this->category, $this->ground->twoPriceProgram($this->money(0), $this->money(0), $this->money(0)), $this->at(3));
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        $this->signAgreement($guardian);
        $this->signAgreement($child, $guardian);
        $registration = $this->registrations->registered($session, $child, [], $guardian)->registrations[0];

        $this->submit($session);

        $sent = array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === NoShowNotices::RECORDED));
        $this->assertSame([$child->id, $guardian->id], array_map(static fn (array $sent): ?int => $sent['target']->recipient->person?->id, $sent));
        $this->assertSame([NoShowNotices::RECORDED.'.'.$registration->public_id], array_values(array_unique(array_column($sent, 'origin'))), 'One cause, so the notifier sends it once to each.');
        $this->assertSame(NoShowNotices::FIRST_WORDS, $sent[0]['target']->parameters['next']);
        $this->assertSame(1, $this->hooksOf('noShow.recorded', $registration->public_id));

        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $this->admin())->assertStatus(200);
        $this->assertSame(0, $this->workNoShows(), 'A repeat submission pushes nothing.');
        $this->assertSame(1, $this->hooksOf('noShow.recorded', $registration->public_id));
    }

    public function test_settling_again_announces_a_no_show_once_and_as_before_while_the_claims_migration_is_pending(): void
    {
        $session = $this->aClass(3);
        $registration = $this->registered($session, $this->member());
        $this->submit($session);
        $settling = $this->app->make(NoShowSettling::class);

        $settling->settle($session->public_id, null);
        $settling->settle($session->public_id, $registration->public_id);

        $this->assertSame(1, $this->hooksOf('noShow.recorded', $registration->public_id), 'A run tried again announces nothing more.');
        $this->assertSame(0, $this->workNoShows(), 'Nor pushes its notice again.');

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('DROP TABLE no_show_announcements');
            });
            $this->swap(NoShowAnnouncementsTable::class, new NoShowAnnouncementsTable($this->app->make(ConnectionResolverInterface::class)));
            $this->app->forgetInstance(NoShowSettling::class);
            $this->app->make(NoShowSettling::class)->settle($session->public_id, null);
            $this->assertSame(2, $this->hooksOf('noShow.recorded', $registration->public_id), 'Announced as before there were claims.');
        } finally {
            DB::rollBack();
        }
    }

    public function test_the_second_counted_no_show_makes_one_block_wait_and_the_third_makes_none_more(): void
    {
        $person = $this->member();
        $sessions = [$this->aClass(3), $this->aClass(10), $this->aClass(17)];
        $missed = array_map(fn (Session $session): int => $this->registered($session, $person)->id, $sessions);

        $this->submit($sessions[0]);
        $this->assertSame([], $this->blocksOf($person), 'A warning calls for no block.');
        $this->submit($sessions[1]);
        $this->assertSame([[$missed[1], 'pending']], $this->blocksOf($person));
        $this->submit($sessions[2]);
        $this->assertSame([[$missed[1], 'pending']], $this->blocksOf($person), 'One waits at a time.');
        $last = end($this->notifier->sent);
        $this->assertIsArray($last);
        $this->assertSame(NoShowNotices::REPEAT_WORDS, $last['target']->parameters['next']);
    }

    public function test_a_waiting_block_is_withdrawn_when_an_admin_checks_the_person_in_afterwards_or_the_no_show_is_excused(): void
    {
        $person = $this->member();
        $first = $this->aClass(3);
        $second = $this->aClass(10);
        $this->registered($first, $person);
        $missed = $this->registered($second, $person);
        $this->submit($first);
        $this->submit($second);
        $this->assertSame([[$missed->id, 'pending']], $this->blocksOf($person));
        $admin = $this->admin();

        $checkIn = $this->checkIn($second, $missed, $admin)->assertStatus(201)->json('id');
        $this->workNoShows();
        $this->assertSame([[$missed->id, 'withdrawn']], $this->blocksOf($person));
        $this->assertNotNull($this->stored(RegistrationBlock::class)->where('person_id', $person->id)->sole()->decided_at);

        $this->callOperationFromRead('DELETE', '/api/v1/checkIns/'.$checkIn, headers: $admin)->assertStatus(204);
        $this->workNoShows();
        $this->assertFalse($this->stored(CheckIn::class)->where('registration_id', $missed->id)->exists());
        $this->assertSame([[$missed->id, 'withdrawn'], [$missed->id, 'pending']], $this->blocksOf($person), 'A no-show again calls for a block again.');

        $this->excuse($missed, $this->member(null));
        $this->app->make(NoShowLadder::class)->settle($person);
        $this->assertSame([[$missed->id, 'withdrawn'], [$missed->id, 'withdrawn']], $this->blocksOf($person));
    }

    public function test_a_declined_no_show_asks_no_block_again_and_the_next_one_asks_one(): void
    {
        $person = $this->member();
        $sessions = [$this->aClass(3), $this->aClass(10), $this->aClass(17)];
        $missed = array_map(fn (Session $session): int => $this->registered($session, $person)->id, $sessions);
        $this->submit($sessions[0]);
        $this->submit($sessions[1]);
        $this->assertSame([[$missed[1], 'pending']], $this->blocksOf($person));
        $admin = $this->member(null);
        DB::transaction(function () use ($person, $admin): void {
            $block = $this->stored(RegistrationBlock::class)->where('person_id', $person->id)->sole();
            $block->fill(['state' => RegistrationBlockState::Declined, 'decided_at' => now(), 'decided_by_person_id' => $admin->id, 'decline_reason' => 'The bus broke down.']);
            $block->save();
        });

        $this->app->make(NoShowLadder::class)->settle($person);
        $this->assertSame([[$missed[1], 'declined']], $this->blocksOf($person));
        $this->submit($sessions[2]);
        $this->assertSame([[$missed[1], 'declined'], [$missed[2], 'pending']], $this->blocksOf($person));
    }

    public function test_the_record_of_a_block_passes_the_census_and_the_database_holds_one_waiting_for_a_person(): void
    {
        $this->assertSame([], AuditedModelCensus::findings([RegistrationBlock::class]));
        $this->assertContains('registration_blocks', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['registration_blocks', 'registrations']));
        $this->assertStringContainsString("WHERE (state = 'pending'::text)", (string) DB::scalar("select indexdef from pg_indexes where indexname = 'registration_blocks_one_pending'"));
        $this->assertStringContainsString("WHERE (state <> 'withdrawn'::text)", (string) DB::scalar("select indexdef from pg_indexes where indexname = 'registration_blocks_one_for_a_registration'"));
    }
}
