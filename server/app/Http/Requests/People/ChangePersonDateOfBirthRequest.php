<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;

/**
 * The input of correcting a person's date of birth (docs/design.md AGE-1, PRM-10): the day, or null to
 * remove it. It is always sent, so a removal is said and never assumed.
 */
final class ChangePersonDateOfBirthRequest extends ApiRequest
{
    /**
     * The day.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['dateOfBirth' => ['present', 'nullable', 'string', PlanFields::DAY_FORMAT]];
    }

    /**
     * The day of birth; null removes it.
     */
    public function dateOfBirth(): ?\DateTimeImmutable
    {
        $day = $this->validated('dateOfBirth');

        return is_string($day) ? (\DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC')) ?: null) : null;
    }
}
