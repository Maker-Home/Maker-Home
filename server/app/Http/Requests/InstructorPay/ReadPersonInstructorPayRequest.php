<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorPay;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;

/**
 * The input of reading what one instructor is owed and was paid (docs/design.md INS-6, INS-7): the year
 * whose payments are added up, where asked.
 */
#[Describes('The calendar year, in the organization\'s time zone, whose payments are added up; this year when left out.', field: 'year')]
final class ReadPersonInstructorPayRequest extends ApiRequest
{
    /** The first year taken. */
    public const int FIRST_YEAR = 1900;

    /** The last year taken. */
    public const int LAST_YEAR = 9999;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'year' => ['sometimes', 'integer', 'min:'.self::FIRST_YEAR, 'max:'.self::LAST_YEAR],
        ];
    }

    /**
     * The year asked for; null where none was sent.
     */
    public function year(): ?int
    {
        $value = $this->validated('year');

        return is_numeric($value) ? (int) $value : null;
    }
}
