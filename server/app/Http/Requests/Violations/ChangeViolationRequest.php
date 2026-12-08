<?php

declare(strict_types=1);

namespace App\Http\Requests\Violations;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of changing a violation (docs/design.md VIO-8): what happened, the words for the person, what
 * follows, where and the links, each left out to keep it. A wrong type or day is withdrawn and recorded again.
 */
#[Describes('What happened, in the admins\' words.', field: 'happened')]
#[Describes('The words for the person. Null to clear them.', field: 'wordsForPerson')]
#[Describes('What follows. Null to clear it.', field: 'consequence')]
#[Describes('Where it happened, an area; null to name no place. Not sent with toolId.', field: 'areaId')]
#[Describes('Where it happened, a tool; null to name no place. Not sent with areaId.', field: 'toolId')]
#[Describes('Up to ten links to evidence, each an https address, replacing those it has.', field: 'links')]
#[Example(['consequence' => 'Retake the lathe\'s safety training.'])]
final class ChangeViolationRequest extends ApiRequest
{
    use ViolationTextRules;

    /**
     * The fields, each optional.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->textRules('sometimes', true);
    }
}
