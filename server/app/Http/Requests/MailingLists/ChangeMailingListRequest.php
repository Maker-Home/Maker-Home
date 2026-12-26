<?php

declare(strict_types=1);

namespace App\Http\Requests\MailingLists;

use App\Enums\MailingLists\MailingListCharge;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\MinimumFields;
use App\Support\MailingLists\MailingListChange;
use Illuminate\Validation\Validator;

/**
 * The input of changing a mailing list (MSG-3, MIG-25): only the fields sent are changed, and
 * a change that sends none is refused. Taking a list into this system's charge is done once, for good;
 * retiring one is an act of its own.
 */
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed. A list the import source is in charge of takes no change but being taken into this system\'s charge, which may be sent with others.')]
#[Describes('What the list is called, one line; a list always has a name.', field: 'name', checkedBeyondRules: true)]
#[Describes('What the list is for.', field: 'description')]
#[Describes('Whether the public may ask to join it: a subscribed list only.', field: 'openToPublic')]
#[Describes('system to take the list into this system\'s charge, once and for good: from then on it is changed here and the import leaves it alone. A list is never handed back.', field: 'inCharge')]
#[Example(['inCharge' => 'system'])]
final class ChangeMailingListRequest extends ApiRequest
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
            'name' => ['sometimes', 'string', 'min:1', 'max:'.MailingListFields::NAME_MAX, MailingListFields::LINE_PATTERN],
            'description' => ['sometimes', 'string', 'max:'.MailingListFields::DESCRIPTION_MAX, MailingListFields::TEXT_PATTERN],
            'openToPublic' => ['sometimes', 'boolean:strict'],
            'inCharge' => ['sometimes', 'string', 'in:'.MailingListCharge::System->value],
        ];
    }

    /**
     * The check the rules cannot state: a name sent is not empty.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        $name = $this->input('name');

        return [
            'name' => static function (Validator $validator) use ($name): void {
                if ($name === '') {
                    $validator->errors()->add('name', 'A list has a name.');
                }
            },
        ];
    }

    /**
     * The change asked for.
     */
    public function change(): MailingListChange
    {
        $name = $this->validated('name');
        $description = $this->validated('description');
        $open = $this->validated('openToPublic');

        return new MailingListChange(
            name: is_string($name) ? $name : null,
            description: is_string($description) ? $description : null,
            openToPublic: is_bool($open) ? $open : null,
            takeIntoCharge: $this->validated('inCharge') === MailingListCharge::System->value,
        );
    }
}
