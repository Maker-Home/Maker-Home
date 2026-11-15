<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\MinimumFields;
use App\Support\Events\EventInput;
use Illuminate\Validation\Validator;

/**
 * The input of changing an event's facts (docs/design.md EVT-1, EVT-5, EVT-12, EVT-28, EVT-29): only the
 * facts sent change, and a change that sends none is refused. Its times and its place change with
 * setEventMeetings alone.
 */
#[MinimumFields(1)]
#[Describes('Only the facts sent are changed.')]
#[Describes('What it is called, one line.', field: 'title')]
#[Describes('What it is, as plain text, whole.', field: 'description')]
#[Describes('The public ids of its categories, one to eight; a retired one it names already may stay.', field: 'categoryIds')]
#[Describes('The course a class teaches; null for a general event. Nothing is taken from the course.', field: 'courseId')]
#[Describes('Who it is for. A published event is never made private: that is refused with privateNotPublished.', field: 'audience')]
#[Describes('How a person comes. With none its prices are zero and it has no seat limit; with elsewhere it states none.', field: 'registration')]
#[Describes('How many people may attend; null for no limit.', field: 'seats')]
#[Describes('The prices sent change, each in the organization\'s currency; null for none stated.', field: 'prices')]
#[Describes('A member\'s price.', field: 'prices.member')]
#[Describes('A count of minor units, zero or more.', field: 'prices.member.amount')]
#[Describes('An ISO 4217 currency code.', field: 'prices.member.currency')]
#[Describes('A nonmember\'s price.', field: 'prices.nonmember')]
#[Describes('A count of minor units, zero or more.', field: 'prices.nonmember.amount')]
#[Describes('An ISO 4217 currency code.', field: 'prices.nonmember.currency')]
#[Describes('The materials fee.', field: 'prices.materialsFee')]
#[Describes('A count of minor units, zero or more.', field: 'prices.materialsFee.amount')]
#[Describes('An ISO 4217 currency code.', field: 'prices.materialsFee.currency')]
#[Describes('Whether it asks the liability waiver.', field: 'waiverAsked')]
#[Describes('Its age lines, which replace those it has: each band once, by the age it starts at.', field: 'ageLines', checkedBeyondRules: true)]
#[Describes('The hours before its first meeting until which a person who cancels is given back everything they paid.', field: 'cancelHoursBefore')]
#[Describes('The share of what was paid given back to a person who cancels after that and before it starts, in whole percent.', field: 'refundPercentAfter')]
#[Describes('When registration closes, where before the first meeting starts; null for when it starts. A moment after the start is read as the start.', field: 'registrationClosesAt')]
final class ChangeEventRequest extends ApiRequest
{
    /**
     * The fields, each optional.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return EventFields::factRules(false);
    }

    /**
     * The checks the rules cannot state.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return EventFields::after($this);
    }

    /**
     * The facts sent.
     */
    public function facts(): EventInput
    {
        return EventFields::input($this);
    }
}
