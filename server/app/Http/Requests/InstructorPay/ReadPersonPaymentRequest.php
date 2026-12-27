<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorPay;

use App\Enums\InstructorPay\PersonPaymentInclude;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\TakesInclude;
use App\Support\Contract\Describes;
use Illuminate\Validation\Validator;

/**
 * The input of reading a person payment (API-25): the includes to give beside it, each optional.
 */
#[Describes('The includes to give beside the record, by name with a comma between and each once, as `earnings`. Left out, the record alone is answered. An include this caller may not be given is left out of the answer, and the call is not refused for it.', field: 'include', checkedBeyondRules: true)]
final class ReadPersonPaymentRequest extends ApiRequest
{
    use TakesInclude;

    /**
     * The includes.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->includeRules();
    }

    /**
     * The check the rules cannot state: no include is named twice.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return $this->includeChecks();
    }

    /**
     * The enum of the record's includes.
     *
     * @return class-string<PersonPaymentInclude>
     */
    #[\Override]
    protected static function includeNames(): string
    {
        return PersonPaymentInclude::class;
    }
}
