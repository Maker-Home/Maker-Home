<?php

declare(strict_types=1);

namespace App\Http\Requests\RecurringItems;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\ExpectedTotalField;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Contract\NamedInput;
use App\Support\Contract\PartOf;
use App\Support\Memberships\Money;
use Illuminate\Validation\Validator;

/**
 * The input of assigning an extra item to a person (docs/design.md SVC-2, PAY-16): the person, the term of
 * the item and whether its first part of a term is given without charge, as its preview takes them
 * ({@see PreviewItemAssignmentRequest}), why it is given without charge, which is given then and only then,
 * and the total the preview answered, which the assignment charges or is refused. Whether the person and the term exist is the operation's to answer, with `unknownReference`.
 */
#[Describes(PreviewItemAssignmentRequest::PERSON_WORDS, field: 'personId')]
#[Describes(PreviewItemAssignmentRequest::TERM_WORDS, field: 'itemPriceId')]
#[Describes(PreviewItemAssignmentRequest::WITHOUT_CHARGE_WORDS, field: 'withoutCharge')]
#[Describes('Why it is given without charge, for the record of money. Given exactly when withoutCharge is true.', field: 'reason', checkedBeyondRules: true)]
#[Describes(AssignItemRequest::EXPECTED_TOTAL_WORDS, field: ExpectedTotalField::FIELD)]
#[NamedInput(ExpectedTotalField::FIELD, ExpectedTotalField::SCHEMA)]
#[Describes(ExpectedTotalField::AMOUNT_WORDS, field: ExpectedTotalField::FIELD.'.amount')]
#[Describes(ExpectedTotalField::CURRENCY_WORDS, field: ExpectedTotalField::FIELD.'.currency')]
#[InputDefault('withoutCharge', false)]
#[Example(['personId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'itemPriceId' => 'Bn3vXc8LmQ2wRt6YpK9sJf', 'withoutCharge' => true, 'reason' => 'Included with an instructor\'s materials.', 'expectedTotal' => ['amount' => 0, 'currency' => 'USD']])]
#[PartOf('itemPriceId', 'itemId')]
final class AssignItemRequest extends ApiRequest
{
    /** What the contract says of the amount the caller was shown. */
    public const string EXPECTED_TOTAL_WORDS = ExpectedTotalField::WORDS_BEFORE.'previewItemAssignment of the same person, price and withoutCharge gave it as amountDue'.ExpectedTotalField::WORDS_AFTER;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            ...PreviewItemAssignmentRequest::fields(),
            'reason' => ['sometimes', 'string', 'min:1', 'max:2000'],
            ...ExpectedTotalField::rules(true),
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

    /**
     * The amount the caller was shown, which every assignment sends.
     *
     * @throws \LogicException When it is missing, which the rules never let by.
     */
    public function expectedTotal(): Money
    {
        return ExpectedTotalField::of($this) ?? throw new \LogicException('expectedTotal is required.');
    }
}
