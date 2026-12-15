<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Models\Certifications\Certification;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;

/**
 * A registration of a person with what the rule of a certification on its way reads of it (docs/design.md
 * CERT-5): its session, when that session starts and ends, what its person was
 * marked as having earned there, and whether its session was passed over for attendance. It is worked out
 * when asked and never stored (P6).
 */
final readonly class SessionSeat
{
    /** When the session starts. */
    public \DateTimeImmutable $start;

    /** When the session ends. */
    public \DateTimeImmutable $end;

    /**
     * @param  Registration  $registration  The registration.
     * @param  Session  $session  Its session.
     * @param  list<int>  $earned  The row keys of the certifications its person was marked as having earned there.
     * @param  bool  $passedOver  Whether its session was passed over for attendance, so none is ever due of it.
     */
    public function __construct(
        public Registration $registration,
        public Session $session,
        public array $earned,
        public bool $passedOver,
    ) {
        $this->start = $session->starts_at->toDateTimeImmutable();
        $this->end = $session->ends_at->toDateTimeImmutable();
    }

    /**
     * Whether neither the registration nor its session is canceled.
     */
    public function live(): bool
    {
        return $this->registration->canceled_at === null && $this->session->canceled_at === null;
    }

    /**
     * Whether this seat can still give a certification to its person before a later session starts: it is
     * not canceled, paid or not, its class is not canceled and is of the program that grants it, a class
     * other than the later one, it ends no later than the later one starts, its class was
     * not passed over for attendance, and its attendance is not submitted. Once it is submitted the seat
     * gives nothing: the certification itself answers, as for anyone, so one granted there and since
     * revoked, expired or lapsed is not passed. A class passed over for attendance gives nothing at all,
     * since no attendance will ever be due of it (MIG-23): a registration an import brought to a class
     * that had ended is never a certification on its way.
     *
     * @param  Certification  $certification  The certification, which its granting program names.
     * @param  Session  $laterSession  The later session.
     * @param  \DateTimeImmutable  $laterStart  When it starts.
     */
    public function gives(Certification $certification, Session $laterSession, \DateTimeImmutable $laterStart): bool
    {
        return $this->live() && ! $this->passedOver && $this->wouldGive($certification, $laterSession, $laterStart) && $this->session->attendance_submitted_at === null;
    }

    /**
     * When this seat stopped being able to give a certification before a later session starts, where it
     * once could: when it or its session was canceled, or its attendance was submitted, the first of them;
     * null where it still gives it, or never could.
     *
     * @param  Certification  $certification  The certification.
     * @param  Session  $laterSession  The later session.
     * @param  \DateTimeImmutable  $laterStart  When it starts.
     */
    public function lostAt(Certification $certification, Session $laterSession, \DateTimeImmutable $laterStart): ?\DateTimeImmutable
    {
        if (! $this->wouldGive($certification, $laterSession, $laterStart) || $this->gives($certification, $laterSession, $laterStart)) {
            return null;
        }
        $moments = array_values(array_filter([
            $this->registration->canceled_at?->toDateTimeImmutable(),
            $this->session->canceled_at?->toDateTimeImmutable(),
            $this->session->attendance_submitted_at?->toDateTimeImmutable(),
        ]));

        return $moments === [] ? null : min($moments);
    }

    /**
     * Whether its attendance was submitted without its person marked as having earned a certification,
     * where it would otherwise give it before a later session starts. A seat in a session passed over for
     * attendance gave nothing, so it missed nothing.
     *
     * @param  Certification  $certification  The certification.
     * @param  Session  $laterSession  The later session.
     * @param  \DateTimeImmutable  $laterStart  When it starts.
     */
    public function missed(Certification $certification, Session $laterSession, \DateTimeImmutable $laterStart): bool
    {
        return $this->live() && ! $this->passedOver && $this->wouldGive($certification, $laterSession, $laterStart) && $this->session->attendance_submitted_at !== null && ! $this->earnedHere($certification);
    }

    /**
     * Whether its person holds it, not canceled and whether or not it is paid, in a session of the program
     * that grants it but ends too late to give it: its class is not canceled or passed over for
     * attendance, its attendance is not submitted, and it ends after the later session starts. The refusal of the later session says so (EVT-12).
     *
     * @param  Certification  $certification  The certification, which its granting program names.
     * @param  Session  $laterSession  The later session.
     * @param  \DateTimeImmutable  $laterStart  When it starts.
     */
    public function endsTooLate(Certification $certification, Session $laterSession, \DateTimeImmutable $laterStart): bool
    {
        return $this->live() && ! $this->passedOver && $this->session->attendance_submitted_at === null
            && $this->ofGrantingProgram($certification, $laterSession)
            && $this->end > $laterStart;
    }

    /**
     * Whether it is in a session of the program that grants a certification, a class other than the later
     * one, which ends no later than the later one starts: a class that ends at the
     * very moment the later one starts gives it, so classes back to back count. Whether it is paid does
     * not matter.
     *
     * @param  Certification  $certification  The certification.
     * @param  Session  $laterSession  The later session.
     * @param  \DateTimeImmutable  $laterStart  When it starts.
     */
    private function wouldGive(Certification $certification, Session $laterSession, \DateTimeImmutable $laterStart): bool
    {
        return $this->ofGrantingProgram($certification, $laterSession)
            && $this->end <= $laterStart;
    }

    /**
     * Whether its class is of the program that grants a certification, and not the later session itself.
     *
     * @param  Certification  $certification  The certification.
     * @param  Session  $laterSession  The later session.
     */
    private function ofGrantingProgram(Certification $certification, Session $laterSession): bool
    {
        return $certification->program_id !== null
            && $this->session->program_id === $certification->program_id
            && $this->session->id !== $laterSession->id;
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
