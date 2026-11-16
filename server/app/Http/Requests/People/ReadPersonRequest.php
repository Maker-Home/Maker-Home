<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Enums\People\PersonInclude;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\TakesInclude;
use App\Support\Contract\Describes;
use Illuminate\Validation\Validator;

/**
 * The input of reading one person (docs/design.md API-25, R577): the includes to give beside the record,
 * each optional.
 */
#[Describes('The includes to give beside the person, by name with a comma between and each once, as `messages,agreements`. Left out, the person alone is answered. An include this caller may not be given is left out of the answer, and the call is not refused for it.', field: 'include', checkedBeyondRules: true)]
final class ReadPersonRequest extends ApiRequest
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
     * The enum of a person's includes.
     *
     * @return class-string<PersonInclude>
     */
    #[\Override]
    protected static function includeNames(): string
    {
        return PersonInclude::class;
    }
}
