<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\PathRecordAnswer;
use App\Http\Controllers\Api\Registrations\ReadEventRegistration;
use App\Http\Resources\Registrations\Registration as RegistrationAnswer;
use App\Models\Registrations\Registration;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * A registration as its read gives it to the caller, built again under its row's lock, for the check of a
 * write's `If-Match` (docs/design.md API-26, EVT-3): what {@see ReadEventRegistration} answers that caller,
 * and nothing to a caller without the permission the read declares for it ({@see ReadPermission}), who so
 * drew no version, as an instructor who takes the attendance of a class does. Its event is held first,
 * shared, as the writes of a registration's attendance hold it, and then the registration's row is locked.
 */
final readonly class RegistrationRecordAnswer implements PathRecordAnswer
{
    /** The path parameter that names a registration. */
    public const string PARAMETER = 'eventRegistrationId';

    /**
     * @param  RegistrationAnswers  $answers  The read's answer.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares for the registration.
     */
    public function __construct(
        private RegistrationAnswers $answers,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the registration the path names, and answer it as its read would; nothing where the read would
     * refuse the caller.
     *
     * @param  ResolvedPath  $path  The path's records, the registration among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndAnswer(ResolvedPath $path, Caller $caller): ?RegistrationAnswer
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof Registration || ! $this->reads->holdsFor($caller, ReadEventRegistration::class, $named)) {
            return null;
        }
        CheckIns::lockedEvent($named->event_id);
        $locked = Registration::query()->whereKey($named->id)->lockForUpdate()->first();

        return $locked === null ? null : $this->answers->read($locked, $caller);
    }
}
