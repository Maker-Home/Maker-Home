<?php

declare(strict_types=1);

namespace App\Http\Requests\SignIn;

use App\Enums\SignIn\CurrentTokenInclude;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\TakesInclude;
use App\Support\Contract\Describes;
use Illuminate\Validation\Validator;

/**
 * The input of the read of who is calling (docs/design.md API-25, API-27, R577): the includes to give beside the
 * token, each optional.
 */
#[Describes('The includes to give beside the record, by name with a comma between and each once, as `appData`. Left out, the record alone is answered. An include this caller may not be given is left out of the answer, and the call is not refused for it.', field: 'include', checkedBeyondRules: true)]
final class ReadCurrentTokenRequest extends ApiRequest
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
     * @return class-string<CurrentTokenInclude>
     */
    #[\Override]
    protected static function includeNames(): string
    {
        return CurrentTokenInclude::class;
    }
}
