<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Requests\InstructorPay\ReadPersonInstructorPayRequest;
use App\Http\Resources\InstructorPay\PersonInstructorPay;
use App\Models\People\Person;
use App\Services\InstructorPay\PersonInstructorPayReader;

/**
 * Read what one instructor is owed and was paid (docs/design.md INS-5, INS-6, INS-7): what waits for the
 * treasurer's approval, what is approved and not paid yet, and what was paid in a calendar year, this year
 * by default, each added up for each currency. A person reads their own; a role that sees money reads
 * anyone's. A person the caller may not be given is refused exactly as an id that names nobody is refused
 * them (SEC-10, R129).
 */
final readonly class ReadPersonInstructorPay
{
    /**
     * @param  PersonInstructorPayReader  $reader  Adds it up.
     */
    public function __construct(private PersonInstructorPayReader $reader) {}

    /**
     * Read it.
     *
     * @param  ReadPersonInstructorPayRequest  $request  The year.
     * @param  Person  $personId  The person the path named.
     */
    public function __invoke(ReadPersonInstructorPayRequest $request, Person $personId): PersonInstructorPay
    {
        return $this->reader->of($personId, $request->year() ?? $this->reader->thisYear());
    }
}
