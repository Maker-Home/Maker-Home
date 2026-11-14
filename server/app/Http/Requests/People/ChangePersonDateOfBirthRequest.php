<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;

/**
 * The input of correcting a person's date of birth (docs/design.md AGE-1, PRM-10): the day, or null to
 * remove it. It is always sent, so a removal is said and never assumed, and it is never after today.
 */
#[Describes('The day the person was born: a day no later than today.', field: 'dateOfBirth', checkedBeyondRules: true)]
final class ChangePersonDateOfBirthRequest extends ApiRequest
{
    use ReadsDateOfBirth;

    /**
     * The day.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['dateOfBirth' => $this->dateOfBirthRules('present')];
    }

    /**
     * The day of birth; null removes it.
     */
    public function dateOfBirth(): ?\DateTimeImmutable
    {
        return $this->sentDateOfBirth();
    }
}
