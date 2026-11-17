<?php

declare(strict_types=1);

namespace App\Http\Requests\RecurringItems;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use Illuminate\Validation\Validator;

/**
 * The input of assigning an extra item to a person (docs/design.md SVC-2): the person, the term of the
 * item, whether its first part of a term is given without charge, and why, which is given then and only
 * then. Whether the person and the term exist is the operation's to answer, with `unknownReference`.
 */
#[Describes('The person given it.', field: 'personId')]
#[Describes('The term of the service, which names the service and how often it is billed.', field: 'itemPriceId')]
#[Describes('True to give its first part of a term without charge; its later terms are billed as any other. False charges it to the saved method of the person who pays for the holder.', field: 'withoutCharge')]
#[Describes('Why it is given without charge, for the record of money. Given exactly when withoutCharge is true.', field: 'reason', checkedBeyondRules: true)]
#[InputDefault('withoutCharge', false)]
#[Example(['personId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'itemPriceId' => 'Bn3vXc8LmQ2wRt6YpK9sJf', 'withoutCharge' => true, 'reason' => 'Included with an instructor\'s materials.'])]
final class AssignItemRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'personId' => ['required', 'string', PlanFields::ID_PATTERN],
            'itemPriceId' => ['required', 'string', PlanFields::ID_PATTERN],
            'withoutCharge' => ['sometimes', 'boolean:strict'],
            'reason' => ['sometimes', 'string', 'min:1', 'max:2000'],
        ];
    }

    /**
     * The check the rules cannot state: a reason is given exactly when the item is given without charge.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ['reason' => function (Validator $validator): void {
            $free = $this->input('withoutCharge', InputDefault::of(self::class, 'withoutCharge')) === true;
            if ($free !== $this->has('reason')) {
                $validator->errors()->add('reason', $free ? 'A service given without charge says why.' : 'Only a service given without charge takes a reason.');
            }
        }];
    }

    /**
     * The public id of the person given it.
     */
    public function personId(): string
    {
        return (string) $this->validated('personId');
    }

    /**
     * The public id of the term.
     */
    public function itemPriceId(): string
    {
        return (string) $this->validated('itemPriceId');
    }

    /**
     * Whether its first part of a term is given without charge.
     */
    public function withoutCharge(): bool
    {
        return $this->validated('withoutCharge', InputDefault::of(self::class, 'withoutCharge')) === true;
    }

    /**
     * Why it is given without charge; null where it is charged.
     */
    public function reason(): ?string
    {
        $reason = $this->validated('reason');

        return is_string($reason) ? $reason : null;
    }
}
