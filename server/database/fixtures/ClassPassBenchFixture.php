<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Enums\Events\EventPlaceType;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Courses\Courses;
use App\Services\Events\EventDays;
use App\Services\Events\EventRepository;
use App\Services\Registrations\ClassPasses;
use App\Services\Registrations\RegistrationAddressConfirmations;
use App\Services\Registrations\RegistrationReader;
use App\Support\Events\EventAccess;
use App\Support\Events\EventPlaceInput;
use App\Support\Refusal;
use App\Support\Registrations\ClassPassText;
use Database\Fixtures\Samples\SampleAreas;
use Illuminate\Database\ConnectionInterface;
use Psr\Clock\ClockInterface;

/**
 * The class pass an operator tries at the bench reader (docs/design.md EVT-33, EVT-34, ACC-4): a sample
 * nonmember, Ines Sample, registered by the sample admin for a class that meets on the day the samples
 * are first loaded, from half an hour after the load for ten hours, held at a place that is no room. Its
 * access names the area the bench reader is placed at ({@see AccessBenchFixture::READER_AREA}) and opens
 * two hours before the meeting. That area is the outermost with a reader, so its door is an outside door:
 * the class is set to open its outside doors without an instructor, and her address is proven by the
 * press of her confirmation's button, as she would press it. So the pass is let in there from the load until a
 * quarter of an hour after the meeting ends, and reads "Not valid here" at any place the class does not
 * name. She is given a pass of a known text, and signs at each load the agreements she is not current in of
 * the agreement that is named and those the bench reader's area and the areas above it list (AGR-4, ACC-30). `mh db load-samples` makes it.
 *
 * The text is this class's constant and is in the repository, so anyone who can reach the server can use
 * it: it is development's own, and the service that issues a pass of a given text refuses in production.
 * Everything is made through the parts' services, in one transaction, and where the pass is already there
 * the sample is left as it is, so loading the samples twice makes it once, and on a later day the pass
 * reads "Pass has ended". The caller sets who is acting.
 */
final readonly class ClassPassBenchFixture
{
    /** The bench's sample pass: a development value, and no secret. */
    public const string PASS = 'mhp_devBenchClassPassForDevelopmentOnly00000000';

    /** The sample nonmember the pass is for. */
    public const string PERSON = 'Ines Sample';

    /** How long after the load the meeting starts, in minutes. */
    private const int STARTS_AFTER_MINUTES = 30;

    /** How long the meeting lasts, in minutes. */
    private const int MINUTES = 600;

    /** How long before the meeting its window opens, in seconds: the most a class may set. */
    private const int OPENS_BEFORE_SECONDS = EventAccess::MOST_WINDOW_SECONDS;

    /** How long after the meeting its window closes, in seconds. */
    private const int CLOSES_AFTER_SECONDS = EventAccess::STARTING_WINDOW_SECONDS;

    /**
     * @param  ConnectionInterface  $database  The one transaction.
     * @param  AccessBenchFixture  $bench  Makes the sample areas where they are not there yet, and signs the agreements.
     * @param  SampleAreas  $areas  The sample area the bench reader is placed at, wherever it now stands.
     * @param  SampleAdminFixture  $sampleAdmin  The admin who registers her.
     * @param  PersonFixture  $people  Makes her.
     * @param  EventCategoryFixture  $categories  The class's category.
     * @param  CourseFixture  $courses  Its course.
     * @param  Courses  $coursesPart  The course's facts.
     * @param  EventFixture  $events  The class.
     * @param  EventRepository  $repository  Sets what the class opens.
     * @param  RegistrationFixture  $registrations  Registers her.
     * @param  RegistrationAddressConfirmations  $confirmations  The press of her confirmation's button, which proves her address.
     * @param  RegistrationReader  $reader  The registration the pass is for.
     * @param  ClassPasses  $passes  Issues the pass.
     * @param  EventDays  $days  The meeting's times on the organization's clock, for the lines.
     * @param  ClockInterface  $clock  Now, from which the class is placed.
     */
    public function __construct(
        private ConnectionInterface $database,
        private AccessBenchFixture $bench,
        private SampleAreas $areas,
        private SampleAdminFixture $sampleAdmin,
        private PersonFixture $people,
        private EventCategoryFixture $categories,
        private CourseFixture $courses,
        private Courses $coursesPart,
        private EventFixture $events,
        private EventRepository $repository,
        private RegistrationFixture $registrations,
        private RegistrationAddressConfirmations $confirmations,
        private RegistrationReader $reader,
        private ClassPasses $passes,
        private EventDays $days,
        private ClockInterface $clock,
    ) {}

    /**
     * Make the sample where it is not there yet, and say what there is: the pass, whose it is, when and
     * where it is let in, and that anyone who can reach the server can use it.
     *
     * @return list<string> The lines to print.
     *
     * @throws \LogicException In production, or when a part refuses the sample.
     */
    public function sample(): array
    {
        $text = self::text();
        $registration = $this->database->transaction(function () use ($text): Registration {
            $pass = $this->passes->ofText($text);
            if ($pass !== null) {
                return $this->reader->byKey($pass->event_registration_id) ?? throw new \LogicException('The bench\'s sample pass names a registration on file.');
            }
            $this->bench->places();
            $area = $this->areas->named(AccessBenchFixture::READER_AREA) ?? throw new \LogicException('The bench\'s sample area is on file.');
            $start = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->modify('+'.self::STARTS_AFTER_MINUTES.' minutes');
            $start = $start->setTime((int) $start->format('H'), (int) $start->format('i'));
            $course = $this->courses->withTwoPrices(0, 0, 0, 8);
            $event = $this->events->event('Sample class at the bench', [$this->categories->category()], new EventPlaceInput(EventPlaceType::Elsewhere, words: 'At the bench'), $start, ['courseId' => $this->getDetails($course), 'agreementsAsked' => false], self::MINUTES);
            $set = $this->repository->setAccess($event, new EventAccess([$area->id], [], self::OPENS_BEFORE_SECONDS, self::CLOSES_AFTER_SECONDS, false));
            if ($set instanceof Refusal) {
                throw new \LogicException('The events part refused the bench class\'s access: '.$set->devMessage);
            }
            $registration = $this->registrations->byAdmin($event, $this->people->person(name: self::PERSON), $this->sampleAdmin->sampleAdmin());
            $this->confirmations->press($registration);
            $this->passes->issueKnown($registration, $text);

            return $registration;
        });
        $this->database->transaction(function () use ($registration): void {
            $person = (new Person)->newQuery()->whereKey($registration->person_id)->first();
            if ($person !== null) {
                $this->bench->signAgreements($person);
            }
        });
        $meetings = $this->repository->meetingsOf([$this->event($registration)])[$registration->event_id] ?? [];
        $first = $meetings[0] ?? null;
        $when = $first === null ? 'at no time' : 'from '.$this->days->local($first->starts_at->modify('-'.self::OPENS_BEFORE_SECONDS.' seconds'))->format('D g:i a').' until '.$this->days->local($first->ends_at->modify('+'.self::CLOSES_AFTER_SECONDS.' seconds'))->format('D g:i a');

        return [
            'The bench class pass for '.self::PERSON.', a nonmember registered for a class that names '.AccessBenchFixture::READER_AREA.': '.self::PASS,
            'At a reader placed at '.AccessBenchFixture::READER_AREA." it is let in {$when}; at any place the class does not name it reads Not valid here.",
            'Anyone who can reach this server can use this pass, since its text is in the repository.',
        ];
    }

    /**
     * The bench's sample pass's text.
     *
     * @throws \LogicException Where the constant is not the shape of a pass.
     */
    public static function text(): ClassPassText
    {
        return ClassPassText::parse(self::PASS) ?? throw new \LogicException('The bench\'s sample pass has the shape of a pass.');
    }

    /**
     * The class a registration is for.
     *
     * @param  Registration  $registration  The registration.
     *
     * @throws \LogicException When the class is not on record.
     */
    private function event(Registration $registration): Event
    {
        return $this->repository->byKeys([$registration->event_id])[0] ?? throw new \LogicException('The bench class is on record.');
    }

    /**
     * The public id of a course, as the events part reads it.
     *
     * @param  Course  $course  The course.
     *
     * @throws \LogicException When the course is not on record.
     */
    private function getDetails(Course $course): string
    {
        return ($this->coursesPart->find($course->public_id) ?? throw new \LogicException('The sample course is not on record.'))->id;
    }
}
