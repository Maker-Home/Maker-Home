<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Contracts\PathRecordResolver;
use App\Models\Hardware\Hardware;
use App\Models\Sessions\Session;
use App\Support\Hardware\HardwareAtSession;
use App\Support\PublicId;

/**
 * Resolves `hardwareId` in a path (SEC-10, HW-2, HW-11): a piece of hardware by its public id, retired or
 * not, so a retired piece can still be read. Under a session the path named before it, the piece is a record
 * of that session, and only a piece that is not retired and of a type that is pointed at a session is found
 * there: any other is not found, exactly as an id that names nothing.
 */
final readonly class HardwarePathResolver implements PathRecordResolver
{
    /**
     * @param  HardwareService  $hardware  The hardware.
     */
    public function __construct(private HardwareService $hardware) {}

    /**
     * The piece an id names, or null for none.
     *
     * @param  array<string, object>  $resolvedBefore  The session, under `sessionId`, where the path names one first.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): Hardware|HardwareAtSession|null
    {
        if (! PublicId::isWellFormed($value)) {
            return null;
        }
        $piece = $this->hardware->find($value);
        $session = $resolvedBefore['sessionId'] ?? null;
        if (! $session instanceof Session) {
            return $piece;
        }

        return $piece === null || $piece->retired_at !== null || ! $piece->typeOf()->isPointedAtSession() ? null : new HardwareAtSession($piece, $session);
    }

    /** None: the record before it is only joined to, so the id is judged as a first record. */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
