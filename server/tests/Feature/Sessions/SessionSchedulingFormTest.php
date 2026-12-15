<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Contracts\Notifications\Notifier;
use App\Jobs\Sessions\SendSessionScheduledNotice;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Sessions\Session;
use App\Services\Permissions\RoleGrantService;
use App\Services\Programs\ProgramInstructors;
use App\Services\Programs\Programs;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\SessionScheduledNotice;
use App\Support\ActedBy;
use App\Support\Permissions\StartingRoles;
use App\Support\Sessions\ProgramDetails;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\MailingLists\QueuedJobWithId;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * What the form that schedules a class reads, the read of who is calling, and the notice to the events
 * role (docs/design.md EVT-11, POR-12, NTF-5): `readSessionScheduling` answers a person's own programs and
 * the areas, and another person's id as one that names nobody; `schedulesSessions` says whether there is a
 * program to offer; and a class scheduled tells the holders of the events role, never the instructor, and
 * nobody once it is canceled.
 */
final class SessionSchedulingFormTest extends SessionSchedulingTestCase
{
    private const string FRONTEND = 'https://members.example.org';

    public function test_the_form_reads_the_programs_a_person_teaches_with_their_length_and_the_areas_and_nobody_else_s(): void
    {
        $shop = $this->ground->area('Wood shop');
        $this->ground->area('Old room', retired: true);
        $first = $this->program();
        $second = $this->program();
        $retired = $this->program();
        [$teacher, $as] = $this->instructorOf($first);
        $this->onTheList($second, $teacher);
        $this->onTheList($retired, $teacher);
        $this->app->make(Programs::class)->retire($this->programRecord($retired));
        $this->program();

        $response = $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/sessionScheduling', headers: $as)->assertStatus(200);

        $expected = [$first, $second];
        usort($expected, static fn (ProgramDetails $one, ProgramDetails $other): int => [$one->name, $one->key] <=> [$other->name, $other->key]);
        $this->assertSame(array_map(static fn (ProgramDetails $program): array => ['id' => $program->id, 'name' => $program->name, 'lengthSeconds' => 10800], $expected), self::withoutTags($response->json('programs')));
        $this->assertContains(['id' => $shop->id, 'name' => $shop->name], ApiTestCase::withoutTags($response->json('areas')));
        $this->assertNotContains('Old room', array_column((array) $response->json('areas'), 'name'));
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));

        $other = $this->people->withSignIn();
        $asOther = $this->live($other);
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id.'/sessionScheduling', headers: $asOther)->assertStatus(200)->assertJsonPath('programs', [])->assertJsonPath('areas', []);
        $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/sessionScheduling', headers: $asOther)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_the_read_of_who_is_calling_says_whether_the_person_may_schedule_a_class(): void
    {
        $program = $this->program();
        [, $as] = $this->instructorOf($program);
        $nobody = $this->live($this->people->withSignIn());

        $this->callOperation('GET', '/api/v1/tokens/current', headers: $as)->assertStatus(200)->assertJsonPath('schedulesSessions', true)->assertJsonPath('teaching', false);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $nobody)->assertStatus(200)->assertJsonPath('schedulesSessions', false);
        $this->app->make(Programs::class)->retire($this->programRecord($program));
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $as)->assertStatus(200)->assertJsonPath('schedulesSessions', false);
    }

    public function test_the_events_role_is_told_of_a_class_scheduled_and_the_instructor_is_not(): void
    {
        $notifier = $this->recording();
        $this->app->make(MarkedFrontends::class)->onFile(self::FRONTEND);
        $sessionsAdmin = $this->sessionsRoleHolder();
        $program = $this->program();
        $area = $this->ground->area('Wood shop');
        [$teacher, $as] = $this->instructorOf($program);

        $id = (string) $this->schedule($program, ['startsAt' => self::iso($this->at(5)), 'areas' => [['areaId' => $area->id]]], $as)->assertStatus(201)->json('id');
        $this->assertSame(1, $this->sendNotices());

        $toAdmin = array_values(array_filter($notifier->sent, static fn (array $sent): bool => $sent['key'] === SessionScheduledNotice::KEY && $sent['target']->recipient->person?->id === $sessionsAdmin->id));
        $this->assertCount(1, $toAdmin);
        $values = $toAdmin[0]['target']->parameters;
        $this->assertSame([$teacher->display_name, $program->name, $area->name, self::FRONTEND.'/admin/sessions/'.$id], [$values['person'], $values['class'], $values['area'], $values['link']]);
        $this->assertStringContainsString(' at ', $values['when']);
        $this->assertSame($this->app->make(SessionDays::class)->local($this->at(5)->modify('+3 hours'))->format('l j F \\a\\t g:i a'), $values['until'], 'It says when the class ends.');
        $this->assertSame([], array_values(array_filter($notifier->sent, static fn (array $sent): bool => $sent['target']->recipient->person?->id === $teacher->id)), 'It is no notice to the instructor.');
    }

    public function test_a_class_canceled_before_the_notice_goes_tells_nobody(): void
    {
        $notifier = $this->recording();
        $this->sessionsRoleHolder();
        $program = $this->program();
        [, $as] = $this->instructorOf($program);
        $id = (string) $this->schedule($program, ['startsAt' => self::iso($this->at(5)), 'areas' => [['areaId' => $this->ground->area()->id]]], $as)->assertStatus(201)->json('id');

        $this->app->make(SessionRepository::class)->cancel($this->stored(Session::class)->where('public_id', $id)->sole(), 'The room is closed.');
        $this->sendNotices();

        $this->assertSame([], array_values(array_filter($notifier->sent, static fn (array $sent): bool => $sent['key'] === SessionScheduledNotice::KEY)));
    }

    /**
     * Record what the notifier is handed.
     */
    private function recording(): RecordingNotifier
    {
        $notifier = new RecordingNotifier;
        $this->swap(Notifier::class, $notifier);

        return $notifier;
    }

    /**
     * Put a person on a program's list of instructors.
     *
     * @param  ProgramDetails  $program  The program.
     * @param  Person  $person  The person.
     */
    private function onTheList(ProgramDetails $program, Person $person): void
    {
        $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $this->programRecord($program), $person));
    }

    /**
     * The events role, a starting role.
     */
    private function sessionsRole(): Role
    {
        return $this->stored(Role::class)->where('starting_key', StartingRoles::keyOf(StartingRoles::EVENTS))->whereNull('retired_at')->sole();
    }

    /**
     * A person with a sign-in who holds the events role.
     */
    private function sessionsRoleHolder(): Person
    {
        $person = $this->people->withSignIn();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($person, $this->sessionsRole(), null, ActedBy::system()));

        return $person;
    }

    /**
     * Run each notice of a class scheduled that was pushed, as a worker would, and take it off the queue.
     *
     * @return int How many were run.
     */
    private function sendNotices(): int
    {
        $run = 0;
        foreach (DB::table('jobs')->where('payload', 'like', '%SendSessionScheduledNotice%')->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendSessionScheduledNotice::class]]) : null;
            DB::table('jobs')->where('id', $row->id)->delete();
            if (! $job instanceof SendSessionScheduledNotice) {
                continue;
            }
            $job->setJob(new QueuedJobWithId('job-'.$this->unknownId()->value));
            $this->actors->actingAs(FakeActorContext::job('queuedJob:sendSessionScheduledNotice'), function () use ($job): bool {
                $this->app->call([$job, 'handle']);

                return true;
            });
            $run++;
        }

        return $run;
    }
}
