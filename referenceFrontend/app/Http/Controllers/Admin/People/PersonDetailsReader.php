<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\PermissionKey;
use App\ApiClient\Person;
use App\ApiClient\PersonInclude;
use App\ApiClient\PersonNote;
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
 * The Details section of a person's page (ADM-2, MEM-1, MEM-13, AGE-1): the page's one form,
 * saved by the head's Save ({@see ChangePerson}). It holds the legal name, which only a caller who may correct
 * a person changes and which is drawn disabled for anyone else (docs/codingStandards.md, Pages); the display name, which a caller who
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
 * After them, the Notes card: the note admins keep on the person (readPersonNote, ADM-2), read in the page's
 * round after the person only for a caller who may read it, in one plain box saved by the same Save
 * ({@see ChangePerson}). It is drawn disabled with the kit's sentence, and empty, for a caller who may not read
 * it, and disabled for one who may read it and not set it. A refused read is drawn in its place. The form
 * carries the note as it was drawn and the note's own version tag ({@see NOTE_TAG}), drawn again from what was
 * sent where the form is ({@see RecordTags::keptFromSending()}).
 *
 * Beside them, the groups Photo and Private photo, each with the picture the page read for the Overview's
 * reader ({@see PersonOverviewReader}), where the caller may read it, and the kit's picture field, drawn
 * disabled with the kit's sentence for a caller who may not set it. Save is drawn disabled with the kit's
 * sentence where the caller may make no call of the form.
 */
final class PersonDetailsReader implements PooledReader
{
    /** How many fields are read: one page, which holds every one in use. */
    public const int FIELDS_READ = 100;

    /** The calls the form's fields are saved by: a caller who may make none of them may save nothing. */
    public const array OPERATIONS = ['changePerson', 'setPersonLegalName', 'setPersonProfileFields', 'setPersonNote', 'setPersonPhoto', 'removePersonPhoto', 'setPersonPrivatePhoto'];

    /** The form's field of the note. */
    public const string NOTE = 'note';

    /** The longest note the API takes, in characters. */
    public const int NOTE_MAX_LENGTH = 10000;

    /** The form's field of the note's version tag, apart from the person's, since the note is a record of its own. */
    public const string NOTE_TAG = 'noteEtag';

    /** Whether the read was asked since the page opened. */
    private bool $asked = false;

    /** @var ?PendingCall<ProfileFieldList> The fields the organization defines; null where none was asked. */
    private ?PendingCall $fields = null;

    /** The note on the person as the person's read gave it under its include `note`; null where it did not. */
    private ?PersonNote $includedNote = null;

    /** @var ?PendingCall<PersonNote> The note on the person, read alone where the person's read did not give it; null where none was asked. */
    private ?PendingCall $note = null;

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
        $this->note = null;
        $this->includedNote = null;
        if ($this->access->mayCall('readPersonNote')) {
            $this->record->include(PersonInclude::Note);
        }
    }

    /**
     * Ask, once, for the fields the organization defines, where the person was read and the read gave any
     * class of their values, and for the note on the person, where the caller may read it and the person's read did not give it.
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
        $this->includedNote = $person->included?->note;
        if ($this->includedNote === null && $this->access->mayCall('readPersonNote')) {
            $this->note = $this->pool->readPersonNote($person->id);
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
            'mayCorrectBirth' => $this->access->allows(PermissionKey::MembersDateOfBirthEdit),
            'mayChangeContact' => $this->access->mayCallAs('changePerson', $relationships),
            'ownFields' => $this->ownFields($person),
            'othersSaved' => SeveralCallSave::othersSaved($this->feedback),
            ...$this->noteShown($request),
            'mayChangePhoto' => $this->access->mayCallAs('setPersonPhoto', $relationships),
            'photoRemovable' => $this->access->mayCallAs('removePersonPhoto', $relationships) && $person->photoUrl !== null,
            'maySetPrivatePhoto' => $this->access->mayCall('setPersonPrivatePhoto'),
            'saveWhyOff' => $mayAny ? null : NoPermission::WORDS,
        ];
    }

    /**
     * What the Notes card draws: the note as read, or the refusal of its read fit to show, or null where none was
     * read; whether the caller may read it and set it; and the note and its tag as the form carries them,
     * from what was sent where the form is drawn again from it.
     *
     * @param  Request  $request  The page's request, with what the last sending of the form left.
     * @return array{note: PersonNote|ShownRefusal|null, mayReadNote: bool, mayEditNote: bool, noteDrawn: string, noteTag: string}
     */
    private function noteShown(Request $request): array
    {
        $result = $this->includedNote ?? $this->note?->answer();
        $note = $result instanceof Refusal ? $this->refusals->forPerson($result, 'readPersonNote') : $result;
        $kept = RecordTags::keptFromSending($request, ChangePerson::FORM);
        $drawn = $kept ? $request->old(PersonInput::DRAWN.'.'.self::NOTE) : ($note instanceof PersonNote ? $note->text : null);
        $tag = $kept ? $request->old(self::NOTE_TAG) : ($note instanceof PersonNote ? $note->etag : null);

        return [
            'note' => $note,
            'mayReadNote' => $this->access->mayCall('readPersonNote'),
            'mayEditNote' => $this->access->mayCall('setPersonNote'),
            'noteDrawn' => is_string($drawn) ? $drawn : '',
            'noteTag' => is_string($tag) ? $tag : '',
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
