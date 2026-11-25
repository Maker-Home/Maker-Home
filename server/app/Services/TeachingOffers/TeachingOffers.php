<?php

declare(strict_types=1);

namespace App\Services\TeachingOffers;

use App\Contracts\EventGround\CourseInstructorList;
use App\Contracts\HookAnnouncer;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\EventPlaceType;
use App\Enums\TeachingOffers\TeachingOfferEnd;
use App\Enums\TeachingOffers\TeachingOfferStatus;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\TeachingOffers\TeachingOffer;
use App\Services\Courses\Courses;
use App\Services\Events\ClassScheduling;
use App\Services\Events\EventBook;
use App\Services\Events\EventDays;
use App\Services\Events\EventInstructors;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Events\EventInput;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\MeetingInput;
use App\Support\Refusal;
use App\Support\TeachingOffers\TeachingOfferAcceptance;
use App\Support\TeachingOffers\TeachingOfferInput;
use App\Support\TeachingOffers\TeachingOfferRefused;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;

/**
 * Offers to teach (docs/design.md EVT-18, W-51): the one place an offer is made, accepted and ended.
 *
 * One of a course's instructors offers to teach the course, while it needs a teacher, with the starts they
 * can teach, or a class of it that is coming with no instructor ({@see TeacherNeeds}). One open offer is
 * held for an instructor and a course, and one for an instructor and a class, under the instructor's lock
 * and by the database. An admin who manages events accepts it: for a class, the instructor is added to the
 * class's instructors through {@see EventInstructors::add()}, under the class's lock and with every bound
 * it has; for a course, a
 * draft class of the course is made at the start chosen through {@see EventBook::create()}, as an admin's
 * making of a class is, a double booking of its area refused as for anyone until it is allowed, and the
 * instructor is named on it. A refusal part way undoes the whole acceptance. An admin declines it with a
 * reason ({@see self::decline()}); its instructor alone withdraws it ({@see self::withdraw()}). Each is announced, and the instructor is told of an acceptance and
 * of a refusal by those hooks. Nothing here names a person who asked for the course.
 */
final readonly class TeachingOffers
{
    /** The most starts one offer for a course holds. */
    public const int MOST_STARTS = 5;

    /** The lock of one instructor's offers, before the person's row key. */
    private const string PERSON_LOCK = 'teachingOffers.person.';

    /** How long to wait for that lock, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  TeachingOfferReader  $reader  The offers there already.
     * @param  TeacherNeeds  $needs  Whether the course or the class needs a teacher.
     * @param  Courses  $courses  Finds a course by its id.
     * @param  CourseInstructorList  $courseInstructors  Whether the person is on the course's list of instructors.
     * @param  EventBook  $events  Makes the class of an offer for a course.
     * @param  EventInstructors  $instructors  Names the instructor on the class.
     * @param  HookAnnouncer  $hooks  Announces each offer made, accepted, declined and withdrawn.
     * @param  EventDays  $days  The time now.
     * @param  NamedLock  $locks  The lock of one instructor's offers.
     * @param  LoggerInterface  $log  The log.
     * @param  KeyColumns  $keyColumns  Writes who ended it, the integration key's column once it is there.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private TeachingOfferReader $reader,
        private TeacherNeeds $needs,
        private Courses $courses,
        private CourseInstructorList $courseInstructors,
        private EventBook $events,
        private EventInstructors $instructors,
        private HookAnnouncer $hooks,
        private EventDays $days,
        private NamedLock $locks,
        private LoggerInterface $log,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Offer to teach a course or a class of it, under the instructor's lock.
     *
     * @param  Person  $person  Who offers, for themselves.
     * @param  TeachingOfferInput  $input  What they offer.
     * @return TeachingOffer|Refusal A refusal: `unknownReference` naming `courseId` for a course not found
     *                               or retired, or `eventId` for a class not found, of no course, a draft
     *                               or private, before anything else is asked; `malformed` naming
     *                               `starts.N` for a start that is not later than now, more than a year
     *                               ahead, or the same second as one before it;
     *                               `notCourseInstructor` for a person not on the course's list of
     *                               instructors; `teacherNotNeeded` for a course or a class that needs no
     *                               teacher now; `alreadyOffered` where the person has an open offer for it.
     *
     * @throws \RuntimeException When another act on the person's offers did not finish in time.
     */
    public function offer(Person $person, TeachingOfferInput $input): TeachingOffer|Refusal
    {
        $event = null;
        if ($input->eventId !== null) {
            $event = Event::query()->where('public_id', $input->eventId)->first();
            // A draft or a private class is one the caller may not read, so it is answered as one not there (SEC-10).
            $readable = $event !== null && $event->published_at !== null && ! $event->private;
            $course = ! $readable || $event->course_id === null ? null : Course::query()->whereKey($event->course_id)->first();
            if ($event === null || $course === null) {
                return new Refusal(RefusalCode::UnknownReference, 'That class is not on the calendar. Choose another.', 'No class of a course has that id.', ['eventId' => 'No such class.']);
            }
        } else {
            $course = $this->courses->record((string) $input->courseId);
            if ($course === null || $course->retired_at !== null) {
                return new Refusal(RefusalCode::UnknownReference, 'That course is not offered. Choose another.', 'No course offered now has that id.', ['courseId' => 'No such course is offered.']);
            }
        }
        $refused = self::startsRefused($input->starts, $this->days->now());
        if ($refused instanceof Refusal) {
            return $refused;
        }
        if ($this->courseInstructors->instructorsAmong($course->id, [$person->id]) === []) {
            return self::notInstructor($course);
        }
        $needed = $event === null ? $this->needs->courseNeedsOne($course) : $this->needs->classNeedsOne($event);
        if (! $needed) {
            return $event === null
                ? new Refusal(RefusalCode::TeacherNotNeeded, "You can't offer to teach {$course->name} now. You can once enough people ask for it and no class of it is scheduled.", 'The course does not need a teacher now.', ['courseId' => 'Needs no teacher now.'])
                : new Refusal(RefusalCode::TeacherNotNeeded, "You can't offer to teach this class. It has an instructor, or it has started.", 'The class is not a coming class with no instructor.', ['eventId' => 'Needs no teacher now.']);
        }
        try {
            return $this->connections->connection()->transaction(function () use ($person, $input, $course, $event): TeachingOffer|Refusal {
                $this->lockPerson($person->id);
                if ($this->reader->openFor($person->id, $course->id, $event?->id) !== null) {
                    return self::alreadyOffered($event !== null);
                }
                $offer = new TeachingOffer([
                    'person_id' => $person->id,
                    'course_id' => $course->id,
                    'event_id' => $event?->id,
                    'starts' => implode(',', array_map(static fn (\DateTimeImmutable $start): string => CarbonImmutable::instance($start)->utc()->format('Y-m-d\TH:i:s\Z'), $input->starts)),
                    'note' => $input->note,
                    'ended_at' => null,
                    'ended_as' => null,
                    ...$this->keyColumns->columns(ActedBy::system(), 'teaching_offers', 'ended'),
                    'end_reason' => null,
                ]);
                $offer->save();
                $this->hooks->announce(HookName::TeachingOfferCreated, [
                    'teachingOfferId' => $offer->public_id,
                    'personId' => $person->public_id,
                    'courseId' => $course->public_id,
                    'eventId' => $event?->public_id,
                ]);
                $this->log->info('An instructor offered to teach', ['teachingOfferId' => $offer->public_id, 'courseId' => $course->public_id]);

                return $offer;
            });
        } catch (UniqueConstraintViolationException) {
            return self::alreadyOffered($event !== null);
        }
    }

    /**
     * Accept an open offer: the instructor is put on its class, or a draft class of its course is made at
     * the start chosen with them on it, all in one transaction.
     *
     * @param  TeachingOffer  $offer  The offer.
     * @param  ActedBy  $by  Who accepts it: a person, or an integration key.
     * @param  TeachingOfferAcceptance  $acceptance  For an offer for a course, the class to make.
     * @param  ?\Closure(): bool  $readsEveryEvent  For a double booking, whether the caller may read every event; null to name every event.
     * @return TeachingOffer|Refusal A refusal: `offerEnded` for an offer ended already; `malformed` naming
     *                               `startsAt` where an offer for a course is sent none, or a field sent for
     *                               an offer for a class; what {@see EventBook::create()} refuses of the class
     *                               (`unknownReference` naming `areaId`, `malformed` naming `endsAt` for a
     *                               meeting with no end and no length to take it from, `areaClash`); or what
     *                               {@see EventInstructors::add()} refuses (`notCourseInstructor` for an
     *                               instructor taken off the course's list since, `eventCanceled`, or
     *                               `malformed` naming `personIds` past the most instructors of a class).
     *
     * @throws \LogicException Never: an offer for a course is accepted only with a start.
     */
    public function accept(TeachingOffer $offer, ActedBy $by, TeachingOfferAcceptance $acceptance, ?\Closure $readsEveryEvent = null): TeachingOffer|Refusal
    {
        if ($offer->forCourse() && $acceptance->startsAt === null) {
            return StandardRefusals::malformed(['startsAt' => 'Choose when the class starts.'], 'An offer for a course is accepted with the start of the class made of it.');
        }
        if (! $offer->forCourse() && $acceptance->sent !== []) {
            return StandardRefusals::malformed([$acceptance->sent[0] => 'An offer for a class is accepted as it is.'], 'An offer for a class takes no start, end or area.');
        }
        try {
            return $this->connections->connection()->transaction(function () use ($offer, $by, $acceptance, $readsEveryEvent): TeachingOffer|Refusal {
                $locked = TeachingOffer::query()->whereKey($offer->id)->lockForUpdate()->firstOrFail();
                if ($locked->ended_as !== null) {
                    return self::ended($locked);
                }
                $instructor = Person::query()->whereKey($locked->person_id)->firstOrFail();
                $course = Course::query()->whereKey($locked->course_id)->firstOrFail();
                if ($locked->forCourse()) {
                    $place = $acceptance->areaId === null ? null : new EventPlaceInput(EventPlaceType::Area, areaId: $acceptance->areaId);
                    $made = $this->events->create(new EventInput(['courseId'], courseId: $course->public_id), null, $place, [new MeetingInput(null, $acceptance->startsAt ?? throw new \LogicException('An offer for a course is accepted with a start.'), $acceptance->endsAt)], $acceptance->allowDoubleBooking, $readsEveryEvent);
                    if ($made instanceof Refusal) {
                        throw new TeachingOfferRefused(self::asSent($made));
                    }
                    $event = $made;
                    $named = $this->instructors->set($event, [$instructor]);
                } else {
                    $event = Event::query()->whereKey((int) $locked->event_id)->firstOrFail();
                    $named = $this->instructors->add($event, $instructor);
                }
                if ($named instanceof Refusal) {
                    throw new TeachingOfferRefused($named);
                }
                $this->end($locked, TeachingOfferEnd::Accepted, $by, null);
                $locked->event_id = $event->id;
                $locked->save();
                $this->hooks->announce(HookName::TeachingOfferAccepted, [
                    'teachingOfferId' => $locked->public_id,
                    'personId' => $instructor->public_id,
                    'courseId' => $course->public_id,
                    'eventId' => $event->public_id,
                ]);

                return $locked;
            });
        } catch (TeachingOfferRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Withdraw an offer, by its own instructor alone: it ends as withdrawn. One ended already is answered
     * as it stands.
     *
     * @param  TeachingOffer  $offer  The offer.
     * @param  Person  $by  Who withdraws it.
     * @return TeachingOffer The offer, withdrawn or as it stands.
     *
     * @throws \LogicException For another person's offer, which the operation refuses first.
     */
    public function withdraw(TeachingOffer $offer, Person $by): TeachingOffer
    {
        if ($by->id !== $offer->person_id) {
            throw new \LogicException('Only the instructor who made an offer withdraws it: the operation refuses anyone else first.');
        }

        return $this->connections->connection()->transaction(function () use ($offer, $by): TeachingOffer {
            $locked = TeachingOffer::query()->whereKey($offer->id)->lockForUpdate()->firstOrFail();
            if ($locked->ended_as !== null) {
                return $locked;
            }
            $this->end($locked, TeachingOfferEnd::Withdrawn, ActedBy::person($by), null);
            $this->announceEnd(HookName::TeachingOfferWithdrawn, $locked);

            return $locked;
        });
    }

    /**
     * Decline an open offer, by an admin, with a reason its instructor is told.
     *
     * @param  TeachingOffer  $offer  The offer.
     * @param  ActedBy  $by  Who declines it: a person, or an integration key.
     * @param  string  $reason  Why, as the instructor reads it.
     * @return TeachingOffer|Refusal A refusal with code `offerEnded` for an offer ended already.
     */
    public function decline(TeachingOffer $offer, ActedBy $by, string $reason): TeachingOffer|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($offer, $by, $reason): TeachingOffer|Refusal {
            $locked = TeachingOffer::query()->whereKey($offer->id)->lockForUpdate()->firstOrFail();
            if ($locked->ended_as !== null) {
                return self::ended($locked, 'decline');
            }
            $this->end($locked, TeachingOfferEnd::Declined, $by, $reason);
            $this->announceEnd(HookName::TeachingOfferDeclined, $locked);

            return $locked;
        });
    }

    /**
     * Announce that an offer ended, withdrawn or declined.
     *
     * @param  HookName  $hook  The hook.
     * @param  TeachingOffer  $offer  The offer, locked.
     */
    private function announceEnd(HookName $hook, TeachingOffer $offer): void
    {
        $this->hooks->announce($hook, [
            'teachingOfferId' => $offer->public_id,
            'personId' => (string) Person::query()->whereKey($offer->person_id)->value('public_id'),
            'courseId' => (string) Course::query()->whereKey($offer->course_id)->value('public_id'),
        ]);
    }

    /**
     * End as withdrawn the later of two open offers for one course, or for one class, that a merge would
     * leave on one person, so the person kept holds one (MEM-14): inside the merge's transaction, before the
     * people move.
     *
     * @param  Person  $from  The person merged away.
     * @param  Person  $to  The person kept.
     */
    public function beforeMerge(Person $from, Person $to): void
    {
        $kept = TeachingOffer::query()->where('person_id', $to->id)->whereNull('ended_at')->get()->all();
        foreach (TeachingOffer::query()->where('person_id', $from->id)->whereNull('ended_at')->orderBy('id')->get()->all() as $offer) {
            foreach ($kept as $other) {
                if ($other->course_id === $offer->course_id && $other->event_id === $offer->event_id) {
                    $this->end($other->id > $offer->id ? $other : $offer, TeachingOfferEnd::Withdrawn, ActedBy::system(), null);
                }
            }
        }
    }

    /**
     * End an offer once, with how, by whom and why.
     *
     * @param  TeachingOffer  $offer  The offer, locked.
     * @param  TeachingOfferEnd  $as  How it ends.
     * @param  ActedBy  $by  Who ended it: a person, an integration key, or the system.
     * @param  ?string  $reason  An admin's reason; null for none.
     */
    private function end(TeachingOffer $offer, TeachingOfferEnd $as, ActedBy $by, ?string $reason): void
    {
        $offer->ended_at = CarbonImmutable::instance($this->days->now());
        $offer->ended_as = $as;
        $offer->fill($this->keyColumns->columns($by, 'teaching_offers', 'ended'));
        $offer->end_reason = $reason;
        $offer->save();
        $this->log->info('An offer to teach ended', ['teachingOfferId' => $offer->public_id, 'as' => $as->value]);
    }

    /**
     * Take the lock of one person's offers for the rest of the transaction.
     *
     * @param  int  $personKey  The person's row key.
     *
     * @throws \RuntimeException When another act did not let go in time.
     */
    private function lockPerson(int $personKey): void
    {
        if (! $this->locks->takeForTransaction(self::PERSON_LOCK.$personKey, self::LOCK_WAIT_SECONDS, $this->connections->connection())) {
            throw new \RuntimeException('Another act on the person\'s offers to teach did not finish in time.');
        }
    }

    /**
     * A refusal of the making of the class, with each field named as this call names it.
     *
     * @param  Refusal  $refusal  The refusal.
     */
    private static function asSent(Refusal $refusal): Refusal
    {
        $names = ['place.areaId' => 'areaId', 'meetings' => 'startsAt', 'meetings.0.startsAt' => 'startsAt', 'meetings.0.endsAt' => 'endsAt'];
        $fields = [];
        foreach ($refusal->fields as $field => $words) {
            $fields[$names[$field] ?? $field] = $words;
        }

        return new Refusal($refusal->code, $refusal->message, $refusal->devMessage, $fields, $refusal->permission, $refusal->audience, $refusal->certifications, $refusal->checkIn);
    }

    /**
     * The refusal of the first start offered that is not later than now, is more than
     * {@see ClassScheduling::MOST_DAYS_AHEAD} days ahead, as an instructor's own scheduling is bounded
     * (EVT-11), or is the same second as one before it, compared as moments kept to the second; null
     * where none is.
     *
     * @param  list<\DateTimeImmutable>  $starts  The starts, in the order sent.
     * @param  \DateTimeImmutable  $now  The moment now.
     */
    private static function startsRefused(array $starts, \DateTimeImmutable $now): ?Refusal
    {
        $latest = $now->modify('+'.ClassScheduling::MOST_DAYS_AHEAD.' days');
        $seen = [];
        foreach ($starts as $index => $start) {
            if ($start <= $now) {
                return StandardRefusals::malformed(["starts.{$index}" => 'The start time must be in the future.'], 'A start offered is not later than now.');
            }
            if ($start > $latest) {
                return StandardRefusals::malformed(["starts.{$index}" => 'You can offer a date at most a year ahead.'], 'A start offered is more than '.ClassScheduling::MOST_DAYS_AHEAD.' days ahead.');
            }
            // Compared as an offer keeps its starts, to the second.
            $moment = $start->format('U');
            if (in_array($moment, $seen, true)) {
                return StandardRefusals::malformed(["starts.{$index}" => 'You gave this date already.'], 'A start offered is the same second as one before it.');
            }
            $seen[] = $moment;
        }

        return null;
    }

    /**
     * The refusal of a person who is not on the course's list of instructors.
     *
     * @param  Course  $course  The course.
     */
    private static function notInstructor(Course $course): Refusal
    {
        return new Refusal(RefusalCode::NotCourseInstructor, "You can't offer to teach {$course->name}. Only its instructors can.", 'The person is not on the list of instructors of the course.');
    }

    /**
     * The refusal of a second open offer.
     *
     * @param  bool  $forClass  Whether it is for a class, and not the course itself.
     */
    private static function alreadyOffered(bool $forClass): Refusal
    {
        return new Refusal(RefusalCode::AlreadyOffered, 'You have offered to teach this already. An admin will answer your offer.', 'The person has an open offer for it.', [$forClass ? 'eventId' : 'courseId' => 'Offered already.']);
    }

    /**
     * The refusal of accepting or declining an offer that ended.
     *
     * @param  TeachingOffer  $offer  The offer.
     * @param  'accept'|'decline'  $act  What was asked.
     */
    private static function ended(TeachingOffer $offer, string $act = 'accept'): Refusal
    {
        $status = TeachingOfferStatus::of($offer->ended_as)->value;

        return new Refusal(RefusalCode::OfferEnded, "You can't {$act} this offer. It was {$status} already.", 'The offer ended already.');
    }
}
