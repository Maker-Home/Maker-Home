<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Hardware\Hardware;
use App\Models\Sessions\Session;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;

/**
 * Pointing hardware at a session, and releasing it (docs/design.md HW-11): the one place a check-in tablet,
 * or a piece of any type that is pointed at a session ({@see HardwareType::isPointedAtSession()}), is pointed
 * and released, and where the pieces that may be pointed at one session are listed. Pointing is a person's or
 * a key's act, kept on the piece with who did it and when; what the piece reaches now is read from it and
 * the session's window at each call ({@see PointedSessions}), and nothing is ended by hand.
 *
 * A piece is pointed only while it reaches nothing, at a session that is not canceled and whose window is
 * open; pointing it at the session it reaches already changes nothing. Releasing it clears the pointing where
 * it reaches that session, and otherwise changes nothing. Each act reads the piece again under a lock inside
 * its transaction, so of two pointings at once one is taken and the other finds the piece taken, and a
 * change is one audit entry under whoever made it.
 */
final readonly class HardwarePointing
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each act. Its default connection is asked at each call.
     * @param  PointedSessions  $pointed  The session a piece reaches now, and whether a session's window is open.
     * @param  KeyColumns  $keyColumns  Writes who pointed a piece.
     * @param  ClockInterface  $clock  The moment of a pointing.
     * @param  HardwareChanges  $changes  Tells a tablet it was pointed or released (HW-7).
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private PointedSessions $pointed,
        private KeyColumns $keyColumns,
        private ClockInterface $clock,
        private HardwareChanges $changes,
    ) {}

    /**
     * The pieces that may be pointed at a session, not retired, by name, each with the session it reaches now
     * where it reaches one.
     *
     * @return array{pieces: list<Hardware>, reached: array<int, Session>} The pieces, and the session each reaches by its row key.
     */
    public function pieces(): array
    {
        $types = array_values(array_map(static fn (HardwareType $type): string => $type->value, array_filter(HardwareType::cases(), static fn (HardwareType $type): bool => $type->isPointedAtSession())));
        $pieces = array_values(Hardware::query()->whereIn('type', $types)->whereNull('retired_at')->orderBy('name')->orderBy('id')->get()->all());

        return ['pieces' => $pieces, 'reached' => $this->pointed->reachedBy($pieces)];
    }

    /**
     * Point a piece at a session. The caller has its actor set.
     *
     * @param  Hardware  $hardware  The piece the path named, read before the transaction, of a type that is pointed at a session.
     * @param  Session  $session  The session.
     * @param  ActedBy  $by  Who points it: a person, or an integration key that calls alone.
     * @return Hardware|Refusal The piece as it now stands, or a refusal with code `notFound` for a piece
     *                          retired or gone by the time it is locked, `sessionCanceled`, `sessionEnded` for
     *                          a session whose window has closed, or `takenByAnother` for a piece that
     *                          reaches another session now.
     */
    public function point(Hardware $hardware, Session $session, ActedBy $by): Hardware|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($hardware, $session, $by): Hardware|Refusal {
            $locked = $this->locked($hardware);
            if ($locked === null) {
                return StandardRefusals::notFound();
            }
            $stored = Session::query()->whereKey($session->id)->sharedLock()->first();
            if ($stored === null) {
                return StandardRefusals::notFound();
            }
            if ($stored->canceled_at !== null) {
                return new Refusal(RefusalCode::SessionCanceled, 'This class was canceled, so no tablet can be pointed at it.', 'The event is canceled.');
            }
            if (! $this->pointed->windowOpen($stored)) {
                return new Refusal(RefusalCode::SessionEnded, 'This class is over, so no tablet can be pointed at it.', 'The event\'s window has closed: it ended, and the time after it that access lasts has passed.');
            }
            $reached = $this->pointed->sessionKeyOf($locked);
            if ($reached === $stored->id) {
                return $locked;
            }
            if ($reached !== null) {
                return new Refusal(RefusalCode::TakenByAnother, 'This tablet is in use at another class until that class ends. Choose another tablet.', 'The piece reaches another event now.');
            }
            $locked->fill([
                'pointed_session_id' => $stored->id,
                'pointed_at' => CarbonImmutable::instance($this->clock->now())->utc(),
                ...$this->keyColumns->columns($by, 'hardware', 'pointed'),
            ]);
            $locked->save();
            $this->changes->announce($locked, ['pointedAt']);

            return $locked;
        });
    }

    /**
     * Release a piece from a session, where it reaches that session now; a piece that does not is left as it
     * is. The caller has its actor set.
     *
     * @param  Hardware  $hardware  The piece the path named, read before the transaction.
     * @param  Session  $session  The session.
     * @return ?Refusal A refusal with code `notFound` for a piece retired or gone by the time it is locked;
     *                  null otherwise.
     */
    public function release(Hardware $hardware, Session $session): ?Refusal
    {
        return $this->connections->connection()->transaction(function () use ($hardware, $session): ?Refusal {
            $locked = $this->locked($hardware);
            if ($locked === null) {
                return StandardRefusals::notFound();
            }
            if ($this->pointed->sessionKeyOf($locked) !== $session->id) {
                return null;
            }
            $locked->fill(['pointed_session_id' => null, 'pointed_at' => null, 'pointed_by_person_id' => null, 'pointed_by_integration_key_id' => null]);
            $locked->save();
            $this->changes->announce($locked, ['pointedAt']);

            return null;
        });
    }

    /**
     * The piece read again inside the transaction, locked until it ends; null where it is gone, retired,
     * or of a type that is not pointed at a session.
     *
     * @param  Hardware  $hardware  The copy read before the transaction.
     */
    private function locked(Hardware $hardware): ?Hardware
    {
        $locked = Hardware::query()->whereKey($hardware->id)->lockForUpdate()->first();

        return $locked === null || $locked->retired_at !== null || ! $locked->typeOf()->isPointedAtSession() ? null : $locked;
    }
}
