<?php

declare(strict_types=1);

namespace Tests\Feature\DirectorySyncs;

use App\Enums\Catalogue\Permission;
use App\Models\DirectorySyncs\DirectorySync;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\PeopleSets\CompletedProgram;
use App\Services\Programs\Programs;
use App\Services\Registrations\AttendanceSubmissions;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\Completions;
use App\Support\ActedBy;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\RegistrationFixture;
use Database\Fixtures\SessionFixture;
use Tests\Support\Integrations\FakeMessageTransportPlugin;
use Tests\Support\Sessions\SetUpForSessions;

/**
 * A program's channel (docs/design.md SLK-12, EVT-10): a directory sync that follows the people who
 * completed one program adds each from the submission of the attendance that made their completion take
 * effect, and removes nobody, since the set only grows; its answer says so. An admin who clears a mark after
 * the attendance was submitted takes the person off the set, unless another session of the program marks them
 * completed, and the channel still removes nobody.
 */
final class ProgramDirectorySyncTest extends DirectorySyncsTestCase
{
    public function test_a_program_s_channel_adds_whoever_completed_it_and_removes_nobody(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChatChannelView, Permission::MessagesDirectorySyncCreate, Permission::MessagesDirectorySyncDelete]);
        $chat = $this->keeper();
        $ground = $this->app->make(SetUpForSessions::class);
        $sessions = $this->app->make(SessionFixture::class);
        $details = $ground->twoPriceProgram($sessions->money(0), $sessions->money(0), $sessions->money(0));
        $program = $this->app->make(Programs::class)->record($details->id);
        $this->assertInstanceOf(Program::class, $program);
        $session = $sessions->twoPriceClass($ground->area(), $ground->category(), $details, CarbonImmutable::now()->addDays(2)->setTime(16, 0)->toDateTimeImmutable());
        $again = $sessions->twoPriceClass($ground->area('Area two'), $ground->category(), $details, CarbonImmutable::now()->addDays(4)->setTime(16, 0)->toDateTimeImmutable());
        $admin = $this->people->withSignIn();
        $completer = $this->people->person();
        $completerAccount = $this->tieChat($completer, $chat);
        $before = $this->people->person();
        $beforeAccount = $this->tieChat($before, $chat);
        $channelId = $this->channelId([FakeMessageTransportPlugin::OWN_ACCOUNT, $beforeAccount]);

        $this->callOperation('POST', '/api/v1/directorySyncs', ['pluginId' => $chat->id->value, 'peopleSet' => ['set' => 'completedProgram', 'recordId' => $program->public_id], 'channelId' => $channelId], [...$as, 'Idempotency-Key' => 'channel-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonPath('peopleSet', ['set' => 'completedProgram', 'record' => ['id' => $program->public_id, 'name' => $program->name]])->assertJsonPath('removesPeople', false);
        $channel = (new DirectorySync)->newQuery()->where('channel_reference', $channelId)->sole();
        $this->assertInstanceOf(DirectorySync::class, $channel);
        $this->complete($session, [$completer], $admin);

        $this->syncOnce($channel);

        $expected = [FakeMessageTransportPlugin::OWN_ACCOUNT, $beforeAccount, $completerAccount];
        sort($expected);
        $this->assertSame($expected, $this->membersOf($channelId), 'Who completed is added, and who was there before stays.');
        $this->assertSame(0, $this->kept->removals);
    }

    public function test_a_mark_cleared_after_submission_takes_the_person_off_the_set_and_the_channel_removes_nobody(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChatChannelView, Permission::MessagesDirectorySyncCreate, Permission::MessagesDirectorySyncDelete]);
        $chat = $this->keeper();
        $ground = $this->app->make(SetUpForSessions::class);
        $sessions = $this->app->make(SessionFixture::class);
        $details = $ground->twoPriceProgram($sessions->money(0), $sessions->money(0), $sessions->money(0));
        $program = $this->app->make(Programs::class)->record($details->id);
        $this->assertInstanceOf(Program::class, $program);
        $session = $sessions->twoPriceClass($ground->area(), $ground->category(), $details, CarbonImmutable::now()->addDays(2)->setTime(16, 0)->toDateTimeImmutable());
        $again = $sessions->twoPriceClass($ground->area('Area two'), $ground->category(), $details, CarbonImmutable::now()->addDays(4)->setTime(16, 0)->toDateTimeImmutable());
        $admin = $this->people->withSignIn();
        $cleared = $this->people->person();
        $clearedAccount = $this->tieChat($cleared, $chat);
        $kept = $this->people->person();
        $keptAccount = $this->tieChat($kept, $chat);
        $channelId = $this->channelId([FakeMessageTransportPlugin::OWN_ACCOUNT]);
        $this->callOperation('POST', '/api/v1/directorySyncs', ['pluginId' => $chat->id->value, 'peopleSet' => ['set' => 'completedProgram', 'recordId' => $program->public_id], 'channelId' => $channelId], [...$as, 'Idempotency-Key' => 'channel-'.$this->unknownId()->value])->assertStatus(201);
        $channel = (new DirectorySync)->newQuery()->where('channel_reference', $channelId)->sole();
        $this->assertInstanceOf(DirectorySync::class, $channel);
        [$registration, $keptFirst] = $this->complete($session, [$cleared, $kept], $admin);
        $this->syncOnce($channel);
        $set = $this->app->make(CompletedProgram::class);
        $this->assertTrue($set->contains($cleared, $program->public_id, CarbonImmutable::now()->toDateTimeImmutable()));

        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Completions::class)->clear($registration, ActedBy::person($admin), true));
        $this->complete($again, [$kept], $admin);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Completions::class)->clear($keptFirst, ActedBy::person($admin), true));
        $this->syncOnce($channel);

        $this->assertFalse($set->contains($cleared, $program->public_id, CarbonImmutable::now()->toDateTimeImmutable()), 'Clearing the mark takes them off.');
        $this->assertSame([$kept->id], array_map(static fn (Person $person): int => $person->id, $set->listPeople($program->public_id)), 'A person who completed it in a second class stays when the first mark is cleared.');
        $expected = [FakeMessageTransportPlugin::OWN_ACCOUNT, $clearedAccount, $keptAccount];
        sort($expected);
        $this->assertSame($expected, $this->membersOf($channelId), 'The channel removes nobody by itself.');
        $this->assertSame(0, $this->kept->removals);
    }

    /**
     * Register people for a class by an admin, check each in and mark them completed,
     * and submit its attendance.
     *
     * @param  Session  $session  The class.
     * @param  list<Person>  $people  Who complete it.
     * @param  Person  $admin  The admin who registers, marks and submits.
     * @return list<Registration> Their registrations, in the same order.
     */
    private function complete(Session $session, array $people, Person $admin): array
    {
        $registrations = array_map(fn (Person $person): Registration => $this->app->make(RegistrationFixture::class)->byAdmin($session, $person, $admin), $people);
        $this->travelTo(CarbonImmutable::instance($session->starts_at)->addMinutes(30));
        foreach ($registrations as $registration) {
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(CheckIns::class)->checkIn($session, $registration, false, true, ActedBy::system()));
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(Completions::class)->set($registration, null, ActedBy::person($admin), true));
        }
        $this->assertInstanceOf(Session::class, $this->app->make(AttendanceSubmissions::class)->submit($session, ActedBy::person($admin)));

        return $registrations;
    }
}
