<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Certifications\ClassCertifications;
use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\EventGround\RegistrationState;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\EarnedCertification;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Services\Events\EventBook;
use App\Services\Events\EventDays;
use App\Support\Certifications\ClassCertification;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

/**
 * Who completed a class, and what they earned (docs/design.md EVT-10, CERT-3, CERT-7): the one writer of a
 * registration's mark of completion and of its {@see EarnedCertification} rows. The mark is set on a
 * registration confirmed and checked in at a meeting, with the certifications its course grants that the
 * person earned, all of them where none is named, and it takes effect when attendance is submitted. Once
 * attendance is submitted only an admin who manages events changes a mark, and one they set takes effect
 * at once; a mark cleared revokes nothing. Taking effect announces `registration.completed`, grants each
 * certification earned with the class as its source, and renews each certification the person holds that
 * the class's course refreshes, all through the certifications part's own grant. What a grant refuses for
 * one person is logged and stops nothing else.
 */
final readonly class Completions
{
    /** The field of the certifications earned. */
    public const string FIELD = 'certificationIds';

    /**
     * @param  ConnectionInterface  $database  The transaction each change runs in.
     * @param  EventDays  $days  The moment now.
     * @param  ClassCertifications  $certifications  What a course grants and refreshes, and the grant.
     * @param  HookAnnouncer  $hooks  Announces a completion that takes effect.
     * @param  LoggerInterface  $log  Where a grant refused is told.
     */
    public function __construct(
        private ConnectionInterface $database,
        private EventDays $days,
        private ClassCertifications $certifications,
        private HookAnnouncer $hooks,
        private LoggerInterface $log,
    ) {}

    /**
     * Mark a registration completed.
     *
     * @param  Registration  $registration  The registration the path names.
     * @param  ?list<string>  $certificationIds  The certifications earned, among those its course grants; null for all of them.
     * @param  Person  $by  Who marks it.
     * @param  bool  $asManager  Whether the caller manages events.
     * @return Registration|Refusal A refusal: `attendanceSubmitted`; `registrationNotValid` for one not
     *                              confirmed; `notCheckedIn`; `unknownReference` naming the certification.
     */
    public function set(Registration $registration, ?array $certificationIds, Person $by, bool $asManager): Registration|Refusal
    {
        return $this->database->transaction(function () use ($registration, $certificationIds, $by, $asManager): Registration|Refusal {
            $locked = Registration::query()->whereKey($registration->id)->lockForUpdate()->firstOrFail();
            $event = Event::query()->whereKey($locked->event_id)->firstOrFail();
            $submitted = CheckIns::submittedRefusal($event, $asManager);
            if ($submitted !== null) {
                return $submitted;
            }
            if ($locked->state() !== RegistrationState::Confirmed) {
                return CheckIns::notValid('That registration is not confirmed, so it is not marked completed.');
            }
            if (! EventCheckIn::query()->where('event_registration_id', $locked->id)->whereNotNull('checked_in_at')->exists()) {
                return new Refusal(RefusalCode::NotCheckedIn, 'This person is not checked in at any meeting of the class. Check them in first.', 'The registration is checked in at no meeting.');
            }
            $granted = $event->course_id === null ? [] : $this->certifications->grantedBy($event->course_id);
            $earned = [];
            if ($certificationIds === null) {
                $earned = array_map(static fn (ClassCertification $certification): int => $certification->key, $granted);
            } else {
                foreach ($certificationIds as $index => $id) {
                    $found = array_values(array_filter($granted, static fn (ClassCertification $certification): bool => $certification->id->value === $id));
                    if ($found === []) {
                        return EventBook::unknown(self::FIELD.".{$index}", 'It is not a certification this class\'s course grants.');
                    }
                    $earned[] = $found[0]->key;
                }
            }
            $had = [];
            foreach (EarnedCertification::query()->where('event_registration_id', $locked->id)->orderBy('id')->get()->all() as $row) {
                if (! in_array($row->certification_id, $earned, true)) {
                    $row->delete();

                    continue;
                }
                $had[] = $row->certification_id;
            }
            $added = array_values(array_diff($earned, $had));
            foreach ($added as $key) {
                (new EarnedCertification(['event_registration_id' => $locked->id, 'certification_id' => $key]))->save();
            }
            $newlyCompleted = $locked->completed_at === null;
            if ($newlyCompleted) {
                $locked->completed_at = CarbonImmutable::instance($this->days->now());
                $locked->save();
            }
            if ($event->attendance_submitted_at !== null) {
                $this->takeEffect($locked, $event, $newlyCompleted ? $earned : $added, $by, $newlyCompleted);
            }

            return $locked;
        });
    }

    /**
     * Clear a registration's mark of completion, and what it earned. After submission it revokes nothing.
     *
     * @param  Registration  $registration  The registration the path names.
     * @param  bool  $asManager  Whether the caller manages events.
     * @return Registration|Refusal A refusal: `attendanceSubmitted`.
     */
    public function clear(Registration $registration, bool $asManager): Registration|Refusal
    {
        return $this->database->transaction(function () use ($registration, $asManager): Registration|Refusal {
            $locked = Registration::query()->whereKey($registration->id)->lockForUpdate()->firstOrFail();
            $submitted = CheckIns::submittedRefusal(Event::query()->whereKey($locked->event_id)->firstOrFail(), $asManager);
            if ($submitted !== null) {
                return $submitted;
            }
            foreach (EarnedCertification::query()->where('event_registration_id', $locked->id)->get()->all() as $row) {
                $row->delete();
            }
            if ($locked->completed_at !== null) {
                $locked->completed_at = null;
                $locked->save();
            }

            return $locked;
        });
    }

    /**
     * Give effect to a registration's completion, inside the caller's transaction: announce it where it is
     * new, grant each certification earned, and renew what the course refreshes where it is new.
     *
     * @param  Registration  $registration  The registration, marked completed.
     * @param  Event  $event  Its event.
     * @param  list<int>  $earned  The row keys of the certifications to grant.
     * @param  Person  $by  Who submitted, or marked it after.
     * @param  bool  $announced  Whether the completion is new, so it is announced and the refresher renews.
     */
    public function takeEffect(Registration $registration, Event $event, array $earned, Person $by, bool $announced): void
    {
        $person = Person::query()->whereKey($registration->person_id)->firstOrFail();
        if ($announced) {
            $this->hooks->announce(HookName::RegistrationCompleted, [
                'eventRegistrationId' => $registration->public_id,
                'eventId' => $event->public_id,
                'personId' => $person->public_id,
            ]);
        }
        foreach ($earned as $key) {
            $granted = $this->certifications->grantForClass($person, $key, $event->id, $by);
            if ($granted instanceof Refusal) {
                $this->log->info('A certification earned in a class was not granted.', ['eventId' => $event->public_id, 'eventRegistrationId' => $registration->public_id, 'code' => $granted->codeText()]);
            }
        }
        if ($announced && $event->course_id !== null) {
            foreach ($this->certifications->refreshedBy($event->course_id) as $refreshed) {
                if (! in_array($refreshed->key, $earned, true)) {
                    $this->certifications->renewForClass($person, $refreshed->key, $event->id, $by);
                }
            }
        }
    }

    /**
     * The certifications each of some registrations earned, by row key.
     *
     * @param  list<int>  $registrationKeys  The registrations' row keys.
     * @return array<int, list<int>> By registration; one with none is left out.
     */
    public function earnedOf(array $registrationKeys): array
    {
        $earned = [];
        if ($registrationKeys === []) {
            return $earned;
        }
        foreach (EarnedCertification::query()->whereIn('event_registration_id', $registrationKeys)->orderBy('id')->get()->all() as $row) {
            $earned[$row->event_registration_id][] = $row->certification_id;
        }

        return $earned;
    }
}
