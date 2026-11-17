<?php

declare(strict_types=1);

namespace App\Http\Requests\Recovery;

use App\Enums\Recovery\RecoveryCaseInclude;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\TakesInclude;
use App\Support\Contract\Describes;
use Illuminate\Validation\Validator;

/**
 * The input of reading one case of a failed payment (docs/design.md API-25, R577, PAY-26): the includes to
 * give beside the case, each optional.
 */
#[Describes('The includes to give beside the case, by name with a comma between and each once, as `messages,notes`. Left out, the case alone is answered. An include this caller may not be given is left out of the answer, and the call is not refused for it.', field: 'include', checkedBeyondRules: true)]
final class ReadRecoveryCaseRequest extends ApiRequest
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
     * The enum of a case's includes.
     *
     * @return class-string<RecoveryCaseInclude>
     */
    #[\Override]
    protected static function includeNames(): string
    {
        return RecoveryCaseInclude::class;
    }
}
