<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Person;
use App\ApiClient\ProfileField;
use App\ApiClient\ProfileFieldList;
use App\ApiClient\ProfileFieldValue;
use App\ApiClient\ProfileFieldVisibility;
use App\ApiClient\Refusal;
use App\Contracts\PooledReader;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\RecordTags;
use App\Support\Admin\Relationships;
use App\Support\Admin\SeveralCallSave;
use App\Support\Api\ShownRefusal;
use App\Support\IdentityDocuments;
use App\Support\Kit\NoPermission;
use Illuminate\Http\Request;

/**
 * The Details section of a person's page (docs/design.md ADM-2, MEM-1, MEM-13, AGE-1): the page's one form,
 * saved by the head's Save ({@see ChangePerson}). It holds the legal name, which only a caller who may correct
 * a person changes and which is drawn disabled for anyone else (D312); the display name, which a caller who
 * may change a person's details changes and which is drawn disabled for anyone else; the date of birth where
 * the read gave it or the caller may correct it, drawn disabled for a caller who may not correct it; and the
 * contact details and the emergency contact where the read gave them, drawn disabled for a caller who may not
 * change them. What the import source is in charge of (the legal name, the date of birth, the email address
 * and the phone) is drawn disabled and marked Imported, so it is not sent (MIG-25). The form carries the
 * values it was drawn with, so a save sends only what was typed otherwise, and the person's version tag as
 * the page read it ({@see RecordTags}).
 *
 * Where an ID check accepted the legal name (MEM-13), the form asks a reason under it, sent with a changed
 * legal name, and says on which day the check was made where the caller may see the person's checks, which
 * the page's read includes. On the caller's own record a locked legal name is drawn disabled, since nobody
 * changes their own after their ID check.
 *
 * After the emergency contact, one input for each field the organization defines whose class of the person
 * the read gave the caller, drawn by the field's type: the fields in use are read here (listProfileFields) in
 * the page's round after the person, and only where the read gave any such class. A refused read of the
 * fields is drawn in their place.
 *
 * Beside them, the groups Photo and Private photo, each with the picture the page read for the Overview's
 * reader ({@see PersonOverviewReader}), where the caller may read it, and the kit's photo field, drawn
 * disabled with the kit's sentence for a caller who may not set it. Save is drawn disabled with the kit's
 * sentence where the caller may make no call of the form.
 */
final class PersonDetailsReader implements PooledReader
{
    /** How many fields are read: one page, which holds every one in use. */
    public const int FIELDS_READ = 100;

    /** The calls the form's fields are saved by: a caller who may make none of them may save nothing. */
    public const array OPERATIONS = ['changePerson', 'setPersonLegalName', 'changePersonDateOfBirth', 'setPersonProfileFields', 'setPersonPhoto', 'removePersonPhoto', 'setPersonPrivatePhoto'];

    /** Whether the read was asked since the page opened. */
    private bool $asked = false;

    /** @var ?PendingCall<ProfileFieldList> The fields the organization defines; null where it was not asked. */
    private ?PendingCall $fields = null;

    /**
     * @param  PersonPageRecord  $record  The person, read in the page's first round.
     * @param  CurrentPerson  $access  What the caller may do.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  OrganizationTime  $time  The organization's time zone, which the check's day is in.
     * @param  RefusalsForPeople  $refusals  Makes a refused read of the fields fit to show.
     * @param  AdminFeedback  $feedback  Whether the other changes were saved before a later call was refused.
     */
    public function __construct(
        private readonly PersonPageRecord $record,
        private readonly CurrentPerson $access,
        private readonly ApiPool $pool,
        private readonly OrganizationTime $time,
        private readonly RefusalsForPeople $refusals,
        private readonly AdminFeedback $feedback,
    ) {}

    /**
     * Forget what was asked before.
     */
    public function open(): void
    {
        $this->asked = false;
        $this->fields = null;
    }

    /**
     * Ask, once, for the fields the organization defines, where the person was read and the read gave any
     * class of their values.
     */
    #[\Override]
    public function ask(): void
    {
        $person = $this->record->person();
        if ($this->asked || ! $person instanceof Person) {
            return;
        }
        $this->asked = true;
        if (array_filter(self::given($person), static fn (?array $values): bool => $values !== null) !== []) {
            $this->fields = $this->pool->listProfileFields(null, self::FIELDS_READ);
        }
    }

    /**
     * What the Details section draws, for the person as the page read them.
     *
     * @param  Request  $request  The page's request, with what the last sending of the form left.
     * @param  Person  $person  The person as read.
     * @return array<string, mixed>
     */
    public function shown(Request $request, Person $person): array
    {
        $this->ask();
        $relationships = Relationships::toPerson($person, $this->access);
        $accepting = IdentityDocuments::accepting($person, $person->included?->identityChecks->items ?? []);
        $mayAny = array_any(self::OPERATIONS, fn (string $operation): bool => $this->access->mayCallAs($operation, $relationships));

        return [
            'etag' => RecordTags::forForm($request, ChangePerson::FORM, $person->etag),
            'acceptedOn' => $accepting?->checkedAt->setTimezone($this->time->zone())->format('j M Y'),
            'mayCorrectName' => $this->access->mayCall('setPersonLegalName'),
            'mayChangeName' => $this->access->mayCallAs('changePerson', $relationships),
            'mayCorrectBirth' => $this->access->mayCall('changePersonDateOfBirth'),
            'mayChangeContact' => $this->access->mayCallAs('changePerson', $relationships),
            'ownFields' => $this->ownFields($person),
            'othersSaved' => SeveralCallSave::othersSaved($this->feedback),
            'mayChangePhoto' => $this->access->mayCallAs('setPersonPhoto', $relationships),
            'photoRemovable' => $this->access->mayCallAs('removePersonPhoto', $relationships) && $person->hasPhoto === true,
            'maySetPrivatePhoto' => $this->access->mayCall('setPersonPrivatePhoto'),
            'saveWhyOff' => $mayAny ? null : NoPermission::WORDS,
        ];
    }

    /**
     * The values of the fields the organization defines that the read gave, by their class; null for a
     * class it did not give.
     *
     * @param  Person  $person  The person as read.
     * @return array<string, ?list<ProfileFieldValue>>
     */
    private static function given(Person $person): array
    {
        return [
            ProfileFieldVisibility::Name->value => $person->nameFields,
            ProfileFieldVisibility::Profile->value => $person->profileFields,
            ProfileFieldVisibility::Admin->value => $person->adminFields,
        ];
    }

    /**
     * The fields the organization defines that the form draws for this person, each with the value on
     * record as the API answered it, in its type's form, or null for none: those of a class the read gave,
     * in the list's order; or the list's refusal fit to show.
     *
     * @param  Person  $person  The person as read.
     * @return list<array{field: ProfileField, value: string|int|float|bool|array<array-key, mixed>|\stdClass|null}>|ShownRefusal
     */
    private function ownFields(Person $person): array|ShownRefusal
    {
        $fields = $this->fields?->answer();
        if ($fields === null) {
            return [];
        }
        if ($fields instanceof Refusal) {
            return $this->refusals->forPerson($fields, 'listProfileFields');
        }
        $given = self::given($person);
        $drawn = [];
        foreach ($fields->items as $field) {
            $visibility = $field->visibility instanceof ProfileFieldVisibility ? $field->visibility->value : $field->visibility;
            $values = $given[$visibility] ?? null;
            if ($values === null) {
                continue;
            }
            $held = array_values(array_filter($values, static fn (ProfileFieldValue $value): bool => $value->fieldKey === $field->key));
            $drawn[] = ['field' => $field, 'value' => $held === [] ? null : $held[0]->value];
        }

        return $drawn;
    }
}
