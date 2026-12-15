<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Models\Purchases\Purchase;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionTermsReader;
use App\Support\Sessions\RegistrationTerms;

/**
 * The terms that hold for each registration (docs/design.md EVT-7, EVT-8, P6): the session's own, except that
 * a registration whose seat was taken before the session's last move after it was published gives back
 * everything to a cancel until the session, as moved, starts, and a registration of a canceled session gives
 * back everything to a cancel at any moment, whoever cancels it. A seat is taken when its registration is
 * made, or, for a registration a purchase made, when that purchase was opened. Worked out from those
 * moments each time it is asked for a registration that is live. A registration canceled already is judged
 * by the terms as they stood when it was canceled: the cancel writes the moment its full refund then ran to
 * ({@see Registration::$full_refund_until}), since a session keeps only its last move and its times as
 * they stand now, and that moment is its deadline from then on, whatever the session does afterwards. One
 * canceled before that moment was kept is judged as before it: the session's own terms for a cancel made
 * before the last move, and those worked out from the moments otherwise. Every place that works out what a
 * cancel gives back, whether a cancel came in time, or whether a person may cancel now, asks it here. It
 * reads and never writes, in one statement for any number.
 */
final readonly class RegistrationTermsReader
{
    /**
     * @param  SessionTermsReader  $terms  The one reader of a session's terms.
     */
    public function __construct(private SessionTermsReader $terms) {}

    /**
     * The terms of each registration.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @param  array<int, Session>  $sessions  Their sessions, by row key.
     * @return array<int, RegistrationTerms> By the registrations' row keys.
     *
     * @throws \LogicException When a registration's session is not given.
     */
    public function of(array $registrations, array $sessions): array
    {
        $opened = $this->purchasesOpenedAt($registrations);
        $terms = [];
        foreach ($registrations as $registration) {
            $session = $sessions[$registration->session_id] ?? null;
            if ($session === null) {
                throw new \LogicException('The terms of a registration are asked with its event.');
            }
            $canceledAt = $registration->canceled_at?->toDateTimeImmutable();
            $movedAt = $session->moved_at?->toDateTimeImmutable();
            $seatTakenAt = $registration->purchase_id === null ? null : ($opened[$registration->purchase_id] ?? null);
            $inTheMove = $canceledAt === null || $movedAt === null || $canceledAt >= $movedAt;
            $held = $this->terms->termsOf($session, $inTheMove ? ($seatTakenAt ?? $registration->created_at->toDateTimeImmutable()) : null);
            $sessionCanceledAt = $session->canceled_at?->toDateTimeImmutable();
            $inTheCancel = $sessionCanceledAt !== null && ($canceledAt === null || $canceledAt >= $sessionCanceledAt);
            $held = $inTheCancel ? $held->givingEverything() : $held;
            $kept = $registration->full_refund_until?->toDateTimeImmutable();
            $terms[$registration->id] = $canceledAt !== null && $kept !== null
                ? new RegistrationTerms($held->closesAt, $kept, $held->startsAt, $held->cancelHoursBefore, $held->cancellationFeePercent, $held->byTheOrganization, $held->closesHoursBefore)
                : $held;
        }

        return $terms;
    }

    /**
     * When each purchase that made one of the registrations was opened.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, \DateTimeImmutable> By the purchases' row keys.
     */
    private function purchasesOpenedAt(array $registrations): array
    {
        $keys = array_values(array_unique(array_filter(array_map(static fn (Registration $registration): ?int => $registration->purchase_id, $registrations), static fn (?int $key): bool => $key !== null)));
        if ($keys === []) {
            return [];
        }
        $opened = [];
        foreach (Purchase::query()->whereKey($keys)->get(['id', 'created_at'])->all() as $purchase) {
            $opened[$purchase->id] = $purchase->created_at->toDateTimeImmutable();
        }

        return $opened;
    }
}
