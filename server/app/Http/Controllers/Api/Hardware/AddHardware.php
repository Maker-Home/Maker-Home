<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Requests\Hardware\AddHardwareRequest;
use App\Http\Resources\Hardware\AddedHardware;
use App\Http\Resources\Hardware\HardwareSetUp;
use App\Services\Hardware\HardwareAnswers;
use App\Services\Hardware\HardwareService;
use App\Support\Api\Caller;

/**
 * Add a piece of hardware (docs/design.md D38, R586, SEC-59): its name and its type, with no location,
 * with a set-up code, behind a fresh proof each time. An admin presses Add on the Hardware page.
 *
 * The answer carries the code this once: the hardware hands it in, by a scan or typed on its set-up
 * page, within ten minutes, and is given its key then, which no person sees. A repeat with the same
 * idempotency key is answered with the first answer and adds nothing. Adding is for a person only, so
 * the permission function refuses it to a key.
 */
final readonly class AddHardware
{
    /**
     * @param  HardwareService  $hardware  Adds the piece.
     * @param  HardwareAnswers  $answers  The piece's answer.
     */
    public function __construct(
        private HardwareService $hardware,
        private HardwareAnswers $answers,
    ) {}

    /**
     * Add it.
     *
     * @param  AddHardwareRequest  $request  Its name and kind.
     *
     * @throws \LogicException When the caller is not a person, which the permission function refuses.
     */
    public function __invoke(AddHardwareRequest $request): AddedHardware
    {
        $caller = Caller::of($request);
        if ($caller->personId === null) {
            throw new \LogicException('Only a person holds the permission to manage hardware, which the API layer has checked.');
        }
        $added = $this->hardware->add($request->name(), $request->kind(), $caller->personId);

        return new AddedHardware($this->answers->one($added->hardware, $caller), HardwareSetUp::of($added));
    }
}
