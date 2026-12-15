<?php

declare(strict_types=1);

namespace App\Http\Requests\SessionRequests;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Programs\ProgramFields;
use App\Models\Areas\Area;
use App\Support\Api\InputRecords;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\SessionRequests\SessionRequestAsk;
use Illuminate\Validation\Validator;

/**
 * The input of asking for a session (docs/design.md EVT-17): a program by its id, or a program suggested by a
 * name and a description, never both, with the days and times that suit.
 */
#[Describes('The program asked for. Sent where no suggestion is, and refused beside one.', field: 'programId', checkedBeyondRules: true)]
#[Describes('A program that does not exist yet, which goes to the admins who run events to consider. Sent where no program is, and refused beside one.', field: 'suggestion', checkedBeyondRules: true)]
#[Describes('The name of the program suggested.', field: 'suggestion.name')]
#[Describes('What the program suggested would teach.', field: 'suggestion.description')]
#[Describes('The area the program suggested belongs to, whose stewards are told of it and answer it. Left out or null for none.', field: 'suggestion.areaId')]
#[Describes('The days of the week that suit, each once. Left out or empty for any.', field: 'weekdays')]
#[Describes('The times of day that suit, each once. Left out or empty for any.', field: 'timesOfDay')]
#[Example(['programId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'weekdays' => ['tuesday', 'saturday'], 'timesOfDay' => ['evening']])]
final class RequestSessionRequest extends ApiRequest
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
            'suggestion' => ['sometimes', 'array', 'min:1'],
            'suggestion.name' => ['required_with:suggestion', 'string', 'min:1', 'max:200'],
            'suggestion.description' => ['required_with:suggestion', 'string', 'min:1', 'max:2000'],
            'suggestion.areaId' => ['sometimes', 'nullable', 'string', ProgramFields::ID_PATTERN],
            ...$this->suitRules(),
        ];
    }

    /**
     * The check that exactly one of a program and a suggestion is sent.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'programId' => function (Validator $validator): void {
                if ($this->has('programId') && $this->has('suggestion')) {
                    $validator->errors()->add('programId', 'Ask for a program or suggest a class, not both.');
                }
            },
            'suggestion' => function (Validator $validator): void {
                if (! $this->has('programId') && ! $this->has('suggestion')) {
                    $validator->errors()->add('suggestion', 'Choose a program, or suggest a class.');
                }
            },
        ];
    }

    /**
     * What is asked for.
     */
    public function ask(): SessionRequestAsk
    {
        $programId = $this->validated('programId');
        $name = $this->validated('suggestion.name');
        $description = $this->validated('suggestion.description');
        $areaId = $this->validated('suggestion.areaId');
        $area = is_string($areaId) ? InputRecords::of($this)->one('suggestion.areaId', Area::class) : null;

        return new SessionRequestAsk(
            is_string($programId) ? $programId : null,
            is_string($name) ? $name : null,
            is_string($description) ? $description : null,
            $this->sentWeekdays() ?? [],
            $this->sentTimesOfDay() ?? [],
            $area instanceof Area ? $area : null,
            is_string($areaId) && ! $area instanceof Area,
        );
    }
}
