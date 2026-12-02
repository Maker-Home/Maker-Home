<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Enums\Registrations\RegistrationInclude;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\TakesInclude;
use App\Support\Contract\Describes;
use Illuminate\Validation\Validator;

/**
 * The input of reading one registration (docs/design.md API-25, EVT-46): the includes to give beside it, each
 * optional.
 */
#[Describes('The includes to give beside the registration, by name with a comma between and each once, as `messages`. Left out, the registration alone is answered. An include this caller may not be given is left out of the answer, and the call is not refused for it.', field: 'include', checkedBeyondRules: true)]
final class ReadEventRegistrationRequest extends ApiRequest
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
     * The enum of a registration's includes.
     *
     * @return class-string<RegistrationInclude>
     */
    #[\Override]
    protected static function includeNames(): string
    {
        return RegistrationInclude::class;
    }
}
