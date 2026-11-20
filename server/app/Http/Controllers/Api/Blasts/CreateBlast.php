<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Blasts;

use App\Http\Requests\Blasts\CreateBlastRequest;
use App\Http\Resources\Blasts\Blast;
use App\Services\Blasts\BlastAnswers;
use App\Services\Blasts\BlastBook;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Make a blast (docs/design.md MSG-4, D201): an admin's new message to mailing lists, made a draft, with as
 * much of it as is written so far. Whether it can be sent is judged when its send is ordered. The
 * idempotency key is required, so a blast sent twice is made once.
 *
 * An integration key given the permission makes a blast as an admin does, and the blast records the key as
 * who made it (API-22). Until the migration that keeps the key has run, a key is refused as unavailable.
 */
final readonly class CreateBlast
{
    /**
     * @param  BlastBook  $blasts  The blasts.
     * @param  BlastAnswers  $answers  The answer.
     * @param  ActedByCaller  $actors  Who makes it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the blast keeps the key yet.
     */
    public function __construct(
        private BlastBook $blasts,
        private BlastAnswers $answers,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Make it.
     *
     * @param  CreateBlastRequest  $request  The blast.
     * @return Blast|Refusal A refusal with code `unknownReference` naming the field for a list that is not
     *                       on record or was deleted, or a shared place at no transport that posts to one;
     *                       `unavailable` for a key while the update that keeps it has not run.
     */
    public function __invoke(CreateBlastRequest $request): Blast|Refusal
    {
        $caller = Caller::of($request);
        $maker = $this->actors->of($caller);
        if ($maker === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($maker, 'make blasts', ['blasts.made_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $blast = $this->blasts->create($request->writing(), $maker);

        return $blast instanceof Refusal ? $blast : $this->answers->one($blast, $caller);
    }
}
