<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Models\Certifications\Certification;
use App\Models\Events\Event;
use App\Models\Registrations\Registration;

/**
 * A registration of a person with what the rule of a certification on its way reads of it (docs/design.md
 * CERT-5): its event, when that event's first meeting starts and its last ends, and what its person was
 * marked as having earned there. It is worked out when asked and never stored (P6).
 */
final readonly class ClassSeat
{
    /**
     * @param  Registration  $registration  The registration.
     * @param  Event  $event  Its event.
     * @param  ?\DateTimeImmutable  $firstStart  When the event's first meeting starts; null for an event with none.
     * @param  ?\DateTimeImmutable  $lastEnd  When its last meeting ends; null for an event with none.
     * @param  list<int>  $earned  The row keys of the certifications its person was marked as having earned there.
     */
    public function __construct(
        public Registration $registration,
        public Event $event,
        public ?\DateTimeImmutable $firstStart,
        public ?\DateTimeImmutable $lastEnd,
        public array $earned,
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
     * not canceled and confirmed, its class is not canceled and is of the course that grants it, a class
     * other than the later one, its last meeting ends before the later one's first starts, and its
     * attendance is not submitted, or is submitted with its person marked as having earned it.
     *
     * @param  Certification  $certification  The certification, which its granting course names.
     * @param  Event  $laterEvent  The later class.
     * @param  ?\DateTimeImmutable  $laterStart  When its first meeting starts; null for one with none.
     */
    public function gives(Certification $certification, Event $laterEvent, ?\DateTimeImmutable $laterStart): bool
    {
        return $this->live() && $this->wouldGive($certification, $laterEvent, $laterStart) && ($this->event->attendance_submitted_at === null || $this->earnedHere($certification));
    }

    /**
     * When this seat stopped being able to give a certification before a later class starts, where it
     * once could: when it or its class was canceled, or its attendance was submitted without its person
     * marked as having earned it, the first of them; null where it still gives it, or never could.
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
            $this->earnedHere($certification) ? null : $this->event->attendance_submitted_at?->toDateTimeImmutable(),
        ]));

        return $moments === [] ? null : min($moments);
    }

    /**
     * Whether its attendance was submitted without its person marked as having earned a certification,
     * where it would otherwise give it before a later class starts.
     *
     * @param  Certification  $certification  The certification.
     * @param  Event  $laterEvent  The later class.
     * @param  ?\DateTimeImmutable  $laterStart  When its first meeting starts; null for one with none.
     */
    public function missed(Certification $certification, Event $laterEvent, ?\DateTimeImmutable $laterStart): bool
    {
        return $this->live() && $this->wouldGive($certification, $laterEvent, $laterStart) && $this->event->attendance_submitted_at !== null && ! $this->earnedHere($certification);
    }

    /**
     * Whether it was confirmed in a class of the course that grants a certification, a class other than
     * the later one, whose last meeting ends before the later one's first starts.
     *
     * @param  Certification  $certification  The certification.
     * @param  Event  $laterEvent  The later class.
     * @param  ?\DateTimeImmutable  $laterStart  When its first meeting starts; null for one with none.
     */
    private function wouldGive(Certification $certification, Event $laterEvent, ?\DateTimeImmutable $laterStart): bool
    {
        return $this->registration->confirmed_at !== null
            && $certification->course_id !== null
            && $this->event->course_id === $certification->course_id
            && $this->event->id !== $laterEvent->id
            && $this->lastEnd !== null
            && $laterStart !== null
            && $this->lastEnd < $laterStart;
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
