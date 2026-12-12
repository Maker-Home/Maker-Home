<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Events\Event;
use App\Models\Hardware\Hardware;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;

/**
 * Pointing hardware at an event, and releasing it (docs/design.md HW-11): the one place a check-in tablet,
 * or a piece of any type that is pointed at an event ({@see HardwareType::isPointedAtEvent()}), is pointed
 * and released, and where the pieces that may be pointed at one event are listed. Pointing is a person's or
 * a key's act, kept on the piece with who did it and when; what the piece reaches now is read from it and
 * the event's window at each call ({@see PointedEvents}), and nothing is ended by hand.
 *
 * A piece is pointed only while it reaches nothing, at an event that is not canceled and whose window is
 * open; pointing it at the event it reaches already changes nothing. Releasing it clears the pointing where
 * it reaches that event, and otherwise changes nothing. Each act reads the piece again under a lock inside
 * its transaction, so of two pointings at once one is taken and the other finds the piece taken, and a
 * change is one audit entry under whoever made it.
 */
final readonly class HardwarePointing
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each act. Its default connection is asked at each call.
     * @param  PointedEvents  $pointed  The event a piece reaches now, and whether an event's window is open.
     * @param  KeyColumns  $keyColumns  Writes who pointed a piece.
     * @param  ClockInterface  $clock  The moment of a pointing.
     * @param  HardwareChanges  $changes  Tells a tablet it was pointed or released (HW-7).
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private PointedEvents $pointed,
        private KeyColumns $keyColumns,
        private ClockInterface $clock,
        private HardwareChanges $changes,
    ) {}

    /**
     * The pieces that may be pointed at an event, not retired, by name, each with the event it reaches now
     * where it reaches one.
     *
     * @return array{pieces: list<Hardware>, reached: array<int, Event>} The pieces, and the event each reaches by its row key.
     */
    public function pieces(): array
    {
        $types = array_values(array_map(static fn (HardwareType $type): string => $type->value, array_filter(HardwareType::cases(), static fn (HardwareType $type): bool => $type->isPointedAtEvent())));
        $pieces = array_values(Hardware::query()->whereIn('type', $types)->whereNull('retired_at')->orderBy('name')->orderBy('id')->get()->all());

        return ['pieces' => $pieces, 'reached' => $this->pointed->reachedBy($pieces)];
    }

    /**
     * Point a piece at an event. The caller has its actor set.
     *
     * @param  Hardware  $hardware  The piece the path named, read before the transaction, of a type that is pointed at an event.
     * @param  Event  $event  The event.
     * @param  ActedBy  $by  Who points it: a person, or an integration key that calls alone.
     * @return Hardware|Refusal The piece as it now stands, or a refusal with code `notFound` for a piece
     *                          retired or gone by the time it is locked, `eventCanceled`, `eventEnded` for
     *                          an event whose window has closed, or `takenByAnother` for a piece that
     *                          reaches another event now.
     */
    public function point(Hardware $hardware, Event $event, ActedBy $by): Hardware|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($hardware, $event, $by): Hardware|Refusal {
            $locked = $this->locked($hardware);
            if ($locked === null) {
                return StandardRefusals::notFound();
            }
            $stored = Event::query()->whereKey($event->id)->sharedLock()->first();
            if ($stored === null) {
                return StandardRefusals::notFound();
            }
            if ($stored->canceled_at !== null) {
                return new Refusal(RefusalCode::EventCanceled, 'This class was canceled, so no tablet can be pointed at it.', 'The event is canceled.');
            }
            if (! $this->pointed->windowOpen($stored)) {
                return new Refusal(RefusalCode::EventEnded, 'This class is over, so no tablet can be pointed at it.', 'The event\'s window has closed: its last meeting ended, and the time after it that access lasts has passed.');
            }
            $reached = $this->pointed->eventKeyOf($locked);
            if ($reached === $stored->id) {
                return $locked;
            }
            if ($reached !== null) {
                return new Refusal(RefusalCode::TakenByAnother, 'This tablet is in use at another class until that class ends. Choose another tablet.', 'The piece reaches another event now.');
            }
            $locked->fill([
                'pointed_event_id' => $stored->id,
                'pointed_at' => CarbonImmutable::instance($this->clock->now())->utc(),
                ...$this->keyColumns->columns($by, 'hardware', 'pointed'),
            ]);
            $locked->save();
            $this->changes->announce($locked, ['pointedAt']);

            return $locked;
        });
    }

    /**
     * Release a piece from an event, where it reaches that event now; a piece that does not is left as it
     * is. The caller has its actor set.
     *
     * @param  Hardware  $hardware  The piece the path named, read before the transaction.
     * @param  Event  $event  The event.
     * @return ?Refusal A refusal with code `notFound` for a piece retired or gone by the time it is locked;
     *                  null otherwise.
     */
    public function release(Hardware $hardware, Event $event): ?Refusal
    {
        return $this->connections->connection()->transaction(function () use ($hardware, $event): ?Refusal {
            $locked = $this->locked($hardware);
            if ($locked === null) {
                return StandardRefusals::notFound();
            }
            if ($this->pointed->eventKeyOf($locked) !== $event->id) {
                return null;
            }
            $locked->fill(['pointed_event_id' => null, 'pointed_at' => null, 'pointed_by_person_id' => null, 'pointed_by_integration_key_id' => null]);
            $locked->save();
            $this->changes->announce($locked, ['pointedAt']);

            return null;
        });
    }

    /**
     * The piece read again inside the transaction, locked until it ends; null where it is gone, retired,
     * or of a type that is not pointed at an event.
     *
     * @param  Hardware  $hardware  The copy read before the transaction.
     */
    private function locked(Hardware $hardware): ?Hardware
    {
        $locked = Hardware::query()->whereKey($hardware->id)->lockForUpdate()->first();

        return $locked === null || $locked->retired_at !== null || ! $locked->typeOf()->isPointedAtEvent() ? null : $locked;
    }
}
