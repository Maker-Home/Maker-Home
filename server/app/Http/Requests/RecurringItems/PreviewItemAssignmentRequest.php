<?php

declare(strict_types=1);

namespace App\Http\Requests\RecurringItems;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Contract\PartOf;

/**
 * The input of asking what assigning an extra item would charge (docs/design.md SVC-2): the person, the
 * term of the item and whether its first part of a term would be given without charge. The assignment sends
 * the same, with why it is given without charge and the total this answered ({@see AssignItemRequest}).
 * Whether the person and the term exist is the operation's to answer, with `unknownReference`.
 */
#[Describes(PreviewItemAssignmentRequest::PERSON_WORDS, field: 'personId')]
#[Describes(PreviewItemAssignmentRequest::TERM_WORDS, field: 'itemPriceId')]
#[Describes(PreviewItemAssignmentRequest::WITHOUT_CHARGE_WORDS, field: 'withoutCharge')]
#[InputDefault('withoutCharge', false)]
#[Example(['personId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'itemPriceId' => 'Bn3vXc8LmQ2wRt6YpK9sJf', 'withoutCharge' => false])]
#[PartOf('itemPriceId', 'itemId')]
final class PreviewItemAssignmentRequest extends ApiRequest
{
    /** What the contract says of the person. */
    public const string PERSON_WORDS = 'The person given it.';

    /** What the contract says of the term. */
    public const string TERM_WORDS = 'The term of the service, which names the service and how often it is billed.';

    /** What the contract says of whether it is given without charge. */
    public const string WITHOUT_CHARGE_WORDS = 'True to give its first part of a term without charge; its later terms are billed as any other. False charges it to the saved method of the person who pays for the holder.';

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return self::fields();
    }

    /**
     * The rules of the person, the term and whether it is without charge, which the assignment checks the same way.
     *
     * @return array<string, list<mixed>>
     */
    public static function fields(): array
    {
        return [
            'personId' => ['required', 'string', PlanFields::ID_PATTERN],
            'itemPriceId' => ['required', 'string', PlanFields::ID_PATTERN],
            'withoutCharge' => ['sometimes', 'boolean:strict'],
        ];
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
     * Whether its first part of a term would be given without charge.
     */
    public function withoutCharge(): bool
    {
        return $this->validated('withoutCharge', InputDefault::of(self::class, 'withoutCharge')) === true;
    }
}
