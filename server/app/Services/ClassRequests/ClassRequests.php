<?php

declare(strict_types=1);

namespace App\Services\ClassRequests;

use App\Contracts\HookAnnouncer;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\ClassRequests\ClassRequestEnd;
use App\Enums\ClassRequests\ClassRequestsFrom;
use App\Enums\ClassRequests\TimeOfDay;
use App\Enums\ClassRequests\Weekday;
use App\Enums\Events\EventAudience;
use App\Http\Middleware\ResolveInputIds;
use App\Jobs\ClassRequests\SendClassRequestNotice;
use App\Models\ClassRequests\ClassRequest;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Courses\Courses;
use App\Services\Events\EventDays;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\ClassRequests\ClassRequestAsk;
use App\Support\ClassRequests\ClassRequestChange;
use App\Support\ClassRequests\ClassRequestSettings;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;

/**
 * Class requests (docs/design.md EVT-17): the one place a request is made, changed and ended. A person
 * asks for a course, or suggests a class that does not exist yet; asking is refused while a class of the
 * course is coming, since the person registers or joins its waitlist instead. One open request is held for
 * a person and a course. When a class of the course is published, every open request for it ends as
 * scheduled, in the publishing's own listener, and its person is told at once; a class canceled opens
 * again the requests it ended. Each act on one person's requests runs under that person's lock.
 */
final readonly class ClassRequests
{
    /** The most suggestions one person has open and not yet put under a course. */
    public const int MOST_OPEN_SUGGESTIONS = 5;

    /** The lock of one person's requests, before the person's row key. */
    private const string PERSON_LOCK = 'classRequests.person.';

    /** How long to wait for that lock, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  ClassRequestReader  $reader  The requests and the coming classes.
     * @param  Courses  $courses  Finds a course by its id.
     * @param  HookAnnouncer  $hooks  Announces each request made, scheduled and closed.
     * @param  Dispatcher  $jobs  Pushes the notices.
     * @param  SettingsReader  $settings  Who may ask.
     * @param  EventDays  $days  The time now.
     * @param  NamedLock  $locks  The lock of one person's requests.
     * @param  KeyColumns  $keyColumns  Writes who ended a request, the integration key's column once it is there.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ClassRequestReader $reader,
        private Courses $courses,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private SettingsReader $settings,
        private EventDays $days,
        private NamedLock $locks,
        private KeyColumns $keyColumns,
        private LoggerInterface $log,
    ) {}

    /**
     * Ask for a course to be scheduled, or suggest a class, under the person's lock.
     *
     * @param  Person  $person  Who asks, for themselves.
     * @param  ClassRequestAsk  $ask  What they ask for.
     * @param  ?Refusal  $notMember  Null for a person who is a member now; for anyone else, the refusal
     *                               with code `audienceExcludes` that names the members.
     * @return ClassRequest|Refusal A refusal: `audienceExcludes` for a person who is not a member where the
     *                              setting lets only members ask, or the course is for members;
     *                              `unknownReference` naming `courseId` for a course not found or retired;
     *                              `classScheduled` while a class of the course is coming;
     *                              `alreadyRequested` where the person has an open request for it;
     *                              `overLimit` past the open suggestions one person may have;
     *                              `unknownReference` naming `suggestion.areaId` for an area not found or
     *                              retired.
     *
     * @throws \RuntimeException When another act on the person's requests did not finish in time.
     */
    public function request(Person $person, ClassRequestAsk $ask, ?Refusal $notMember): ClassRequest|Refusal
    {
        $asker = $this->askerRefusal($notMember);
        if ($asker !== null) {
            return $asker;
        }
        if ($ask->courseId === null && ($ask->areaUnknown || $ask->area?->retired_at !== null)) {
            return ResolveInputIds::unknown('suggestion.areaId');
        }
        try {
            return $this->connections->connection()->transaction(function () use ($person, $ask, $notMember): ClassRequest|Refusal {
                $this->lockPerson($person->id);
                $course = null;
                if ($ask->courseId !== null) {
                    $course = $this->courses->record($ask->courseId);
                    $refusal = $this->courseAskRefusal(
                        $notMember,
                        $course,
                        $course !== null && $this->reader->comingClassOf($course->id) !== null,
                        $course !== null && $this->reader->openFor($person->id, $course->id) !== null,
                    );
                    if ($refusal !== null) {
                        return $refusal;
                    }
                } elseif ($this->reader->openSuggestionCount($person->id) >= self::MOST_OPEN_SUGGESTIONS) {
                    $over = StandardRefusals::overLimit();

                    return new Refusal($over->code, 'You have '.self::MOST_OPEN_SUGGESTIONS.' suggestions waiting already. Withdraw one, or wait for an admin to answer them.', 'One person has at most '.self::MOST_OPEN_SUGGESTIONS.' open suggestions not yet put under a course.');
                }
                $request = new ClassRequest([
                    'person_id' => $person->id,
                    'course_id' => $course?->id,
                    'suggested_name' => $course === null ? $ask->suggestedName : null,
                    'suggested_description' => $course === null ? $ask->suggestedDescription : null,
                    'weekdays' => self::weekdayText($ask->weekdays),
                    'times_of_day' => self::timeText($ask->timesOfDay),
                    'ended_at' => null,
                    'ended_as' => null,
                    'ended_by_person_id' => null,
                    'end_reason' => null,
                    'event_id' => null,
                    'area_id' => $course === null ? $ask->area?->id : null,
                ]);
                $request->save();
                $this->hooks->announce(HookName::ClassRequestCreated, ['classRequestId' => $request->public_id, 'personId' => $person->public_id, 'courseId' => $course?->public_id, 'suggestion' => $course === null, 'areaId' => $course === null ? $ask->area?->public_id : null]);
                $this->log->info('A class was asked for', ['classRequestId' => $request->public_id, 'courseId' => $course?->public_id]);

                return $request;
            });
        } catch (UniqueConstraintViolationException) {
            return self::alreadyRequested();
        }
    }

    /**
     * Change a request's days and times, put a suggestion under a course and change the area it names, under its
     * person's lock. Only a caller who manages the request, and not only their own, puts a suggestion under a
     * course or changes its area; a steward of an area names only an area under their limits, and never none.
     *
     * @param  ClassRequest  $request  The request.
     * @param  ClassRequestChange  $change  What changes.
     * @param  bool  $byRole  Whether the caller manages the request, and not only their own.
     * @param  ?list<int>  $areaKeys  The row keys of the areas the caller may name; null for any.
     * @return ClassRequest|Refusal A refusal: `invalidArgument` naming `courseId` or `areaId` for a request that is no
     *                              suggestion; `permissionMissing` for a course or an area sent by a caller
     *                              who manages only their own, and for no area sent by a steward;
     *                              `unknownReference` naming `courseId` for a course not found or retired,
     *                              and naming `areaId` for an area not found, retired or not the caller's;
     *                              for an open request, `classScheduled` while a class of the course is
     *                              coming and `alreadyRequested` where its person has an open request for
     *                              the course.
     *
     * @throws \RuntimeException When another act on the person's requests did not finish in time.
     */
    public function change(ClassRequest $request, ClassRequestChange $change, bool $byRole, ?array $areaKeys = null): ClassRequest|Refusal
    {
        if (($change->courseId !== null || $change->areaSent) && ! $byRole) {
            return StandardRefusals::permissionMissing(Permission::EventsClassRequestEdit);
        }
        if ($change->areaSent) {
            if ($change->areaUnknown || $change->area?->retired_at !== null || ($areaKeys !== null && $change->area !== null && ! in_array($change->area->id, $areaKeys, true))) {
                return ResolveInputIds::unknown('areaId');
            }
            if ($areaKeys !== null && $change->area === null) {
                return StandardRefusals::permissionMissing(Permission::EventsClassRequestEdit);
            }
        }
        try {
            return $this->connections->connection()->transaction(function () use ($request, $change): ClassRequest|Refusal {
                $this->lockPerson($request->person_id);
                $locked = ClassRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
                if ($change->areaSent) {
                    if ($locked->suggested_name === null) {
                        return StandardRefusals::invalidArgument(['areaId' => 'Only a suggestion names an area.'], 'The request asks for a course, and names no area.');
                    }
                    $locked->area_id = $change->area?->id;
                }
                if ($change->courseId !== null) {
                    if ($locked->suggested_name === null) {
                        return StandardRefusals::invalidArgument(['courseId' => 'Only a suggestion is put under a course.'], 'The request asks for a course already, and its course does not change.');
                    }
                    $course = $this->openCourse($change->courseId);
                    if ($course === null) {
                        return self::unknownCourse();
                    }
                    if ($locked->ended_at === null && $locked->course_id !== $course->id) {
                        $refusal = $this->scheduleRefusal($this->reader->comingClassOf($course->id) !== null, $this->reader->openFor($locked->person_id, $course->id) !== null);
                        if ($refusal !== null) {
                            return $refusal;
                        }
                    }
                    $locked->course_id = $course->id;
                }
                if ($change->weekdays !== null) {
                    $locked->weekdays = self::weekdayText($change->weekdays);
                }
                if ($change->timesOfDay !== null) {
                    $locked->times_of_day = self::timeText($change->timesOfDay);
                }
                $locked->save();

                return $locked;
            });
        } catch (UniqueConstraintViolationException) {
            return self::alreadyRequested();
        }
    }

    /**
     * Withdraw a request: by its person it ends as withdrawn, and by an admin as closed, with a reason its
     * person is told. One ended already is answered as it stands.
     *
     * @param  ClassRequest  $request  The request.
     * @param  ActedBy  $by  Who withdraws it: a person, or an integration key, which is never the request's
     *                       own person and closes it as an admin does.
     * @param  ?string  $reason  An admin's reason; null from its person.
     * @return ClassRequest|Refusal A refusal with code `invalidArgument` naming `reason` for an admin who gives
     *                              none, or a person who gives one for their own request.
     *
     * @throws \RuntimeException When another act on the person's requests did not finish in time.
     */
    public function withdraw(ClassRequest $request, ActedBy $by, ?string $reason): ClassRequest|Refusal
    {
        $own = $by->person !== null && $by->person->id === $request->person_id;
        if ($own && $reason !== null) {
            return StandardRefusals::invalidArgument(['reason' => 'A reason is given only when an admin closes another person\'s request.'], 'A person withdraws their own request with no reason.');
        }
        if (! $own && $reason === null) {
            return StandardRefusals::invalidArgument(['reason' => 'Say why. The person is told.'], 'An admin closes another person\'s request with a reason.');
        }

        return $this->connections->connection()->transaction(function () use ($request, $by, $reason, $own): ClassRequest {
            $this->lockPerson($request->person_id);
            $locked = ClassRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($locked->ended_at !== null) {
                return $locked;
            }
            $this->end($locked, $own ? ClassRequestEnd::Withdrawn : ClassRequestEnd::Closed, $by, $own ? null : $reason, null);
            if (! $own) {
                $this->hooks->announce(HookName::ClassRequestClosed, ['classRequestId' => $locked->public_id, 'personId' => $this->personIdOf($locked), 'courseId' => $this->courseIdOf($locked)]);
                $this->jobs->dispatch(new SendClassRequestNotice(ClassRequestNotices::CLOSED, $locked->public_id));
            }

            return $locked;
        });
    }

    /**
     * End as scheduled every open request for the course of a class that was published, and tell each
     * person at once: the publishing's listener, in a transaction of its own. A class that is not a coming
     * class of a course ends nothing, nor does one whose requests were ended already.
     *
     * @param  Event  $event  The class published.
     * @return int How many requests it ended.
     */
    public function scheduled(Event $event): int
    {
        return $this->connections->connection()->transaction(function () use ($event): int {
            $locked = Event::query()->whereKey($event->id)->firstOrFail();
            if (! $this->reader->isComingClass($locked) || $locked->course_id === null) {
                return 0;
            }
            $ended = 0;
            foreach ($this->reader->openForCourse($locked->course_id) as $open) {
                $this->lockPerson($open->person_id);
                $request = ClassRequest::query()->whereKey($open->id)->lockForUpdate()->firstOrFail();
                if ($request->ended_at !== null) {
                    continue;
                }
                $this->end($request, ClassRequestEnd::Scheduled, ActedBy::system(), null, $locked->id);
                $this->hooks->announce(HookName::ClassRequestScheduled, ['classRequestId' => $request->public_id, 'personId' => $this->personIdOf($request), 'courseId' => $this->courseIdOf($request), 'eventId' => $locked->public_id]);
                $this->jobs->dispatch(new SendClassRequestNotice(ClassRequestNotices::SCHEDULED, $request->public_id));
                $ended++;
            }

            return $ended;
        });
    }

    /**
     * Open again each request a canceled class's publishing ended, in a transaction of its own: the
     * cancel's listener. A request is left as it is where its person has asked for the course again since.
     *
     * @param  Event  $event  The class canceled.
     * @return int How many requests it opened again.
     */
    public function reopen(Event $event): int
    {
        return $this->connections->connection()->transaction(function () use ($event): int {
            $opened = 0;
            foreach ($this->reader->scheduledBy($event) as $scheduled) {
                $this->lockPerson($scheduled->person_id);
                $request = ClassRequest::query()->whereKey($scheduled->id)->lockForUpdate()->firstOrFail();
                if ($request->ended_as !== ClassRequestEnd::Scheduled || $request->course_id === null || $this->reader->openFor($request->person_id, $request->course_id) !== null) {
                    continue;
                }
                $request->ended_at = null;
                $request->ended_as = null;
                $request->fill($this->keyColumns->columns(ActedBy::system(), 'class_requests', 'ended'));
                $request->event_id = null;
                $request->save();
                $this->log->info('A class request was opened again, as its class was canceled', ['classRequestId' => $request->public_id]);
                $opened++;
            }

            return $opened;
        });
    }

    /**
     * End as withdrawn the later of two open requests for one course that a merge would leave on one
     * person, so the person kept holds one (MEM-14): inside the merge's transaction, before the people move.
     *
     * @param  Person  $from  The person merged away.
     * @param  Person  $to  The person kept.
     */
    public function beforeMerge(Person $from, Person $to): void
    {
        $kept = ClassRequest::query()->where('person_id', $to->id)->whereNull('ended_at')->whereNotNull('course_id')->get()->keyBy('course_id');
        foreach (ClassRequest::query()->where('person_id', $from->id)->whereNull('ended_at')->whereNotNull('course_id')->orderBy('id')->get() as $request) {
            $other = $kept->get($request->course_id);
            if ($other instanceof ClassRequest) {
                $this->end($other->id > $request->id ? $other : $request, ClassRequestEnd::Withdrawn, ActedBy::system(), null, null);
            }
        }
    }

    /**
     * Why a person may not ask for a course now, or null where they may: the one decision asking for a
     * course is taken by, which a course's answer also gives its reader as whether they may ask, so the two
     * never differ. In order: `audienceExcludes` for a person who is not a member where the setting lets
     * only members ask; `unknownReference` naming `courseId` for a course not found or retired;
     * `audienceExcludes`, the refusal given, for a person who is not a member and a course for members;
     * `classScheduled` while a class of the course is coming; `alreadyRequested` where the person has an
     * open request for it.
     *
     * @param  ?Refusal  $notMember  Null for a person who is a member now; for anyone else, the refusal
     *                               with code `audienceExcludes` that names the members.
     * @param  ?Course  $course  The course; null for none on record.
     * @param  bool  $classComing  Whether a class of the course is coming ({@see ClassRequestReader::comingClassOf()}).
     * @param  bool  $requested  Whether the person has an open request for the course.
     */
    public function courseAskRefusal(?Refusal $notMember, ?Course $course, bool $classComing, bool $requested): ?Refusal
    {
        $asker = $this->askerRefusal($notMember);
        if ($asker !== null) {
            return $asker;
        }
        if ($course === null || $course->retired_at !== null) {
            return self::unknownCourse();
        }
        if ($course->audience === EventAudience::Members && $notMember !== null) {
            return $notMember;
        }

        return $this->scheduleRefusal($classComing, $requested);
    }

    /**
     * The refusal of a person who is not a member where the setting lets only members ask; null for
     * anyone else.
     *
     * @param  ?Refusal  $notMember  Null for a person who is a member now; for anyone else, the refusal
     *                               with code `audienceExcludes` that names the members.
     */
    private function askerRefusal(?Refusal $notMember): ?Refusal
    {
        if ($notMember !== null && $this->settings->text(ClassRequestSettings::CLASS_REQUESTS_FROM) === ClassRequestsFrom::Members->value) {
            return new Refusal(RefusalCode::AudienceExcludes, 'Only members can show interest in a class. A membership in good standing opens it.', 'The setting classRequestsFrom lets only members ask, and the person is not one now.', audience: $notMember->audience);
        }

        return null;
    }

    /**
     * The refusal of an open request for a course: `classScheduled` while a class of it is coming, and
     * `alreadyRequested` where the person has an open request for it.
     *
     * @param  bool  $classComing  Whether a class of the course is coming.
     * @param  bool  $requested  Whether the person has an open request for the course.
     */
    private function scheduleRefusal(bool $classComing, bool $requested): ?Refusal
    {
        if ($classComing) {
            return new Refusal(RefusalCode::ClassScheduled, 'A class of this course is scheduled. Register for it, or join its waitlist.', 'A published class of the course has not started yet.', ['courseId' => 'A class is scheduled.']);
        }
        if ($requested) {
            return self::alreadyRequested();
        }

        return null;
    }

    /**
     * A course offered now, by its public id; null for one not found or retired.
     *
     * @param  string  $courseId  Its public id.
     */
    private function openCourse(string $courseId): ?Course
    {
        $course = $this->courses->record($courseId);

        return $course === null || $course->retired_at !== null ? null : $course;
    }

    /**
     * End a request once, with how, by whom, why and the class that ended it.
     *
     * @param  ClassRequest  $request  The request, locked.
     * @param  ClassRequestEnd  $as  How it ends.
     * @param  ActedBy  $by  Who ended it: a person, an integration key, or the system.
     * @param  ?string  $reason  An admin's reason; null for none.
     * @param  ?int  $eventKey  The class that ended it; null for none.
     */
    private function end(ClassRequest $request, ClassRequestEnd $as, ActedBy $by, ?string $reason, ?int $eventKey): void
    {
        $request->ended_at = CarbonImmutable::instance($this->days->now());
        $request->ended_as = $as;
        $request->fill($this->keyColumns->columns($by, 'class_requests', 'ended'));
        $request->end_reason = $reason;
        $request->event_id = $eventKey;
        $request->save();
        $this->log->info('A class request ended', ['classRequestId' => $request->public_id, 'as' => $as->value]);
    }

    /**
     * Take the lock of one person's requests for the rest of the transaction.
     *
     * @param  int  $personKey  The person's row key.
     *
     * @throws \RuntimeException When another act did not let go in time.
     */
    private function lockPerson(int $personKey): void
    {
        if (! $this->locks->acquireForTransaction(self::PERSON_LOCK.$personKey, self::LOCK_WAIT_SECONDS, $this->connections->connection())) {
            throw new \RuntimeException('Another act on the person\'s class requests did not finish in time.');
        }
    }

    /**
     * The public id of a request's person.
     *
     * @param  ClassRequest  $request  The request.
     */
    private function personIdOf(ClassRequest $request): string
    {
        return (string) Person::query()->whereKey($request->person_id)->value('public_id');
    }

    /**
     * The public id of a request's course; null for a suggestion not yet put under one.
     *
     * @param  ClassRequest  $request  The request.
     */
    private function courseIdOf(ClassRequest $request): ?string
    {
        if ($request->course_id === null) {
            return null;
        }
        $id = Course::query()->whereKey($request->course_id)->value('public_id');

        return is_string($id) ? $id : null;
    }

    /**
     * The refusal of a course not found or retired.
     */
    private static function unknownCourse(): Refusal
    {
        return ResolveInputIds::unknown('courseId');
    }

    /**
     * The refusal of a second open request for one course.
     */
    private static function alreadyRequested(): Refusal
    {
        return new Refusal(RefusalCode::AlreadyRequested, 'You\'re already interested in this class. You\'ll be told if it is scheduled.', 'The person has an open request for the course.', ['courseId' => 'You\'re already interested.']);
    }

    /**
     * The days, in the order of the week, as stored.
     *
     * @param  list<Weekday>  $days  The days.
     */
    private static function weekdayText(array $days): string
    {
        $values = array_map(static fn (Weekday $day): string => $day->value, $days);

        return implode(',', array_values(array_filter(array_map(static fn (Weekday $day): string => $day->value, Weekday::cases()), static fn (string $day): bool => in_array($day, $values, true))));
    }

    /**
     * The times, in the order of the day, as stored.
     *
     * @param  list<TimeOfDay>  $times  The times.
     */
    private static function timeText(array $times): string
    {
        $values = array_map(static fn (TimeOfDay $time): string => $time->value, $times);

        return implode(',', array_values(array_filter(array_map(static fn (TimeOfDay $time): string => $time->value, TimeOfDay::cases()), static fn (string $time): bool => in_array($time, $values, true))));
    }
}
