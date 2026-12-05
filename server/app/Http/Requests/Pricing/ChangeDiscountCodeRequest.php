<?php

declare(strict_types=1);

namespace App\Http\Requests\Pricing;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Models\People\AffiliationType;
use App\Models\People\Person;
use App\Support\Api\InputRecords;
use App\Support\Contract\Describes;
use App\Support\Contract\MinimumFields;
use App\Support\Pricing\DiscountCodeChange;
use Illuminate\Validation\Validator;

/**
 * The input of changing a discount code (docs/design.md PAY-17): its words, its limits and its end, or its
 * end at once, the affiliation type it is limited to and whether it applies by itself, never what it takes off. Only the fields sent are changed, null lifting a limit, and a change that sends none
 * is refused.
 */
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed; a limit sent as null is lifted.')]
#[Describes('What the code is, as a line it takes something off says it.', field: 'words')]
#[Describes('The id of the one person who may use it; null for anyone.', field: 'forPersonId')]
#[Describes('How many uses it has in all; null for no limit. Uses already claimed stand.', field: 'usesAllowed')]
#[Describes('How many uses one person has; null for no limit.', field: 'usesPerPerson')]
#[Describes('The first day it may be used, in the organization\'s time zone.', field: 'startsOn')]
#[Describes('The last day it may be used, in the organization\'s time zone, on or after the first; null for no end. Today ends it after today; to stop it at once, send endNow.', field: 'endsOn', checkedBeyondRules: true)]
#[Describes('Sent as true, ends the code at once and for good: no quote or claim takes it from then on, whatever its days say, and the uses claimed stand. False is refused, since an ended code is never begun again.', field: 'endNow', checkedBeyondRules: true)]
#[Describes('The id of the affiliation type it is limited to; null for anyone. A retired type is refused as unknownReference, but a code that names one already keeps it.', field: 'affiliationTypeId')]
#[Describes('Whether it applies to people with that affiliation with no code typed. Only with an affiliation type, and never with a number of uses.', field: 'appliesByItself')]
final class ChangeDiscountCodeRequest extends ApiRequest
{
    /**
     * The fields, each optional.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'words' => ['sometimes', 'string', 'min:1', 'max:200'],
            'forPersonId' => ['sometimes', 'nullable', 'string', PlanFields::ID_PATTERN],
            'usesAllowed' => ['sometimes', 'nullable', 'integer:strict', 'min:1'],
            'usesPerPerson' => ['sometimes', 'nullable', 'integer:strict', 'min:1'],
            'startsOn' => ['sometimes', 'string', PlanFields::DAY_FORMAT],
            'endsOn' => ['sometimes', 'nullable', 'string', PlanFields::DAY_FORMAT],
            'endNow' => ['sometimes', 'boolean:strict'],
            'affiliationTypeId' => ['sometimes', 'nullable', 'string', PlanFields::ID_PATTERN],
            'appliesByItself' => ['sometimes', 'boolean:strict'],
        ];
    }

    /**
     * The checks the rules cannot state: for the days sent together, the last on or after the first
     * (against the days kept, the change itself is checked); and a code is only ever ended, never begun
     * again.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'endsOn' => function (Validator $validator): void {
                [$startsOn, $endsOn] = [$this->input('startsOn'), $this->input('endsOn')];
                if ($validator->errors()->isEmpty() && is_string($startsOn) && is_string($endsOn) && $endsOn < $startsOn) {
                    $validator->errors()->add('endsOn', 'A code ends on or after the day it starts.');
                }
            },
            'endNow' => function (Validator $validator): void {
                if ($this->input('endNow') === false) {
                    $validator->errors()->add('endNow', 'A code is ended by sending true; an ended code is never begun again.');
                }
            },
        ];
    }

    /**
     * The change asked for.
     */
    public function change(): DiscountCodeChange
    {
        $sent = array_values(array_filter(DiscountCodeChange::LIMITS, fn (string $limit): bool => array_key_exists($limit, $this->validated())));
        $words = $this->validated('words');
        $usesAllowed = $this->validated('usesAllowed');
        $usesPerPerson = $this->validated('usesPerPerson');
        $startsOn = $this->validated('startsOn');
        $endsOn = $this->validated('endsOn');

        return new DiscountCodeChange(
            sent: $sent,
            words: is_string($words) ? $words : null,
            forPerson: InputRecords::of($this)->one('forPersonId', Person::class),
            usesAllowed: is_int($usesAllowed) ? $usesAllowed : null,
            usesPerPerson: is_int($usesPerPerson) ? $usesPerPerson : null,
            startsOn: is_string($startsOn) ? $startsOn : null,
            endsOn: is_string($endsOn) ? $endsOn : null,
            endsNow: $this->validated('endNow') === true,
            affiliationType: InputRecords::of($this)->one('affiliationTypeId', AffiliationType::class),
            appliesByItself: is_bool($this->validated('appliesByItself')) ? $this->validated('appliesByItself') : null,
        );
    }
}
