<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Requests\Hardware\SetUpHardwareRequest;
use App\Http\Resources\Hardware\HardwareKeyHandedOut;
use App\Services\Hardware\HardwareAnswers;
use App\Services\Hardware\HardwareService;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Hand in a set-up code, and be given a key (docs/design.md R586, API-22, LOG-3). A piece of hardware
 * calls it once, with the code it scanned or was typed, and keeps the key it is answered with.
 *
 * It takes no credential, so anyone may call it, and it is limited by address: it is useless without a
 * code that works. A code works once, until its end: a text that is not a code, a code nobody was given,
 * one used and one past its end are answered alike, as not found. The key is made by the system, holds
 * the hardware's type's permissions and no other, and is shown this once; a key the hardware had before
 * is revoked. Of two hand-ins of one code at once, one is given the key and the other is not found.
 */
final readonly class SetUpHardware
{
    /**
     * @param  HardwareService  $hardware  Uses the code and makes the key.
     * @param  HardwareAnswers  $answers  The hardware's answer.
     */
    public function __construct(
        private HardwareService $hardware,
        private HardwareAnswers $answers,
    ) {}

    /**
     * Hand it in.
     *
     * @param  SetUpHardwareRequest  $request  The code.
     * @return HardwareKeyHandedOut|Refusal A refusal with code `notFound` for any code that does not work now.
     */
    public function __invoke(SetUpHardwareRequest $request): HardwareKeyHandedOut|Refusal
    {
        $made = $this->hardware->setUp($request->code());
        if ($made instanceof Refusal) {
            return $made;
        }

        return new HardwareKeyHandedOut($made->key->text->text(), $this->answers->one($made->hardware, Caller::of($request)));
    }
}
