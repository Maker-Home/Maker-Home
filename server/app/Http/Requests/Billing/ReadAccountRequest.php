<?php

declare(strict_types=1);

namespace App\Http\Requests\Billing;

use App\Enums\Billing\AccountInclude;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\TakesInclude;
use App\Support\Contract\Describes;
use Illuminate\Validation\Validator;

/**
 * The input of reading a payer's account (docs/design.md API-25, R577, PAY-32): the includes to give beside
 * the account, each optional.
 */
#[Describes('The includes to give beside the account, by name with a comma between and each once, as `invoices,payments`. Left out, the account alone is answered. An include this caller may not be given is left out of the answer, and the call is not refused for it.', field: 'include', checkedBeyondRules: true)]
final class ReadAccountRequest extends ApiRequest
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
     * The enum of an account's includes.
     *
     * @return class-string<AccountInclude>
     */
    #[\Override]
    protected static function includeNames(): string
    {
        return AccountInclude::class;
    }
}
