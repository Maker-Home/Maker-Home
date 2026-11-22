<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\EventGround\EventAccessInput;
use Illuminate\Validation\Validator;

/**
 * The input of setting what a registration for an event lets its holder into (docs/design.md EVT-34,
 * D122, EVT-39): the whole of it, each place by its id.
 */
#[Describes(EventAccessFields::WORDS)]
#[Describes(EventAccessFields::AREAS_WORDS, field: 'areaIds')]
#[Describes(EventAccessFields::AREA_ID_WORDS, field: 'areaIds.*')]
#[Describes(EventAccessFields::TOOLS_WORDS, field: 'tools', checkedBeyondRules: true)]
#[Describes(EventAccessFields::TOOL_ID_WORDS, field: 'tools.*.toolId')]
#[Describes(EventAccessFields::INSTRUCTOR_FIRST_WORDS, field: 'tools.*.instructorFirst')]
#[Describes(EventAccessFields::STARTS_BEFORE_WORDS, field: 'startsBeforeSeconds')]
#[Describes(EventAccessFields::ENDS_AFTER_WORDS, field: 'endsAfterSeconds')]
#[Describes(EventAccessFields::OUTSIDE_DOORS_WORDS, field: 'instructorFirstAtOutsideDoors')]
#[Describes(EventAccessFields::UNLOCK_AREAS_WORDS, field: 'unlockAreas', checkedBeyondRules: true)]
#[Describes(EventAccessFields::UNLOCK_AREA_ID_WORDS, field: 'unlockAreas.*.areaId')]
#[Describes(EventAccessFields::UNLOCK_SECONDS_WORDS, field: 'unlockAreas.*.unlockSeconds')]
#[Example(['areaIds' => ['Kq7mZx2NvR9tLb4WpY8sHd'], 'tools' => [['toolId' => 'Hn3pVw8QcT6rMa2XyJ5kLe', 'instructorFirst' => true]], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => [['areaId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'unlockSeconds' => 9000]]])]
final class SetEventAccessRequest extends ApiRequest
{
    /**
     * The fields, each required.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return EventAccessFields::rules(false);
    }

    /**
     * The checks the rules cannot state: no tool is sent twice, and each door kept unlocked is one of the
     * areas, named once.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ['tools' => EventAccessFields::after($this, false), 'unlockAreas' => EventAccessFields::unlockAfter($this, false)];
    }

    /**
     * What it lets its holder into, as sent.
     *
     * @throws \LogicException When it is read before the input was checked.
     */
    public function access(): EventAccessInput
    {
        return EventAccessFields::input($this, false) ?? throw new \LogicException('The access is read once the input has been checked.');
    }
}
