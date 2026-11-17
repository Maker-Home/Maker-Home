<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Blasts;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\Blasts\CreateBlastRequest;
use App\Http\Resources\Blasts\Blast;
use App\Services\Blasts\BlastAnswers;
use App\Services\Blasts\BlastBook;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Make a blast (docs/design.md MSG-4, D201): an admin's new message to mailing lists, made a draft, with as
 * much of it as is written so far. Whether it can be sent is judged when its send is ordered. The
 * idempotency key is required, so a blast sent twice is made once.
 */
final readonly class CreateBlast
{
    /**
     * @param  BlastBook  $blasts  The blasts.
     * @param  BlastAnswers  $answers  The answer.
     * @param  PersonRecords  $people  Who made it.
     */
    public function __construct(
        private BlastBook $blasts,
        private BlastAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * Make it.
     *
     * @param  CreateBlastRequest  $request  The blast.
     * @return Blast|Refusal A refusal with code `unknownReference` naming the field for a list that is not
     *                       on record or was deleted, or a shared place at no transport that posts to one.
     */
    public function __invoke(CreateBlastRequest $request): Blast|Refusal
    {
        $caller = Caller::of($request);
        $maker = $caller->personId === null ? null : $this->people->find($caller->personId->value);
        $blast = $this->blasts->create($request->writing(), $maker);

        return $blast instanceof Refusal ? $blast : $this->answers->one($blast, $caller);
    }
}
