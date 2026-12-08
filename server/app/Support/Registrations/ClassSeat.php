<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Models\Certifications\Certification;
use App\Models\Events\Event;
use App\Models\Registrations\Registration;

/**
 * A registration of a person with what the rule of a certification on its way reads of it (docs/design.md
 * CERT-5): its event, when that event's first meeting starts and its last ends, what its person was
 * marked as having earned there, and whether its event was passed over for attendance. It is worked out
 * when asked and never stored (P6).
 */
final readonly class ClassSeat
{
    /**
     * @param  Registration  $registration  The registration.
     * @param  Event  $event  Its event.
     * @param  ?\DateTimeImmutable  $firstStart  When the event's first meeting starts; null for an event with none.
     * @param  ?\DateTimeImmutable  $lastEnd  When its last meeting ends; null for an event with none.
     * @param  list<int>  $earned  The row keys of the certifications its person was marked as having earned there.
     * @param  bool  $passedOver  Whether its event was passed over for attendance, so none is ever due of it.
     */
    public function __construct(
        public Registration $registration,
        public Event $event,
        public ?\DateTimeImmutable $firstStart,
        public ?\DateTimeImmutable $lastEnd,
        public array $earned,
        public bool $passedOver,
    ) {}

    /**
     * Whether neither the registration nor its event is canceled.
     */
    public function live(): bool
    {
        return $this->registration->canceled_at === null && $this->event->canceled_at === null;
    }

    /**
     * Whether this seat can still give a certification to its person before a later class starts: it is
     * not canceled, paid or not, its class is not canceled and is of the course that grants it, a class
     * other than the later one, its last meeting ends no later than the later one's first starts, its class was
     * not passed over for attendance, and its attendance is not submitted. Once it is submitted the seat
     * gives nothing: the certification itself answers, as for anyone, so one granted there and since
     * revoked, expired or lapsed is not passed. A class passed over for attendance gives nothing at all,
     * since no attendance will ever be due of it (MIG-23): a registration an import brought to a class
     * that had ended is never a certification on its way.
     *
     * @param  Certification  $certification  The certification, which its granting course names.
     * @param  Event  $laterEvent  The later class.
     * @param  ?\DateTimeImmutable  $laterStart  When its first meeting starts; null for one with none.
     */
    public function gives(Certification $certification, Event $laterEvent, ?\DateTimeImmutable $laterStart): bool
    {
        return $this->live() && ! $this->passedOver && $this->wouldGive($certification, $laterEvent, $laterStart) && $this->event->attendance_submitted_at === null;
    }

    /**
     * When this seat stopped being able to give a certification before a later class starts, where it
     * once could: when it or its class was canceled, or its attendance was submitted, the first of them;
     * null where it still gives it, or never could.
     *
     * @param  Certification  $certification  The certification.
     * @param  Event  $laterEvent  The later class.
     * @param  ?\DateTimeImmutable  $laterStart  When its first meeting starts; null for one with none.
     */
    public function lostAt(Certification $certification, Event $laterEvent, ?\DateTimeImmutable $laterStart): ?\DateTimeImmutable
    {
        if (! $this->wouldGive($certification, $laterEvent, $laterStart) || $this->gives($certification, $laterEvent, $laterStart)) {
            return null;
        }
        $moments = array_values(array_filter([
            $this->registration->canceled_at?->toDateTimeImmutable(),
            $this->event->canceled_at?->toDateTimeImmutable(),
            $this->event->attendance_submitted_at?->toDateTimeImmutable(),
        ]));

        return $moments === [] ? null : min($moments);
    }

    /**
     * Whether its attendance was submitted without its person marked as having earned a certification,
     * where it would otherwise give it before a later class starts. A seat in an event passed over for
     * attendance gave nothing, so it missed nothing.
     *
     * @param  Certification  $certification  The certification.
     * @param  Event  $laterEvent  The later class.
     * @param  ?\DateTimeImmutable  $laterStart  When its first meeting starts; null for one with none.
     */
    public function missed(Certification $certification, Event $laterEvent, ?\DateTimeImmutable $laterStart): bool
    {
        return $this->live() && ! $this->passedOver && $this->wouldGive($certification, $laterEvent, $laterStart) && $this->event->attendance_submitted_at !== null && ! $this->earnedHere($certification);
    }

    /**
     * Whether its person holds it, not canceled and whether or not it is paid, in a class of the course
     * that grants it but meets too late to give it: its class is not canceled or passed over for
     * attendance, its attendance is not submitted, and its last meeting ends after the later class's
     * first starts. The refusal of the later class says so (EVT-12).
     *
     * @param  Certification  $certification  The certification, which its granting course names.
     * @param  Event  $laterEvent  The later class.
     * @param  ?\DateTimeImmutable  $laterStart  When its first meeting starts; null for one with none.
     */
    public function meetsTooLate(Certification $certification, Event $laterEvent, ?\DateTimeImmutable $laterStart): bool
    {
        return $this->live() && ! $this->passedOver && $this->event->attendance_submitted_at === null
            && $this->ofGrantingCourse($certification, $laterEvent)
            && $this->lastEnd !== null
            && $laterStart !== null
            && $this->lastEnd > $laterStart;
    }

    /**
     * Whether it is in a class of the course that grants a certification, a class other than the later
     * one, whose last meeting ends no later than the later one's first starts: a class that ends at the
     * very moment the later one starts gives it, so classes back to back count. Whether it is paid does
     * not matter.
     *
     * @param  Certification  $certification  The certification.
     * @param  Event  $laterEvent  The later class.
     * @param  ?\DateTimeImmutable  $laterStart  When its first meeting starts; null for one with none.
     */
    private function wouldGive(Certification $certification, Event $laterEvent, ?\DateTimeImmutable $laterStart): bool
    {
        return $this->ofGrantingCourse($certification, $laterEvent)
            && $this->lastEnd !== null
            && $laterStart !== null
            && $this->lastEnd <= $laterStart;
    }

    /**
     * Whether its class is of the course that grants a certification, and not the later class itself.
     *
     * @param  Certification  $certification  The certification.
     * @param  Event  $laterEvent  The later class.
     */
    private function ofGrantingCourse(Certification $certification, Event $laterEvent): bool
    {
        return $certification->course_id !== null
            && $this->event->course_id === $certification->course_id
            && $this->event->id !== $laterEvent->id;
    }

    /**
     * Whether its person was marked completed and as having earned a certification here.
     *
     * @param  Certification  $certification  The certification.
     */
    private function earnedHere(Certification $certification): bool
    {
        return $this->registration->completed_at !== null && in_array($certification->id, $this->earned, true);
    }
}
