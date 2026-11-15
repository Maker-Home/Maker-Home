<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Http\Requests\Agreements\AgreementFields;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Registrations\WaiverSigning;
use Illuminate\Validation\Validator;

/**
 * The input of registering for an event (docs/design.md EVT-3, AGE-6, AGR-2): the event, the children
 * registered along with the person, and the waiver where it is signed in the same call. Whether the event
 * and each child may be given is the operation's to answer, with `unknownReference`.
 */
#[Describes('The event to register for.', field: 'eventId')]
#[Describes('Children the caller is guardian of, registered along with the person in the same call, each taking a seat on the same invoice. A child whose age comes with a guardian is registered this way, with the guardian. Left out for none.', field: 'childIds')]
#[Describes('The waiver, signed in this call for whoever registered is not current in it: the caller for themselves, and as guardian for each child. Left out where everyone is current in it, or the event asks none.', field: 'waiver')]
#[Describes('The number of the waiver\'s version read and signed, which must be its current version.', field: 'waiver.versionNumber')]
#[Describes('The name, as typed by the caller. One line that holds at least one letter, of any script.', field: 'waiver.nameAsSigned', checkedBeyondRules: true)]
#[Example(['eventId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'childIds' => ['Bn3vXc8LmQ2wRt6YpK9sJf'], 'waiver' => ['versionNumber' => 1, 'nameAsSigned' => 'Example Person']])]
final class RegisterForEventRequest extends ApiRequest
{
    /** The most children registered along in one call. */
    public const int MOST_CHILDREN = 8;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'eventId' => ['required', 'string', PlanFields::ID_PATTERN],
            'childIds' => ['sometimes', 'list', 'max:'.self::MOST_CHILDREN],
            'childIds.*' => ['string', PlanFields::ID_PATTERN, 'distinct'],
            'waiver' => ['sometimes', 'array', 'min:1'],
            'waiver.versionNumber' => ['required_with:waiver', 'integer:strict', 'min:1'],
            'waiver.nameAsSigned' => ['required_with:waiver', 'string', 'min:1', AgreementFields::ONE_LINE, AgreementFields::NAME_MAX],
        ];
    }

    /**
     * The check the rules cannot state: a name as signed holds a letter, of any script, and is one line.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ['waiver.nameAsSigned' => function (Validator $validator): void {
            $value = $this->input('waiver.nameAsSigned');
            $problem = is_string($value) ? AgreementFields::nameAsSignedProblem($value) : null;
            if ($problem !== null) {
                $validator->errors()->add('waiver.nameAsSigned', $problem);
            }
        }];
    }

    /**
     * The public id of the event.
     */
    public function eventId(): string
    {
        return (string) $this->validated('eventId');
    }

    /**
     * The public ids of the children, in the order sent.
     *
     * @return list<string>
     */
    public function childIds(): array
    {
        $ids = $this->validated('childIds');

        return is_array($ids) ? array_values(array_map(static fn (mixed $id): string => is_string($id) ? $id : '', $ids)) : [];
    }

    /**
     * The waiver signed in the call; null for none.
     */
    public function waiver(): ?WaiverSigning
    {
        $waiver = $this->validated('waiver');
        if (! is_array($waiver)) {
            return null;
        }

        return new WaiverSigning((int) ($waiver['versionNumber'] ?? 0), (string) ($waiver['nameAsSigned'] ?? ''));
    }
}
