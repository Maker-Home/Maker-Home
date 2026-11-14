<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PrintedCodes;

use App\Http\Resources\PrintedCodes\PrintedCode;
use App\Models\People\Person;
use App\Models\PrintedCodes\PrintedCode as PrintedCodeRecord;
use App\Services\PrintedCodes\PrintedCodes;

/**
 * Revoke a person's printed code (docs/design.md ACC-4): it stops working at once and is never brought
 * back. A second revoke answers as the first and changes nothing. A code of another person than the
 * path's is not found.
 */
final readonly class RevokePrintedCode
{
    /**
     * @param  PrintedCodes  $codes  Revokes the code.
     */
    public function __construct(private PrintedCodes $codes) {}

    /**
     * Revoke it.
     *
     * @param  Person  $personId  The person the path named.
     * @param  PrintedCodeRecord  $printedCodeId  Their code the path named.
     */
    public function __invoke(Person $personId, PrintedCodeRecord $printedCodeId): PrintedCode
    {
        return PrintedCode::of($this->codes->revoke($printedCodeId));
    }
}
