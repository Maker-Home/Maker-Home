<?php

declare(strict_types=1);

namespace App\Http\Requests\SessionRequests;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Programs\ProgramFields;
use App\Models\Areas\Area;
use App\Support\Api\InputRecords;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\SessionRequests\SessionRequestChange;

/**
 * The input of changing a session request (docs/design.md EVT-17): the days and times that suit, each
 * replaced whole where sent, and the program a suggestion is put under.
 */
#[Describes('The days of the week that suit, each once, in place of those there. Empty for any.', field: 'weekdays')]
#[Describes('The times of day that suit, each once, in place of those there. Empty for any.', field: 'timesOfDay')]
#[Describes('The program a suggestion is put under, so that it counts as an ask for that program. Sent only by an admin who manages the request, and only for a suggestion.', field: 'programId')]
#[Describes('The area a suggestion belongs to, whose stewards are told of it and answer it; null for none. Sent only by an admin who manages the request, and only for a suggestion. A steward names only an area of their own.', field: 'areaId')]
#[Example(['weekdays' => ['saturday', 'sunday'], 'timesOfDay' => ['morning', 'afternoon']])]
final class ChangeSessionRequestRequest extends ApiRequest
{
    use SessionRequestFields;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'programId' => ['sometimes', 'string', ProgramFields::ID_PATTERN],
            'areaId' => ['sometimes', 'nullable', 'string', ProgramFields::ID_PATTERN],
            ...$this->suitRules(),
        ];
    }

    /**
     * What changes.
     */
    public function change(): SessionRequestChange
    {
        $programId = $this->validated('programId');
        $areaId = $this->validated('areaId');
        $area = is_string($areaId) ? InputRecords::of($this)->one('areaId', Area::class) : null;

        return new SessionRequestChange(
            $this->sentWeekdays(),
            $this->sentTimesOfDay(),
            is_string($programId) ? $programId : null,
            $this->has('areaId'),
            $area instanceof Area ? $area : null,
            is_string($areaId) && ! $area instanceof Area,
        );
    }
}
