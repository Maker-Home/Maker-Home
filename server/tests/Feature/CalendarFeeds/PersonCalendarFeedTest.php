<?php

declare(strict_types=1);

namespace Tests\Feature\CalendarFeeds;

use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventRegistration;
use App\Models\CalendarFeeds\CalendarFeed;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Registrations\AttendanceSubmissions;
use App\Support\ActedBy;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\RateLimits\GuessesCountedOnce;

/**
 * A person's private calendar feed (docs/design.md EVT-14, API-23, EVT-26, SEC-10, SEC-12, PRM-14): the
 * person makes the secret address of their own feed behind a recent reauthentication, and is shown it once;
 * a calendar program reads it with no credential but the secret, and is given the events the person holds
 * a registration for that is not canceled or is named on as an instructor, each once, events for members
 * included, by their titles, times and status alone, with no place and no link, in a number of statements
 * that does not grow with them; a new address stops the one before; a wrong or replaced secret, and a
 * secret sent for another person, are answered as a person who does not exist, written as a refused
 * credential against the caller's address and counted once, as a failure of the class; and nobody else, no key and no personal token makes a person's address.
 */
final class PersonCalendarFeedTest extends CalendarFeedsTestCase
{
    use GuessesCountedOnce;

    public function test_a_member_makes_their_address_once_and_their_calendar_reads_what_they_are_registered_for_by_titles_times_and_status(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $registered = $this->membersClass(price: 0, days: 4);
        $canceled = $this->membersClass(price: 0, days: 5);
        $notTheirs = $this->membersClass(price: 0, days: 6);
        $this->registrations->registered($registered, $member);
        $this->registrations->canceled($this->registrations->registered($canceled, $member)->registrations[0], $member);
        $this->registrations->registered($notTheirs, $this->member());

        $made = $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/calendarFeed/resetAddress', headers: $as)->assertStatus(201);

        $this->assertSame(['address', 'createdAt'], array_keys((array) $made->json()));
        $this->assertSame('no-store', $made->headers->get('Cache-Control'));
        $address = (string) $made->json('address');
        $this->assertMatchesRegularExpression('#^'.preg_quote(rtrim((string) config('app.url'), '/'), '#').'/api/v1/people/'.$member->public_id.'/calendarFeed\?secret=mhf_[0-9A-Za-z]{43}$#', $address);
        $feed = $this->stored(CalendarFeed::class)->where('person_id', $member->id)->sole();
        $this->assertSame(CarbonImmutable::instance($feed->created_at)->utc()->format('Y-m-d\TH:i:s\Z'), substr((string) $made->json('createdAt'), 0, 19).'Z');

        $read = $this->callOperation('GET', (string) parse_url($address, PHP_URL_PATH).'?'.parse_url($address, PHP_URL_QUERY))->assertStatus(200);

        $this->assertSame('text/calendar; charset=utf-8', $read->headers->get('Content-Type'));
        $this->assertSame('no-store', $read->headers->get('Cache-Control'), 'Nothing along the way keeps a person\'s feed.');
        $file = (string) $read->getContent();
        $this->assertStringContainsString("\r\nNAME:Organization name: my events\r\n", $file);
        $entries = self::entriesOf($file);
        $this->assertCount(1, $entries);
        $this->assertSame(['UID', 'DTSTAMP', 'DTSTART', 'DTEND', 'SUMMARY', 'STATUS'], array_keys($entries[0]), 'Titles, times and status alone: no place and no link.');
        $this->assertSame([$registered->public_id.'-1', 'CONFIRMED', CarbonImmutable::instance($this->at(4))->format('Ymd\THis\Z')], [$entries[0]['UID'], $entries[0]['STATUS'], $entries[0]['DTSTART']]);
        $this->assertStringNotContainsString('LOCATION', $file);
        $this->assertStringNotContainsString('URL:', $file);
    }

    public function test_a_private_event_and_a_draft_are_in_no_feed_and_an_event_for_members_is_in_its_registered_persons(): void
    {
        $member = $this->member();
        $area = $this->ground->area();
        $social = $this->events->event('Sample members evening', [$this->category], EventFixture::area($area), $this->at(3), ['audience' => EventAudience::Members, 'registration' => EventRegistration::Here, 'seats' => 5, 'prices.member' => $this->money(0)]);
        $this->registrations->registered($social, $member);
        $private = $this->events->privateBooking($area, $this->category, $this->at(9));
        $this->assertTrue($private->private);
        $path = $this->addressOf($member)['path'];

        $entries = self::entriesOf((string) $this->callOperation('GET', $path)->assertStatus(200)->getContent());

        $this->assertSame([$social->public_id.'-1'], array_column($entries, 'UID'));
        $this->assertSame('Sample members evening', $entries[0]['SUMMARY']);
    }

    public function test_an_instructor_finds_a_class_they_teach_and_are_not_registered_for_by_titles_times_and_status(): void
    {
        $teacher = $this->member();
        $taught = $this->taughtClass($teacher, 4);
        $path = $this->addressOf($teacher)['path'];

        $file = (string) $this->callOperation('GET', $path)->assertStatus(200)->getContent();

        $entries = self::entriesOf($file);
        $this->assertSame([$taught->public_id.'-1'], array_column($entries, 'UID'));
        $this->assertSame(['UID', 'DTSTAMP', 'DTSTART', 'DTEND', 'SUMMARY', 'STATUS'], array_keys($entries[0]), 'Titles, times and status alone: nothing says it is taught.');
        $this->assertSame([$this->stored(Course::class)->whereKey($taught->course_id)->value('name'), 'CONFIRMED', CarbonImmutable::instance($this->at(4))->format('Ymd\THis\Z')], [$entries[0]['SUMMARY'], $entries[0]['STATUS'], $entries[0]['DTSTART']]);
    }

    public function test_a_class_whose_attendance_the_instructor_submitted_stays_in_their_feed_inside_the_span(): void
    {
        $teacher = $this->member();
        $start = CarbonImmutable::now()->addHour()->startOfMinute();
        $taught = $this->taughtClass($teacher, start: $start->toDateTimeImmutable());
        $path = $this->addressOf($teacher)['path'];
        $this->travelTo($start->addMinutes(30));
        $this->assertInstanceOf(Event::class, $this->app->make(AttendanceSubmissions::class)->submit($taught, ActedBy::person($teacher)));
        $this->travelTo($start->addDays(3));

        $entries = self::entriesOf((string) $this->callOperation('GET', $path)->assertStatus(200)->getContent());

        $this->assertSame([$taught->public_id.'-1'], array_column($entries, 'UID'));
    }

    public function test_a_class_the_instructor_is_taken_off_is_gone_from_their_feed(): void
    {
        $teacher = $this->member();
        $taught = $this->taughtClass($teacher, 4);
        $path = $this->addressOf($teacher)['path'];
        $this->assertCount(1, self::entriesOf((string) $this->callOperation('GET', $path)->assertStatus(200)->getContent()));

        $this->events->withoutInstructors($taught);

        $this->assertSame([], self::entriesOf((string) $this->callOperation('GET', $path)->assertStatus(200)->getContent()));
    }

    public function test_a_class_they_both_teach_and_are_registered_for_gives_one_entry_a_meeting(): void
    {
        $teacher = $this->member();
        $taught = $this->taughtClass($teacher, 4);
        $this->registrations->registered($taught, $teacher);
        $path = $this->addressOf($teacher)['path'];

        $entries = self::entriesOf((string) $this->callOperation('GET', $path)->assertStatus(200)->getContent());

        $this->assertSame([$taught->public_id.'-1'], array_column($entries, 'UID'));
    }

    public function test_a_draft_class_the_instructor_is_named_on_is_not_in_their_feed(): void
    {
        $teacher = $this->member();
        $this->taughtClass($teacher, 4, publish: false);
        $path = $this->addressOf($teacher)['path'];

        $this->assertSame([], self::entriesOf((string) $this->callOperation('GET', $path)->assertStatus(200)->getContent()));
    }

    public function test_reading_the_feed_takes_as_many_statements_however_many_classes_are_taught_and_registered_for(): void
    {
        $teacher = $this->member();
        $this->taughtClass($teacher, 4);
        $this->registrations->registered($this->membersClass(price: 0, days: 5), $teacher);
        $path = $this->addressOf($teacher)['path'];
        $this->callOperation('GET', $path)->assertStatus(200);
        $few = $this->statementsOf($path);
        foreach ([6, 7, 8] as $days) {
            $this->taughtClass($teacher, $days);
            $this->registrations->registered($this->membersClass(price: 0, days: $days + 10), $teacher);
        }

        $many = $this->statementsOf($path);

        $this->assertSame($few[1] + 6, $many[1], 'Each class is in the feed.');
        $this->assertSame($few[0], $many[0], 'The statements do not grow with the classes.');
    }

    public function test_a_new_address_stops_the_one_before_and_a_wrong_secret_or_another_persons_is_not_found(): void
    {
        $member = $this->member();
        $other = $this->member();
        $first = $this->addressOf($member);
        $second = $this->addressOf($member);
        $this->addressOf($other);
        $secret = substr($second['path'], (int) strpos($second['path'], 'secret=') + 7);

        $this->callOperation('GET', $first['path'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', $second['path'])->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id.'/calendarFeed?secret='.$secret)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/people/'.$this->member()->public_id.'/calendarFeed?secret='.$secret)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value.'/calendarFeed?secret='.$secret)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/people/'.$member->public_id.'/calendarFeed')->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['secret']]]);
        $this->callOperation('GET', $second['path'].'&categoryId='.$this->category->id)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['categoryId']]]);
        $this->assertSame(1, $this->stored(CalendarFeed::class)->where('person_id', $member->id)->count(), 'A person has one feed.');
    }

    public function test_a_wrong_secret_is_written_once_and_counted_once_as_a_failure_of_public_reading(): void
    {
        $member = $this->member();
        $first = $this->addressOf($member);
        $second = $this->addressOf($member);
        $address = $this->countGuessesOf(RateLimitClass::PublicReading);

        $this->assertEachGuessCountedOnce($address, fn (): TestResponse => $this->callOperation('GET', $first['path']), [404, 'notFound'], fn (): TestResponse => $this->callOperation('GET', $second['path']), 200, substr($first['path'], (int) strpos($first['path'], 'secret=') + 7));
    }

    public function test_nobody_else_no_key_and_no_personal_token_makes_a_persons_address_and_a_recent_reauthentication_is_asked(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        [, $admin] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate]);
        $path = '/api/v1/people/'.$member->public_id.'/calendarFeed/resetAddress';

        $this->callOperation('POST', $path, headers: $admin)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('POST', '/api/v1/people/'.$this->member()->public_id.'/calendarFeed/resetAddress', headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('POST', '/api/v1/people/'.$this->unknownId()->value.'/calendarFeed/resetAddress', headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('POST', $path, headers: $this->eventsKey())->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', $path)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('POST', $path, ['name' => 'Sample'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        $this->reauthentications->given = false;
        $this->callOperation('POST', $path, headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertSame('makeCalendarFeedAddress', end($this->reauthentications->asked)[1] ?? null, 'The reauthentication was asked of this operation.');
        $this->assertSame(0, $this->stored(CalendarFeed::class)->where('person_id', $member->id)->count());
        $this->reauthentications->given = true;
        $this->callOperation('POST', $path, headers: $as)->assertStatus(201);
    }

    public function test_a_merge_deletes_the_merged_persons_feed_so_its_address_stops_and_the_person_kept_keeps_theirs(): void
    {
        $kept = $this->people->withSignIn();
        $merged = $this->people->withSignIn();
        $keptPath = $this->addressOf($kept)['path'];
        $mergedFeed = $this->addressOf($merged);
        $feedId = $this->stored(CalendarFeed::class)->where('person_id', $merged->id)->sole()->public_id;

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged, $kept));

        $this->assertSame(0, $this->stored(CalendarFeed::class)->where('person_id', $merged->id)->count());
        $this->assertSame('deleted', DB::table('audit_entries')->where('record_type', 'calendarFeed')->where('record_public_id', $feedId)->orderByDesc('id')->value('action'));
        $this->callOperation('GET', $mergedFeed['path'])->assertStatus(404);
        $this->callOperation('GET', $keptPath)->assertStatus(200);
    }

    /**
     * A published class for members, free, taught by one person, who is put on its course's list.
     *
     * @param  Person  $teacher  Who teaches it.
     * @param  int  $days  How many days from now it starts, where no start is given.
     * @param  ?\DateTimeImmutable  $start  When it starts; null for {@see $days} from now.
     * @param  bool  $publish  Whether it is published.
     */
    private function taughtClass(Person $teacher, int $days = 4, ?\DateTimeImmutable $start = null, bool $publish = true): Event
    {
        $course = $this->ground->membersCourse($this->money(0), 3);

        return $this->events->event('Taught class', [$this->category], EventFixture::area($this->ground->area()), $start ?? $this->at($days), ['courseId' => $course->id, 'audience' => EventAudience::Members], publish: $publish, instructors: [$teacher]);
    }

    /**
     * How many statements one read of a feed runs, and how many entries it gives.
     *
     * @param  string  $path  The feed's path and query.
     * @return array{0: int, 1: int}
     */
    private function statementsOf(string $path): array
    {
        DB::enableQueryLog();
        try {
            $file = (string) $this->callOperation('GET', $path)->assertStatus(200)->getContent();
            $statements = count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        return [$statements, count(self::entriesOf($file))];
    }

    /**
     * The header of an integration key that holds a permission of the events part.
     *
     * @return array<string, string>
     */
    private function eventsKey(): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => [Permission::EventsEventView, Permission::EventsEventPublisherView->value],
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }
}
