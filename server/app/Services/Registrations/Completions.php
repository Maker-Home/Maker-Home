<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Certifications\ClassCertifications;
use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\RegistrationState;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\EarnedCertification;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Services\Events\EventDays;
use App\Services\Events\EventRepository;
use App\Services\IntegrationKeys\ResponsiblePerson;
use App\Support\ActedBy;
use App\Support\Certifications\ClassCertification;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * Who completed a class, and what they earned (docs/design.md EVT-10, CERT-3, CERT-7): the one writer of a
 * registration's mark of completion and of its {@see EarnedCertification} rows. The mark is set on a
 * registration confirmed and checked in at a meeting, with the certifications its course grants that the
 * person earned, all of them where none is named, and it takes effect when attendance is submitted. A mark
 * is refused while the person does not meet every requirement of each certification the class's course
 * grants, whatever it says was earned, an empty list among them, as the grant itself
 * asks it (CERT-15, EVT-10). Nobody
 * marks their own registration but an admin who manages events, and an integration key, which acts within
 * its maker's authority, marks its maker's on the same terms. A mark stands only while a check-in does:
 * removing the last one clears it ({@see unmark()}). Once attendance is submitted only an admin who manages
 * events changes a mark, and one they set takes effect at once with everything the registration earned;
 * a mark cleared revokes nothing. Each change takes the event's row for share and then the
 * registration's for update, in the one order every mark keeps ({@see CheckIns}), so a mark and a
 * submission take turns and the mark reads the submission as it stands. Taking effect grants each certification earned with the class as its source,
 * through the certifications part's own grant, and the first time it takes effect for a registration it
 * announces `registration.completed` and renews each certification the person holds that the class's
 * course refreshes. What a grant refuses for one person is logged and stops nothing else. A person who came
 * and did not finish is marked Did not complete instead, with a note, and is granted nothing
 * ({@see setIncomplete()}); a registration carries one mark or the other, never both.
 */
final readonly class Completions
{
    /** The field of the certifications earned. */
    public const string FIELD = 'certificationIds';

    /**
     * The refusal of a mark of completion of a person checked in at no meeting of the class: the one sentence,
     * which the practice class answers too (docs/design.md EVT-48).
     */
    public static function notCheckedIn(): Refusal
    {
        return new Refusal(RefusalCode::NotCheckedIn, 'This person is not checked in at any meeting of the class. Check them in first.', 'The registration is checked in at no meeting.');
    }

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each change runs in. Its default connection is asked at each call.
     * @param  EventDays  $days  The moment now.
     * @param  ClassCertifications  $certifications  What a course grants and refreshes, and the grant.
     * @param  HookAnnouncer  $hooks  Announces a completion that takes effect.
     * @param  LoggerInterface  $log  Where a grant refused is told.
     * @param  ResponsiblePerson  $responsible  The maker of a key that marks, whose own registration it is refused.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private EventDays $days,
        private ClassCertifications $certifications,
        private HookAnnouncer $hooks,
        private LoggerInterface $log,
        private ResponsiblePerson $responsible,
    ) {}

    /**
     * Mark a registration completed.
     *
     * @param  Registration  $registration  The registration the path names.
     * @param  ?list<string>  $certificationIds  The certifications earned, among those its course grants; null for all of them.
     * @param  ActedBy  $by  Who marks it: a person, or an integration key.
     * @param  bool  $asManager  Whether the caller manages events.
     * @return Registration|Refusal A refusal: `ownRegistration`; `attendanceSubmitted`;
     *                              `registrationNotValid` for one not confirmed; `notCheckedIn`;
     *                              `unknownReference` naming the certification; `requirementsNotMet`
     *                              naming each certification the course grants whose requirements the
     *                              person does not meet, with what is missing, whatever the mark names (CERT-15).
     */
    public function set(Registration $registration, ?array $certificationIds, ActedBy $by, bool $asManager): Registration|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($registration, $certificationIds, $by, $asManager): Registration|Refusal {
            $event = CheckIns::lockedEvent($registration->event_id);
            $locked = Registration::query()->whereKey($registration->id)->lockForUpdate()->firstOrFail();
            $refusal = $this->ownRefusal($locked, $by, $asManager) ?? CheckIns::submittedRefusal($event, $asManager);
            if ($refusal !== null) {
                return $refusal;
            }
            if ($locked->state() !== RegistrationState::Confirmed) {
                return CheckIns::notValid('That registration is not confirmed, so it is not marked completed.');
            }
            if (! EventCheckIn::query()->where('event_registration_id', $locked->id)->whereNotNull('checked_in_at')->exists()) {
                return self::notCheckedIn();
            }
            $granted = $event->course_id === null ? [] : $this->certifications->listGrantedByCourse($event->course_id);
            $earned = [];
            if ($certificationIds === null) {
                $earned = array_map(static fn (ClassCertification $certification): int => $certification->key, $granted);
            } else {
                foreach ($certificationIds as $index => $id) {
                    $found = array_values(array_filter($granted, static fn (ClassCertification $certification): bool => $certification->id->value === $id));
                    if ($found === []) {
                        return EventRepository::unknown(self::FIELD.".{$index}", 'It is not a certification this class\'s course grants.');
                    }
                    $earned[] = $found[0]->key;
                }
            }
            // Completed means every requirement met, of every certification the course grants, whatever the mark names.
            $needed = $this->certifications->checkRequirements(Person::query()->whereKey($locked->person_id)->firstOrFail(), array_map(static fn (ClassCertification $certification): int => $certification->key, $granted));
            if ($needed !== null) {
                return $needed;
            }
            $had = [];
            foreach (EarnedCertification::query()->where('event_registration_id', $locked->id)->orderBy('id')->get()->all() as $row) {
                if (! in_array($row->certification_id, $earned, true)) {
                    $row->delete();

                    continue;
                }
                $had[] = $row->certification_id;
            }
            foreach (array_values(array_diff($earned, $had)) as $key) {
                (new EarnedCertification(['event_registration_id' => $locked->id, 'certification_id' => $key]))->save();
            }
            if ($locked->completed_at === null) {
                $locked->completed_at = CarbonImmutable::instance($this->days->now());
                $locked->not_completed_at = null;
                $locked->completion_note = null;
                $locked->save();
            }
            if ($event->attendance_submitted_at !== null) {
                $this->takeEffect($locked, $event, $earned, $by);
            }

            return $locked;
        });
    }

    /**
     * Mark a registration Did not complete, with the instructor's note (EVT-10): the person came and did not
     * finish, and is granted nothing of the course. A mark of completion it replaces is cleared with what it
     * earned, and after submission that revokes nothing, as clearing does. Nothing is asked of the
     * certifications, since none is granted, and a note set again replaces the note.
     *
     * @param  Registration  $registration  The registration the path names.
     * @param  string  $note  Why, and what is left to do, for whoever teaches them next.
     * @param  ActedBy  $by  Who marks it: a person, or an integration key.
     * @param  bool  $asManager  Whether the caller manages events.
     * @return Registration|Refusal A refusal: `ownRegistration`; `attendanceSubmitted`;
     *                              `registrationNotValid` for one not confirmed; `notCheckedIn`.
     */
    public function setIncomplete(Registration $registration, string $note, ActedBy $by, bool $asManager): Registration|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($registration, $note, $by, $asManager): Registration|Refusal {
            $event = CheckIns::lockedEvent($registration->event_id);
            $locked = Registration::query()->whereKey($registration->id)->lockForUpdate()->firstOrFail();
            $refusal = $this->ownRefusal($locked, $by, $asManager) ?? CheckIns::submittedRefusal($event, $asManager);
            if ($refusal !== null) {
                return $refusal;
            }
            if ($locked->state() !== RegistrationState::Confirmed) {
                return CheckIns::notValid('That registration is not confirmed, so it is not marked.');
            }
            if (! EventCheckIn::query()->where('event_registration_id', $locked->id)->whereNotNull('checked_in_at')->exists()) {
                return self::notCheckedIn();
            }
            foreach (EarnedCertification::query()->where('event_registration_id', $locked->id)->get()->all() as $row) {
                $row->delete();
            }
            $locked->completed_at = null;
            if ($locked->not_completed_at === null) {
                $locked->not_completed_at = CarbonImmutable::instance($this->days->now());
            }
            $locked->completion_note = $note;
            $locked->save();

            return $locked;
        });
    }

    /**
     * Clear a registration's mark, completed or Did not complete, and what it earned. After submission it revokes nothing.
     *
     * @param  Registration  $registration  The registration the path names.
     * @param  ActedBy  $by  Who clears it: a person, or an integration key.
     * @param  bool  $asManager  Whether the caller manages events.
     * @return Registration|Refusal A refusal: `ownRegistration`; `attendanceSubmitted`.
     */
    public function clear(Registration $registration, ActedBy $by, bool $asManager): Registration|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($registration, $by, $asManager): Registration|Refusal {
            $event = CheckIns::lockedEvent($registration->event_id);
            $locked = Registration::query()->whereKey($registration->id)->lockForUpdate()->firstOrFail();
            $refusal = $this->ownRefusal($locked, $by, $asManager) ?? CheckIns::submittedRefusal($event, $asManager);
            if ($refusal !== null) {
                return $refusal;
            }
            $this->unmark($locked);

            return $locked;
        });
    }

    /**
     * Clear a registration's mark, completed or Did not complete, and what it earned, inside the caller's
     * transaction, with its row taken for update already: by a second tap, or because its last check-in was
     * removed, since either mark says the person came.
     *
     * @param  Registration  $locked  The registration, taken for update.
     */
    public function unmark(Registration $locked): void
    {
        foreach (EarnedCertification::query()->where('event_registration_id', $locked->id)->get()->all() as $row) {
            $row->delete();
        }
        if ($locked->completed_at !== null || $locked->not_completed_at !== null) {
            $locked->completed_at = null;
            $locked->not_completed_at = null;
            $locked->completion_note = null;
            $locked->save();
        }
    }

    /**
     * Give effect to a registration's completion, inside the caller's transaction: grant each certification
     * earned, the grant refusing what the person holds already, and the first time it takes effect for the
     * registration announce it and renew what the course refreshes.
     *
     * @param  Registration  $registration  The registration, marked completed, under its event's row taken by the caller.
     * @param  Event  $event  Its event.
     * @param  list<int>  $earned  The row keys of the certifications it earned.
     * @param  ActedBy  $by  Who submitted, or marked it after: a person, or an integration key.
     */
    public function takeEffect(Registration $registration, Event $event, array $earned, ActedBy $by): void
    {
        $person = Person::query()->whereKey($registration->person_id)->firstOrFail();
        $first = $registration->completion_took_effect_at === null;
        if ($first) {
            $registration->completion_took_effect_at = CarbonImmutable::instance($this->days->now());
            $registration->save();
            $this->hooks->announce(HookName::RegistrationCompleted, [
                'eventRegistrationId' => $registration->public_id,
                'eventId' => $event->public_id,
                'personId' => $person->public_id,
            ]);
        }
        foreach ($earned as $key) {
            $granted = $this->certifications->grantForClass($person, $key, $event->id, $by);
            if ($granted instanceof Refusal) {
                $this->log->warning('A certification earned in a class was not granted.', ['eventId' => $event->public_id, 'eventRegistrationId' => $registration->public_id, 'code' => $granted->codeText()]);
            }
        }
        if ($first && $event->course_id !== null) {
            foreach ($this->certifications->listRefreshedByCourse($event->course_id) as $refreshed) {
                if (! in_array($refreshed->key, $earned, true)) {
                    $this->certifications->renewForClass($person, $refreshed->key, $event->id, $by);
                }
            }
        }
    }

    /**
     * The refusal of a mark of the caller's own registration, where the caller does not manage events: a
     * person's own, or for an integration key its maker's, as the person kept where the maker was merged.
     *
     * @param  Registration  $registration  The registration.
     * @param  ActedBy  $by  The caller: a person, or an integration key.
     * @param  bool  $asManager  Whether the caller manages events.
     */
    private function ownRefusal(Registration $registration, ActedBy $by, bool $asManager): ?Refusal
    {
        if ($asManager) {
            return null;
        }
        $own = $this->responsible->of($by);

        return $own !== null && $registration->person_id === $own->id
            ? new Refusal(RefusalCode::OwnRegistration, 'An events admin marks your own completion.', 'The registration is the caller\'s own, and only a caller who manages events marks it.')
            : null;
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
