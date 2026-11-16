<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PrintedCodes;

use App\Http\Requests\PrintedCodes\MakePrintedCodeRequest;
use App\Http\Resources\PrintedCodes\MadePrintedCode;
use App\Models\People\Person;
use App\Services\PrintedCodes\PrintedCodes;

/**
 * Make a printed code for a person (docs/design.md ACC-4, SEC-59, LOG-3), behind a reauthentication each time.
 * The answer carries the code, as text and as a QR image to print, this once and never again: the server
 * keeps its fingerprint alone, so a lost code is revoked and a new one made. No idempotency key is taken,
 * since a kept answer would hold the code; the reauthentication counts for one call, which is what stops a second
 * press. A person may hold several codes, each with its label. The person is not told yet that a code was
 * made for them, and the audit trail says who made it. Making a way in is for a person only, so the
 * permission function refuses it to a key.
 */
final readonly class MakePrintedCode
{
    /**
     * @param  PrintedCodes  $codes  Makes the code.
     */
    public function __construct(private PrintedCodes $codes) {}

    /**
     * Make it.
     *
     * @param  MakePrintedCodeRequest  $request  Its label.
     * @param  Person  $personId  The person the path named, whose it is.
     */
    public function __invoke(MakePrintedCodeRequest $request, Person $personId): MadePrintedCode
    {
        return MadePrintedCode::of($this->codes->make($personId, $request->label()));
    }
}
