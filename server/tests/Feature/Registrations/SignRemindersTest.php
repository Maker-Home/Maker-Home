<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\Guardianships;
use App\Enums\Events\EventPlaceType;
use App\Jobs\Registrations\RemindToSign;
use App\Models\Areas\Area;
use App\Models\Documents\Document;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Documents\AttachedDocuments;
use App\Services\Events\EventBook;
use App\Services\Registrations\RegistrationNotices;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\EventSchedule;
use App\Support\Events\MeetingInput;
use App\Support\Notifications\NotificationTarget;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Scheduling\SchedulableJobs;
use Carbon\CarbonImmutable;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Registrations\CourseAgreementsAsked;

/**
 * The reminder before a class of what is still to sign (docs/design.md AGR-5, AGR-8, NTF-3, NTF-4), with the
 * clock stopped: a registration whose class starts within the setting's seconds, made before that window
 * opened, whose person has anything left, is reminded once by the scheduled job, the person with their own
 * links and a child's guardians each with the child's page, and nobody else; a second run, and a run late,
 * send nothing more, and a class moved to a new start inside the window reminds again. Nothing goes outside
 * the window, for a class already started, a registration canceled, an event canceled, a registration made
 * inside the window, nothing left, something signed before the send, or while the setting is off. Only the
 * registrations inside the window are read, and a run costs more for each person inside it and for nothing else.
 */
final class SignRemindersTest extends SignatureRequestsTestCase
{
    use CourseAgreementsAsked;

    /** The document the class's course asks besides the agreement, made by {@see classAsking()}. */
    private Document $ledger;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(RegistrationSettings::SIGN_REMINDERS_ENABLED, true);
        $this->settings->set(RegistrationSettings::SIGN_REMINDER_SECONDS, RegistrationSettings::DEFAULT_SIGN_REMINDER_SECONDS);
    }

    public function test_a_registration_inside_the_window_with_a_document_left_is_reminded_once_with_its_links(): void
    {
        $this->assertContains(RemindToSign::class, $this->app->make(SchedulableJobs::class)->all());
        $event = $this->classAsking();
        $person = $this->people->person();
        $other = $this->people->person();
        $this->signDocument($this->placeAgreement, $person);
        $registration = $this->registrations->registered($event, $person)->registrations[0];
        $byAnother = $this->registrations->registered($event, $other, [], $person)->registrations[0];

        $this->travelTo($this->firstStart($event)->subHours(3));
        $this->remind();
        $this->travel(10)->minutes();
        $this->remind();

        $sent = $this->remindersTo($person);
        $this->assertSame([$this->origin($registration, $event)], array_values(array_unique(array_column($sent, 'origin'))), 'Every run hands it over under one origin, so the notifier sends it once.');
        $values = $sent[0]['target']->parameters;
        $this->assertSame($this->lines([$this->ledger], fn (Document $document): string => $this->ownLink($document, $event)), $values[RegistrationNotices::TO_SIGN], 'What is left, with their own links.');
        $this->assertSame([$person->display_name, 'you'], [$values['name'], $values['person']]);
        $this->assertSame([$this->origin($byAnother, $event)], array_values(array_unique(array_column($this->remindersTo($other), 'origin'))), 'The person another adult registered is reminded themself.');
        $this->assertSame([], array_values(array_filter($sent, fn (array $one): bool => $one['origin'] === $this->origin($byAnother, $event))), 'The registrant of another adult is told nothing of it.');
    }

    public function test_a_class_in_a_shop_reminds_of_the_shop_s_agreement_then_the_building_s_then_the_course_s(): void
    {
        $event = $this->classAsking();
        $shop = $this->stored(Area::class)->whereKey($event->area_id)->sole();
        $this->assertInstanceOf(Area::class, $shop);
        $rules = $this->app->make(TestAgreements::class)->create('Shop rules '.bin2hex(random_bytes(3)), 'Sweep up after yourself.', false, null);
        $this->app->make(SignedAgreementFixture::class)->requireOn($shop, $rules, $this->placeAgreement);
        $person = $this->people->person();
        $registration = $this->registrations->registered($event, $person)->registrations[0];

        $this->travelTo($this->firstStart($event)->subHours(3));
        $this->remind();

        $sent = $this->remindersTo($person);
        $this->assertSame([$this->origin($registration, $event)], array_values(array_unique(array_column($sent, 'origin'))));
        $this->assertSame($this->lines([$rules, $this->placeAgreement, $this->ledger], fn (Document $document): string => $this->ownLink($document, $event)), $sent[0]['target']->parameters[RegistrationNotices::TO_SIGN], 'The shop\'s, the building\'s, then the course\'s, the agreement the shop lists too named once.');
    }

    public function test_none_outside_the_window_once_started_canceled_or_of_a_canceled_event(): void
    {
        $later = $this->classAsking();
        $started = $this->classAsking();
        $canceled = $this->classAsking();
        $ofCanceled = $this->classAsking();
        $people = [];
        foreach ([$later, $started, $canceled, $ofCanceled] as $event) {
            $people[] = $person = $this->people->person();
            $this->registrations->registered($event, $person);
        }
        $this->registrations->canceled($this->stored(Registration::class)->where('event_id', $canceled->id)->sole(), $people[2]);
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->cancel($this->stored(Event::class)->whereKey($ofCanceled->id)->sole(), 'The room is closed.'));
        $this->move($later, $this->firstStart($canceled)->addDays(3));
        $this->move($started, $this->firstStart($canceled)->subHours(4));

        $this->travelTo($this->firstStart($canceled)->subHours(3));
        $this->remind();

        foreach ($people as $person) {
            $this->assertSame([], $this->remindersTo($person));
        }
    }

    public function test_none_for_a_registration_made_inside_the_window(): void
    {
        $event = $this->classAsking();
        $this->travelTo($this->firstStart($event)->subHours(3));
        $person = $this->people->person();
        $this->registrations->registered($event, $person);

        $this->remind();

        $this->assertSame([], $this->remindersTo($person), 'It was told in its confirmation.');
    }

    public function test_nothing_left_to_sign_says_nothing(): void
    {
        $event = $this->classAsking();
        $person = $this->people->person();
        foreach ([$this->placeAgreement, $this->ledger] as $document) {
            $this->signDocument($document, $person);
        }
        $this->registrations->registered($event, $person);

        $this->travelTo($this->firstStart($event)->subHours(3));
        $this->remind();

        $this->assertSame([], $this->remindersTo($person));
    }

    public function test_signed_after_the_run_found_it_and_before_the_send_nothing_goes(): void
    {
        $event = $this->classAsking();
        $person = $this->people->person();
        $registration = $this->registrations->registered($event, $person)->registrations[0];
        $this->travelTo($this->firstStart($event)->subHours(3));
        foreach ([$this->placeAgreement, $this->ledger] as $document) {
            $this->signDocument($document, $person);
        }

        $this->assertFalse($this->app->make(RegistrationNotices::class)->sendSignReminder($registration->public_id), 'What is left is read again when it is sent.');
        $this->assertSame([], $this->remindersTo($person));
    }

    public function test_a_child_s_registration_reminds_each_guardian_with_the_child_s_page_and_nobody_else(): void
    {
        $event = $this->classAsking();
        ['guardian' => $first, 'minor' => $child] = $this->people->guardianAndMinor(13);
        $second = $this->people->person(41);
        $this->assertTrue($this->app->make(Guardianships::class)->add($second, $child));
        $registrant = $this->people->person();
        $registration = $this->registrations->registered($event, $child, [], $registrant)->registrations[0];

        $this->travelTo($this->firstStart($event)->subHours(3));
        $this->remind();

        $expected = $this->lines([$this->placeAgreement, $this->ledger], fn (Document $document): string => $this->childLink($document, $child));
        foreach ([$first, $second] as $guardian) {
            $sent = $this->remindersTo($guardian);
            $this->assertCount(1, $sent);
            $this->assertSame($this->origin($registration, $event), $sent[0]['origin']);
            $this->assertSame([$expected, $child->display_name], [$sent[0]['target']->parameters[RegistrationNotices::TO_SIGN], $sent[0]['target']->parameters['person']]);
        }
        $this->assertSame([], [...$this->remindersTo($child), ...$this->remindersTo($registrant)], 'Not the child, and not who registered them.');
    }

    public function test_the_setting_off_sends_nothing(): void
    {
        $this->settings->set(RegistrationSettings::SIGN_REMINDERS_ENABLED, false);
        $event = $this->classAsking();
        $person = $this->people->person();
        $this->registrations->registered($event, $person);

        $this->travelTo($this->firstStart($event)->subHours(3));
        $this->remind();

        $this->assertSame([], $this->remindersTo($person));
    }

    public function test_the_event_moved_to_a_new_start_inside_the_window_is_reminded_again(): void
    {
        $event = $this->classAsking();
        $person = $this->people->person();
        $registration = $this->registrations->registered($event, $person)->registrations[0];
        $this->travelTo($this->firstStart($event)->subHours(5));
        $this->remind();
        $before = $this->origin($registration, $event);

        $this->move($event, $this->firstStart($event)->addHours(2));
        $this->remind();

        $this->assertSame([$before, $this->origin($registration, $event)], array_values(array_unique(array_column($this->remindersTo($person), 'origin'))));
        $this->assertNotSame($before, $this->origin($registration, $event));
    }

    public function test_a_run_costs_more_for_each_person_inside_the_window_and_for_nothing_else(): void
    {
        $later = $this->classAsking();
        $due = $this->classAsking();
        $this->move($later, $this->firstStart($due)->addDays(3));
        $noon = CarbonImmutable::now();
        $inside = $this->firstStart($due)->subHours(3);
        $counts = [];
        foreach (range(1, 3) as $ignored) {
            $this->travelTo($noon);
            $person = $this->people->person();
            foreach ([$this->placeAgreement, $this->ledger] as $document) {
                $this->signDocument($document, $person);
            }
            $this->registrations->registered($due, $person);
            $this->travelTo($inside);
            $counts[] = $this->statements();
        }
        $this->travelTo($noon);
        foreach (range(1, 4) as $ignored) {
            $this->registrations->registered($later, $this->people->person());
        }
        $this->travelTo($inside);
        $outside = $this->statements();

        $this->assertGreaterThan($counts[0], $counts[1], 'One more person inside the window is read.');
        $this->assertSame($counts[1] - $counts[0], $counts[2] - $counts[1], 'Each person inside the window costs the same.');
        $this->assertSame($counts[2], $outside, 'The registrations outside the window are not read.');
    }

    /**
     * A free class of a course for everyone, ten days from now, that asks the agreement and carries one
     * agreement nobody has signed, made here as {@see ledger}.
     */
    private function classAsking(): Event
    {
        $event = $this->twoPriceClass(0, 0, 0);
        $course = $this->courseOf($event);
        $this->ledger = $this->app->make(TestAgreements::class)->create('Bench ledger rules '.bin2hex(random_bytes(3)), 'Read this before the class.', false, null);
        DB::transaction(function () use ($course): void {
            $course->forceFill(['agreements_asked' => true])->save();
            $this->assertNull($this->app->make(AttachedDocuments::class)->setOnCourse($course, [$this->ledger]));
        });

        return $event;
    }

    /**
     * Run the job, as a tick does.
     */
    private function remind(): void
    {
        $this->app->call([new RemindToSign, 'handle']);
    }

    /**
     * How many statements a run made.
     */
    private function statements(): int
    {
        $count = 0;
        DB::listen(static function (QueryExecuted $query) use (&$count): void {
            $count++;
        });
        $this->remind();

        return $count;
    }

    /**
     * The start of an event's first meeting, as it stands now.
     *
     * @param  Event  $event  The event.
     */
    private function firstStart(Event $event): CarbonImmutable
    {
        return $this->meetings($event)[0]->starts_at;
    }

    /**
     * The origin a reminder of a registration is sent under, for its event's first meeting as it stands now.
     *
     * @param  Registration  $registration  The registration.
     * @param  Event  $event  Its event.
     */
    private function origin(Registration $registration, Event $event): string
    {
        return RegistrationNotices::SIGN_REMINDER.'.'.$registration->public_id.'.'.$this->firstStart($event)->getTimestamp();
    }

    /**
     * Move an event's one meeting to another start, as an admin does.
     *
     * @param  Event  $event  The event.
     * @param  CarbonImmutable  $start  Its new start.
     */
    private function move(Event $event, CarbonImmutable $start): void
    {
        $stored = $this->stored(Event::class)->whereKey($event->id)->sole();
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $event->id)->sole();
        $moved = $this->app->make(EventBook::class)->schedule($stored, new EventSchedule(
            [new MeetingInput($meeting->public_id, $start->toDateTimeImmutable(), $start->addHours(2)->toDateTimeImmutable())],
            new EventPlaceInput(EventPlaceType::Area, areaId: $this->ground->area()->id),
            'The room is being painted',
        ));
        $this->assertInstanceOf(Event::class, $moved);
    }

    /**
     * What is still to sign as the notices draw it: the line before, then one line each, "{title}: {link}".
     *
     * @param  list<Document>  $documents  The documents, in order.
     * @param  \Closure(Document): string  $link  The link to sign each.
     */
    private function lines(array $documents, \Closure $link): string
    {
        $versions = $this->app->make(TestAgreements::class)->currentVersions($documents);

        return implode("\n", [RegistrationNotices::TO_SIGN_WORDS, ...array_map(static fn (Document $document): string => $versions[$document->id]->title.': '.$link($document), $documents)]);
    }

    /**
     * The person registered's own page to sign a document's current version, which comes back to the event.
     *
     * @param  Document  $document  The document.
     * @param  Event  $event  The event.
     */
    private function ownLink(Document $document, Event $event): string
    {
        return self::FRONTEND.'/portal/agreements/'.$document->public_id.'/versions/1?event='.$event->public_id;
    }

    /**
     * A guardian's page to sign a document's current version for a child.
     *
     * @param  Document  $document  The document.
     * @param  Person  $child  The child.
     */
    private function childLink(Document $document, Person $child): string
    {
        return self::FRONTEND.'/portal/profile/children/'.$child->public_id.'/agreements/'.$document->public_id.'/versions/1';
    }

    /**
     * Each reminder handed over to a person, in order.
     *
     * @param  Person  $person  The person.
     * @return list<array{key: string, target: NotificationTarget, origin: string}>
     */
    private function remindersTo(Person $person): array
    {
        return array_values(array_filter($this->notifier->sent, static fn (array $one): bool => $one['key'] === RegistrationNotices::SIGN_REMINDER && $one['target']->recipient->person?->id === $person->id));
    }
}
