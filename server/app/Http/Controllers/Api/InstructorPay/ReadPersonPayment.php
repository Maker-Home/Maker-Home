<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Requests\InstructorPay\ReadPersonPaymentRequest;
use App\Http\Resources\InstructorPay\PersonPayment as PersonPaymentResource;
use App\Models\InstructorPay\PersonPayment;
use App\Services\Includes\IncludeReader;
use App\Services\InstructorPay\PersonPaymentResources;
use App\Support\Api\Caller;

/**
 * Read one person payment (INS-6): how and when it was paid, its amount, who recorded it, and its void, for one
 * voided. A role that sees money reads any; a person reads their own. One the caller may not reach is refused
 * exactly as one that does not exist is refused them (SEC-10).
 *
 * A caller names in `include` what to give beside it (API-25): the lines it covers in full, the first page of
 * listPersonPaymentEarnings. The answer then carries `included`, `includable` and `includeWaiting`; without
 * `include` the payment alone is answered.
 */
final readonly class ReadPersonPayment
{
    /**
     * @param  PersonPaymentResources  $resources  The answer.
     * @param  IncludeReader  $includes  Gives the includes named.
     */
    public function __construct(
        private PersonPaymentResources $resources,
        private IncludeReader $includes,
    ) {}

    /**
     * Read it.
     *
     * @param  ReadPersonPaymentRequest  $request  The includes named, and the caller.
     * @param  PersonPayment  $personPaymentId  The payment the path names.
     */
    public function __invoke(ReadPersonPaymentRequest $request, PersonPayment $personPaymentId): PersonPaymentResource
    {
        $answer = $this->resources->one($personPaymentId);

        return $request->sentInclude() ? $answer->withIncluded($this->includes->read(Caller::of($request), $personPaymentId, $personPaymentId->publicId(), $request->includes())) : $answer;
    }
}
