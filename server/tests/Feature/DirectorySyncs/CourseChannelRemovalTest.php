<?php

declare(strict_types=1);

namespace Tests\Feature\DirectorySyncs;

use App\Contracts\Certifications\CertificationRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Jobs\DirectorySyncs\SendDirectorySyncNotice;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Courses\Course;
use App\Models\DirectorySyncs\DirectorySync;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Courses\CourseInstructors;
use App\Services\Courses\Courses;
use App\Services\DirectorySyncs\DirectorySyncs;
use App\Services\Registrations\AttendanceSubmissions;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\Completions;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationDetails;
use App\Support\DirectorySyncs\DirectorySyncNotices;
use App\Support\DirectorySyncs\DirectorySyncWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Database\Fixtures\RegistrationFixture;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\Support\Events\SetUpForEvents;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\FakeMessageTransportPlugin;

/**
 * A course's channel follows the certification the course grants where the certification says so
 * (docs/design.md SLK-12, SLK-4, CERT-6): with the option off a completer whose holding was revoked stays,
 * and the channel's answer says it removes nobody; with it on, a completer whose holding expired or was
 * revoked is removed and told, one due for renewal stays, one whose holding counts again is added back,
 * and the answer says it removes people. A completer who never held it, an instructor of the course and
 * anyone in the channel who did not complete the course stay. A deleted certification removes nobody, and
 * of two ticked, a holding of either that stops counting removes.
 */
final class CourseChannelRemovalTest extends DirectorySyncsTestCase
{
    /** The moment the certifications are granted and the first run is made, after the class. */
    private CarbonImmutable $now;

    public function test_with_the_option_off_a_completer_whose_holding_was_revoked_stays_and_the_channel_says_it_removes_nobody(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDirectorySyncView]);
        [$course, $completers] = $this->completedBy(1);
        $certification = $this->certificationOf($course, false);
        $this->grantAt($completers[0], $certification, $this->now);
        $this->revoke($completers[0], $certification);
        $chat = $this->keeper();
        $account = $this->tieChat($completers[0], $chat);
        $channelId = $this->channelId([FakeMessageTransportPlugin::OWN_ACCOUNT, $account]);
        $channel = $this->channelOf($course, $chat->id->value, $channelId);

        $this->assertTrue($this->syncOnce($channel));

        $expected = [FakeMessageTransportPlugin::OWN_ACCOUNT, $account];
        sort($expected);
        $this->assertSame($expected, $this->membersOf($channelId), 'The completer stays.');
        $this->assertSame(0, $this->kept->removals);
        $this->callOperation('GET', '/api/v1/directorySyncs/'.$channel->public_id, headers: $as)->assertStatus(200)->assertJsonPath('removesPeople', false);
    }

    public function test_with_the_option_on_the_channel_removes_and_tells_whoever_stops_holding_it_keeps_who_is_due_and_adds_back_who_holds_it_again(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDirectorySyncView]);
        [$course, [$expired, $revoked, $due, $again, $neverHeld, $instructor]] = $this->completedBy(6);
        $certification = $this->certificationOf($course, true);
        $this->grantAt($expired, $certification, $this->now->subDays(33));
        $this->grantAt($again, $certification, $this->now->subDays(33));
        $this->grantAt($due, $certification, $this->now->subDays(27));
        $this->grantAt($revoked, $certification, $this->now);
        $this->revoke($revoked, $certification);
        $this->grantAt($instructor, $certification, $this->now->subDays(33));
        $this->assertTrue($this->actors->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(CourseInstructors::class)->add(null, $course, $instructor)));
        $chat = $this->keeper();
        $accounts = array_map(fn (Person $person): string => $this->tieChat($person, $chat), [$expired, $revoked, $due, $again, $neverHeld, $instructor, $this->people->person()]);
        $channelId = $this->channelId([FakeMessageTransportPlugin::OWN_ACCOUNT, ...$accounts]);
        $channel = $this->channelOf($course, $chat->id->value, $channelId);
        $this->callOperation('GET', '/api/v1/directorySyncs/'.$channel->public_id, headers: $as)->assertStatus(200)->assertJsonPath('removesPeople', true);

        $this->assertTrue($this->syncOnce($channel));

        $staying = [FakeMessageTransportPlugin::OWN_ACCOUNT, $accounts[2], $accounts[4], $accounts[5], $accounts[6]];
        sort($staying);
        $this->assertSame($staying, $this->membersOf($channelId), 'The holder due for renewal, the completer who never held it, the instructor and the person who never completed stay.');
        $told = array_map(static fn (SendDirectorySyncNotice $job): array => [$job->key, $job->personId], array_values(array_filter(Bus::dispatched(SendDirectorySyncNotice::class)->all(), static fn (mixed $job): bool => $job instanceof SendDirectorySyncNotice)));
        $wanted = [[DirectorySyncNotices::REMOVED, $expired->public_id], [DirectorySyncNotices::REMOVED, $revoked->public_id], [DirectorySyncNotices::REMOVED, $again->public_id]];
        sort($told);
        sort($wanted);
        $this->assertSame($wanted, $told, 'Each person removed is told.');

        $this->grantAt($again, $certification, $this->now->addDay());
        $this->assertTrue($this->syncOnce($channel));

        $expected = [...$staying, $accounts[3]];
        sort($expected);
        $this->assertSame($expected, $this->membersOf($channelId), 'Whoever holds it again is added back.');
    }

    public function test_a_deleted_certification_removes_nobody(): void
    {
        [$course, [$revoked]] = $this->completedBy(1);
        $certification = $this->certificationOf($course, true);
        $this->grantAt($revoked, $certification, $this->now);
        $this->revoke($revoked, $certification);
        $this->assertInstanceOf(Certification::class, $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(Certifications::class)->delete($certification))));
        $chat = $this->keeper();
        $account = $this->tieChat($revoked, $chat);
        $channelId = $this->channelId([FakeMessageTransportPlugin::OWN_ACCOUNT, $account]);

        $this->assertTrue($this->syncOnce($this->channelOf($course, $chat->id->value, $channelId)));

        $this->assertSame(0, $this->kept->removals, 'The completer stays.');
    }

    public function test_with_two_certifications_ticked_a_completer_leaves_when_a_holding_of_either_stops_counting(): void
    {
        [$course, [$both, $one]] = $this->completedBy(2);
        $first = $this->certificationOf($course, true);
        $second = $this->certificationOf($course, true);
        foreach ([$first, $second] as $certification) {
            $this->grantAt($both, $certification, $this->now);
        }
        $this->grantAt($one, $first, $this->now);
        $this->grantAt($one, $second, $this->now->subDays(33));
        $chat = $this->keeper();
        $accounts = array_map(fn (Person $person): string => $this->tieChat($person, $chat), [$both, $one]);
        $channelId = $this->channelId([FakeMessageTransportPlugin::OWN_ACCOUNT, ...$accounts]);

        $this->assertTrue($this->syncOnce($this->channelOf($course, $chat->id->value, $channelId)));

        $expected = [FakeMessageTransportPlugin::OWN_ACCOUNT, $accounts[0]];
        sort($expected);
        $this->assertSame($expected, $this->membersOf($channelId), 'Whoever holds both stays, and whoever holds one expired leaves.');
    }

    /**
     * A course with a class, completed by some people, each from the submission of its attendance; the
     * clock is then set some weeks after the class, as {@see $now}.
     *
     * @param  int  $count  How many complete it.
     * @return array{Course, list<Person>}
     */
    private function completedBy(int $count): array
    {
        $ground = $this->app->make(SetUpForEvents::class);
        $events = $this->app->make(EventFixture::class);
        $details = $ground->twoPriceCourse($events->money(0), $events->money(0), $events->money(0));
        $course = $this->app->make(Courses::class)->record($details->id);
        $this->assertInstanceOf(Course::class, $course);
        DB::transaction(static function () use ($course): void {
            $course->agreements_asked = false;
            $course->save();
        });
        $class = $events->twoPriceClass($ground->area(), $ground->category(), $details, CarbonImmutable::now()->addDays(2)->setTime(16, 0)->toDateTimeImmutable());
        $admin = $this->people->withSignIn();
        $meeting = (new EventMeeting)->newQuery()->where('event_id', $class->id)->sole();
        $this->assertInstanceOf(EventMeeting::class, $meeting);
        $people = [];
        $registrations = [];
        for ($i = 0; $i < $count; $i++) {
            $people[] = $this->people->person();
            $registrations[] = $this->app->make(RegistrationFixture::class)->byAdmin($class, $people[$i], $admin);
        }
        $this->travelTo(CarbonImmutable::instance($meeting->starts_at)->addMinutes(30));
        foreach ($registrations as $registration) {
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(CheckIns::class)->checkIn($class, $registration, $meeting, false, true, ActedBy::system()));
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(Completions::class)->set($registration, null, ActedBy::person($admin), true));
        }
        $this->assertInstanceOf(Event::class, $this->app->make(AttendanceSubmissions::class)->submit($class, ActedBy::person($admin)));
        $this->now = CarbonImmutable::instance($meeting->starts_at)->addDays(40)->setTime(12, 0);
        $this->travelTo($this->now);

        return [$course, $people];
    }

    /**
     * A certification the course grants, lasting 30 days, due for renewal 5 days before its end and
     * renewable by hand up to 10 days after, made after the class so that nobody holds it by completing.
     *
     * @param  Course  $course  The course.
     * @param  bool  $removes  Whether it removes people from the course's channel.
     */
    private function certificationOf(Course $course, bool $removes): Certification
    {
        return $this->actors->actingAs(FakeActorContext::person(), fn (): Certification => DB::transaction(fn (): Certification => $this->app->make(Certifications::class)->create(
            new CertificationDetails('Certification '.bin2hex(random_bytes(4)), '', null, 30, 5, 10, [RenewalMethod::Grant], $course, null, $removes),
        )));
    }

    /**
     * Grant a person a certification by hand at a moment, then set the clock back to {@see $now}.
     *
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     * @param  CarbonImmutable  $at  The moment.
     */
    private function grantAt(Person $person, Certification $certification, CarbonImmutable $at): void
    {
        $this->travelTo($at);
        $grants = $this->app->make(CertificationRepository::class);
        $this->assertTrue($this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $grants->grant(null, $person, $grants->findForUpdate($certification->id) ?? $certification))));
        $this->travelTo($at > $this->now ? $at : $this->now);
    }

    /**
     * Revoke a person's holding of a certification now.
     *
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     */
    private function revoke(Person $person, Certification $certification): void
    {
        $holding = (new CertificationHolding)->newQuery()->where('person_id', $person->id)->where('certification_id', $certification->id)->sole();
        $this->assertInstanceOf(CertificationHolding::class, $holding);
        $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(CertificationHoldings::class)->revoke($holding, ActedBy::system(), 'Left the guard off.')));
    }

    /**
     * Make a channel a directory sync for the people who completed the course.
     *
     * @param  Course  $course  The course.
     * @param  string  $pluginId  The chat transport's id.
     * @param  string  $channelId  The channel's id.
     */
    private function channelOf(Course $course, string $pluginId, string $channelId): DirectorySync
    {
        $channel = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(DirectorySyncs::class)->create(
            new DirectorySyncWriting($pluginId, new PeopleSetChoice(PeopleSetKey::CompletedCourse, $course->public_id), $channelId, null, false),
        )));
        $this->assertInstanceOf(DirectorySync::class, $channel);

        return $channel;
    }
}
