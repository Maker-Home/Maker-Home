<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Contracts\PathRecordResolver;
use App\Models\Events\Event;
use App\Models\Hardware\Hardware;
use App\Support\Hardware\HardwareAtEvent;

/**
 * Resolves `hardwareId` in a path (docs/design.md SEC-10, D38, HW-11): a piece of hardware by its public id,
 * retired or not, so a retired piece can still be read. An id that names no piece is not found. Under an
 * event the path named before it, the piece is resolved as a record of that event ({@see HardwareAtEvent}),
 * and only a piece that is not retired and of a type that is pointed at an event is found there: any other
 * is not found, exactly as an id that names nothing.
 */
final readonly class HardwarePathResolver implements PathRecordResolver
{
    /**
     * @param  HardwareService  $hardware  The hardware.
     */
    public function __construct(private HardwareService $hardware) {}

    /**
     * The piece an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The event, under `eventId`, where the path names one first.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): Hardware|HardwareAtEvent|null
    {
        if (preg_match('/^[0-9A-Za-z]{22}$/', $value) !== 1) {
            return null;
        }
        $piece = $this->hardware->find($value);
        $event = $resolvedBefore['eventId'] ?? null;
        if (! $event instanceof Event) {
            return $piece;
        }

        return $piece === null || $piece->retired_at !== null || ! $piece->typeOf()->isPointedAtEvent() ? null : new HardwareAtEvent($piece, $event);
    }

    /**
     * None: it reads the record before it only to join its own to it, so its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
