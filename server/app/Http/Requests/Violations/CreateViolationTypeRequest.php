<?php

declare(strict_types=1);

namespace App\Http\Requests\Violations;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;

/**
 * The input of making a violation type (docs/design.md VIO-1): its name, points and days, and optionally its
 * description, whether the person is told and what usually follows.
 */
#[Describes('Its name, such as Safety violation: unique among the types not retired, in any case.', field: 'name')]
#[Describes('What the type covers. Left out for none.', field: 'description')]
#[Describes('What a counting violation of it adds to its person\'s points.', field: 'points')]
#[Describes('How many days a violation of it counts from when it happened.', field: 'countsForDays')]
#[Describes('Whether the person, and a guardian while they are under 18, is told of a violation of it. Left out for told.', field: 'personIsTold')]
#[Describes('What usually follows, which a new violation of it starts with. Left out for none.', field: 'usualConsequence')]
#[InputDefault('personIsTold', true)]
#[Example(['name' => 'Safety violation', 'description' => 'A rule of a tool\'s safe use broken.', 'points' => 2, 'countsForDays' => 365, 'personIsTold' => true, 'usualConsequence' => 'Retake the tool\'s safety training.'])]
final class CreateViolationTypeRequest extends ApiRequest
{
    use ViolationTypeRules;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->typeRules('required');
    }
}
