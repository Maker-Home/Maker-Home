<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\People\NewPerson;

/**
 * The input of starting a new person's record (docs/design.md MEM-1, MEM-13): the name, and each of the
 * details and the date of birth where they are known.
 */
final class CreatePersonRequest extends ApiRequest
{
    use PersonFields;

    /**
     * The name, the details and the date of birth.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:200'],
            ...$this->detailRules(),
            'dateOfBirth' => ['sometimes', 'nullable', 'string', PlanFields::DAY_FORMAT],
        ];
    }

    /**
     * What the record starts with.
     */
    public function newPerson(): NewPerson
    {
        $day = $this->validated('dateOfBirth');

        return new NewPerson(
            (string) $this->validated('name'),
            is_string($day) ? (\DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC')) ?: null) : null,
            $this->sentEmail(),
            $this->sentPhone(),
            $this->sentPostalAddress(),
            $this->sentEmergencyContact(),
        );
    }
}
