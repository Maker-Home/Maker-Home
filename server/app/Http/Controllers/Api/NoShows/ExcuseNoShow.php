<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\NoShows;

use App\Http\Requests\NoShows\NoShowReasonRequest;
use App\Http\Resources\Registrations\Registration;
use App\Models\Registrations\Registration as RegistrationRecord;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\NoShows\DecidingAdmin;
use App\Services\NoShows\NoShowExcuses;
use App\Services\Registrations\RegistrationResources;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Excuse a no-show (docs/design.md EVT-21), with the admin's words, so it counts for nothing on its
 * person's ladder: a block that waits for it is withdrawn. A repeat replaces the excuse. A block already
 * approved stays. The answer is the registration, as its read gives it. An integration key given the permission
 * does it too, and the registration records the key as who excused it (API-22); until the migration that keeps
 * it has run, a key is refused as unavailable.
 */
final readonly class ExcuseNoShow
{
    /**
     * @param  NoShowExcuses  $excuses  Excuses it.
     * @param  RegistrationResources  $resources  The answer.
     * @param  DecidingAdmin  $admin  Who excuses it.
     * @param  KeyColumns  $keyColumns  Whether the record keeps the key yet.
     */
    public function __construct(
        private NoShowExcuses $excuses,
        private RegistrationResources $resources,
        private DecidingAdmin $admin,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Excuse it.
     *
     * @param  NoShowReasonRequest  $request  Why.
     * @param  RegistrationRecord  $eventRegistrationId  The registration the path names.
     * @return Registration|Refusal A refusal: `notANoShow` for a registration that is not a no-show; `unavailable` for a key while the update that keeps it has not run.
     */
    public function __invoke(NoShowReasonRequest $request, RegistrationRecord $eventRegistrationId): Registration|Refusal
    {
        $by = $this->admin->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'excuse no-shows', ['event_registrations.no_show_excused_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $excused = $this->excuses->excuse($eventRegistrationId, $by, $request->reason());

        return $excused instanceof Refusal ? $excused : $this->resources->read($excused, Caller::of($request));
    }
}
