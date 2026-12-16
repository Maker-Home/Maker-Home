<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Api\InputIdNames;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\PartOf;
use App\Support\Sessions\GuestRule;

/**
 * The input of an admin registering a person for a session (docs/design.md EVT-3): the person, why, and
 * whether it is given at no charge. Whether the person may be given is the operation's to answer, with
 * `unknownReference`.
 */
#[Describes('The person to register.', field: 'personId')]
#[Describes('Why the admin registers them, kept with the registration.', field: 'reason')]
#[Describes('True to give the seat at no charge, which confirms the registration at once. False raises an invoice to the person for the seat and the materials, left for them to pay; nobody\'s saved method is charged.', field: 'withoutCharge')]
#[Example(['personId' => 'Kq7m8sHd', 'reason' => 'Helping the instructor set up.', 'withoutCharge' => true])]
#[Describes('The pricing level of the person\'s seat, by its id (EVT-43): needed where the session offers several, and left out where it offers one. A level that is not one the session offers is refused with unknownReference, one sold out with pricingLevelSoldOut, and none where the session offers several with invalidArgument.', field: 'pricingLevelId')]
#[Describes('How many guests the person brings, 0 to 8, where the session takes them: each takes a seat, and none is named. Left out for none.', field: 'guestCount')]
#[PartOf('pricingLevelId', 'sessionId')]
final class RegisterPersonForSessionRequest extends ApiRequest
{
    /** The most characters a reason has. */
    public const int REASON_MAX = 500;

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
            'reason' => ['required', 'string', 'min:1', 'max:'.self::REASON_MAX],
            'withoutCharge' => ['required', 'boolean:strict'],
            'guestCount' => ['sometimes', 'integer:strict', 'min:0', 'max:'.GuestRule::MOST],
            'pricingLevelId' => ['sometimes', 'string', 'regex:'.InputIdNames::ID_PATTERN],
        ];
    }

    /**
     * The public id of the person.
     */
    public function personId(): string
    {
        return (string) $this->validated('personId');
    }

    /**
     * Why.
     */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }

    /**
     * Whether it is given at no charge.
     */
    public function withoutCharge(): bool
    {
        return (bool) $this->validated('withoutCharge');
    }

    /**
     * How many guests the first person registered brings; 0 where none was sent.
     */
    public function guestCount(): int
    {
        $count = $this->validated('guestCount');

        return is_int($count) ? $count : 0;
    }

    /**
     * The pricing level of the person's seat, as sent; null where none was sent.
     */
    public function pricingLevelId(): ?string
    {
        $id = $this->validated('pricingLevelId');

        return is_string($id) ? $id : null;
    }
}
