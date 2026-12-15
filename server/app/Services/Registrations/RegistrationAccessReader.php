<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Access\AccessRegistrations;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Ledger\InvoiceLine;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\CheckIn;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SessionPass;
use App\Models\Sessions\Session;
use App\Services\Access\AccessDecision;
use App\Services\Ledger\LedgerReader;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRepository;
use App\Support\Access\RegistrationAccess;
use App\Support\Ledger\LineFigures;
use App\Support\PublicId;
use App\Support\Sessions\BookedArea;
use App\Support\Sessions\SessionAccess;
use App\Support\Sessions\TimeSpan;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The registrations as the access part reads them (docs/design.md EVT-33 to EVT-37, P5, P6): for a scan,
 * the registration a session pass is for, or the registrations of a person whose window could hold the
 * moment, each with its moments, its session's access, its session's start and end with its areas, the people
 * named to teach the class as they stand at the scan, and when one of those people checked it in, read in a
 * fixed number of statements; and for a session's access record, the passes of its registrations and the registration
 * each pass is for. A registration's address is proven by the press of the button in its confirmation,
 * where the purchase that made it was started by a person signed in, or where the person or their
 * guardian registered signed in, and by nothing else: a registration an admin made for a person is
 * proven by the press alone (EVT-4, EVT-34). A registration is refunded where everything paid for its
 * lines went back, by a refund on the ledger or by a void into credit, worked out when asked (EVT-35, P6).
 * It decides nothing, which {@see AccessDecision} does, and writes nothing.
 */
final readonly class RegistrationAccessReader implements AccessRegistrations
{
    /**
     * @param  SessionRepository  $sessions  The sessions, what they open and the areas they book.
     * @param  LedgerReader  $ledger  What was paid of a registration's lines and given back.
     * @param  SessionInstructors  $instructors  Who teaches each class.
     */
    public function __construct(private SessionRepository $sessions, private LedgerReader $ledger, private SessionInstructors $instructors) {}

    /**
     * The registration a session pass is for, whatever state it is in.
     *
     * @param  int  $sessionPassKey  The pass's row key.
     * @return ?RegistrationAccess Null where no pass has that key.
     */
    #[\Override]
    public function findBySessionPass(int $sessionPassKey): ?RegistrationAccess
    {
        $registration = Registration::query()
            ->whereIn('id', static fn (QueryBuilder $passes): QueryBuilder => $passes->select('registration_id')->from((new SessionPass)->getTable())->where('id', $sessionPassKey))
            ->first();

        return $registration === null ? null : ($this->accessOf([$registration])[0] ?? null);
    }

    /**
     * A person's registrations that are confirmed and not canceled, of classes not canceled, whose
     * widest window could hold a moment.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<RegistrationAccess> The oldest registration first.
     */
    #[\Override]
    public function listConfirmed(Person $person, \DateTimeImmutable $at): array
    {
        $utc = $at->setTimezone(new \DateTimeZone('UTC'));
        $latestStart = $utc->modify('+'.SessionAccess::MOST_WINDOW_SECONDS.' seconds')->format('Y-m-d H:i:s.uP');
        $earliestEnd = $utc->modify('-'.SessionAccess::MOST_WINDOW_SECONDS.' seconds')->format('Y-m-d H:i:s.uP');
        $registrations = Registration::query()
            ->where('person_id', $person->id)
            ->whereNotNull('confirmed_at')
            ->whereNull('canceled_at')
            ->whereIn('session_id', static fn (QueryBuilder $sessions): QueryBuilder => $sessions->select('id')->from((new Session)->getTable())->whereNull('canceled_at')
                ->where('starts_at', '<=', $latestStart)->where('ends_at', '>=', $earliestEnd))
            ->orderBy('id')
            ->get()->all();

        return $this->accessOf(array_values($registrations));
    }

    /**
     * The row keys of every session pass issued for a registration of a session, replaced ones among them.
     *
     * @param  int  $sessionKey  The session's row key.
     * @return list<int>
     */
    #[\Override]
    public function listSessionPassKeys(int $sessionKey): array
    {
        return array_values(array_map(static fn (mixed $key): int => (int) (is_numeric($key) ? $key : 0), SessionPass::query()
            ->whereIn('registration_id', static fn (QueryBuilder $registrations): QueryBuilder => $registrations->select('id')->from((new Registration)->getTable())->where('session_id', $sessionKey))
            ->orderBy('id')->pluck('id')->all()));
    }

    /**
     * The registration each of some session passes is for, by its id, in one read.
     *
     * @param  list<int>  $sessionPassKeys  The passes' row keys.
     * @return array<int, PublicId> By the pass's row key; a key of no pass is left out.
     */
    #[\Override]
    public function getRegistrationIdsBySessionPass(array $sessionPassKeys): array
    {
        if ($sessionPassKeys === []) {
            return [];
        }
        $registrations = (new Registration)->getTable();
        $passes = (new SessionPass)->getTable();
        $found = [];
        foreach (SessionPass::query()->join($registrations, "{$registrations}.id", '=', "{$passes}.registration_id")
            ->whereIn("{$passes}.id", array_values(array_unique($sessionPassKeys)))
            ->get(["{$passes}.id as pass_key", "{$registrations}.public_id as registration_public_id"]) as $row) {
            $id = PublicId::fromText((string) $row->getAttribute('registration_public_id'));
            if ($id instanceof PublicId) {
                $found[(int) $row->getAttribute('pass_key')] = $id;
            }
        }

        return $found;
    }

    /**
     * Some registrations as access reads them, their events, what those open, their areas, whether each
     * is refunded, who teaches each class and when one of them checked each registration
     * in, read in a fixed number of statements for all of them: the instructors in two and the check-ins
     * in one beside the rest.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return list<RegistrationAccess> In the order given; one whose session is not on file is left out.
     */
    private function accessOf(array $registrations): array
    {
        if ($registrations === []) {
            return [];
        }
        $sessions = $this->sessions->byKeys(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->session_id, $registrations))));
        $byKey = [];
        foreach ($sessions as $session) {
            $byKey[$session->id] = $session;
        }
        $access = $this->sessions->accessOf($sessions);
        $areas = $this->sessions->areasOf($sessions);
        $purchaseKeys = array_values(array_unique(array_filter(array_map(static fn (Registration $registration): ?int => $registration->purchase_id, $registrations), static fn (?int $key): bool => $key !== null)));
        $signedIn = $purchaseKeys === [] ? [] : array_values(array_map(static fn (mixed $key): int => (int) (is_numeric($key) ? $key : 0), Purchase::query()->whereKey($purchaseKeys)->whereNotNull('started_by_person_id')->pluck('id')->all()));
        $refunded = $this->refundedOf($registrations);
        $teachers = $this->instructors->of($sessions);
        $checkedIn = self::checkedInBy($registrations);
        $resources = [];
        foreach ($registrations as $registration) {
            $session = $byKey[$registration->session_id] ?? null;
            if ($session === null) {
                continue;
            }
            $instructors = $teachers[$session->id] ?? [];
            $span = new TimeSpan($session->starts_at->toDateTimeImmutable(), $session->ends_at->toDateTimeImmutable());
            // Its areas, each with the span it is held for, which the decider reads by the place's chain (EVT-25).
            $heldParts = array_map(static fn (BookedArea $area): array => ['areaKey' => $area->areaKey, 'span' => $area->spanIn($span)], $areas[$session->id] ?? []);
            $found = $checkedIn[$registration->id] ?? null;
            $resources[] = new RegistrationAccess(
                $registration->id,
                $registration->state(),
                $session->canceled_at !== null,
                isset($refunded[$registration->id]),
                self::addressProven($registration, $signedIn),
                $access[$session->id],
                $span,
                $instructors,
                $found !== null && in_array($found[0], array_map(static fn (Person $person): int => $person->id, $instructors), true) ? $found[1] : null,
                $heldParts,
            );
        }

        return $resources;
    }

    /**
     * Who checked in each of some registrations, and when, where a person did: the check-ins made, and not
     * those that wait to sign, read in one statement.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, array{0: int, 1: \DateTimeImmutable}> By the registration's row key: the row key of the person who checked it in, and when.
     */
    private static function checkedInBy(array $registrations): array
    {
        $checkedIn = [];
        foreach (CheckIn::query()->whereIn('registration_id', array_map(static fn (Registration $registration): int => $registration->id, $registrations))
            ->whereNotNull('checked_in_at')->whereNotNull('checked_in_by_person_id')
            ->get(['registration_id', 'checked_in_by_person_id', 'checked_in_at']) as $checkIn) {
            if ($checkIn->checked_in_by_person_id !== null && $checkIn->checked_in_at !== null) {
                $checkedIn[$checkIn->registration_id] = [$checkIn->checked_in_by_person_id, $checkIn->checked_in_at->toDateTimeImmutable()];
            }
        }

        return $checkedIn;
    }

    /**
     * Which of some registrations are refunded: everything paid for their lines, as the registrations part
     * finds them (the registration's invoice, the line's record and the types of a registration's line),
     * has gone back. A line has gone back where something was paid of it and the ledger's refunds gave back
     * at least that, or where the ledger's reader finds it paid in full and then given back whole with a
     * void among what gave it back, as a void that returns the money as credit does
     * ({@see LedgerReader::givenBackWhole()}). A registration is refunded where a line of it went back and
     * nothing paid is left on any. A refund confirmed and not yet settled, or one that failed, is not on the
     * ledger, so it counts for nothing; a line never paid (free, priced at nothing, or waived) never went
     * back. Read in two statements however many there are, and in a fixed number more where a line among
     * them was voided with nothing paid left on it.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, true> By the registration's row key; one not refunded is left out.
     */
    private function refundedOf(array $registrations): array
    {
        $invoiced = array_values(array_filter($registrations, static fn (Registration $registration): bool => $registration->invoice_id !== null));
        if ($invoiced === []) {
            return [];
        }
        $types = array_map(static fn (InvoiceLineType $type): string => $type->value, RegistrationReader::LINE_TYPES);
        $linesOf = [];
        foreach (InvoiceLine::query()->whereIn('invoice_id', array_values(array_unique(array_map(static fn (Registration $registration): ?int => $registration->invoice_id, $invoiced))))
            ->whereIn('for_record', array_map(static fn (Registration $registration): string => $registration->public_id, $invoiced))
            ->whereIn('type', $types)->get(['id', 'invoice_id', 'for_record']) as $line) {
            $linesOf[$line->invoice_id.':'.$line->for_record][] = $line->id;
        }
        $figures = $this->ledger->figures(array_merge([], ...array_values($linesOf)));
        $voided = array_keys(array_filter($figures, static fn (LineFigures $line): bool => $line->total > 0 && $line->voided > 0 && $line->paid - $line->refunded <= 0));
        $givenBackWhole = $voided === [] ? [] : $this->ledger->givenBackWhole($voided);
        $refunded = [];
        foreach ($invoiced as $registration) {
            $wentBack = false;
            $held = false;
            foreach ($linesOf[$registration->invoice_id.':'.$registration->public_id] ?? [] as $key) {
                $line = $figures[$key] ?? null;
                if ($line === null) {
                    continue;
                }
                $held = $held || $line->paid - $line->refunded > 0;
                $wentBack = $wentBack || isset($givenBackWhole[$key]) || ($line->paid > 0 && $line->refunded >= $line->paid);
            }
            if ($wentBack && ! $held) {
                $refunded[$registration->id] = true;
            }
        }

        return $refunded;
    }

    /**
     * Whether a registration's address is proven: by the press of its confirmation's button; by a purchase a
     * person signed in started; or where the person, or their guardian, registered signed in, which is a
     * registration with no purchase and no admin's reason, since only they may register so and an admin's
     * registration always carries its reason. An admin's registration is proven by the press alone.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<int>  $signedIn  The row keys of the purchases among them that a person signed in started.
     */
    private static function addressProven(Registration $registration, array $signedIn): bool
    {
        return $registration->address_confirmed_at !== null
            || ($registration->purchase_id === null && $registration->reason === null)
            || ($registration->purchase_id !== null && in_array($registration->purchase_id, $signedIn, true));
    }
}
