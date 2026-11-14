<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Models\People\ProfileField;
use App\Models\People\ProfileFieldValue;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\People\NewProfileField;
use App\Support\People\ProfileFieldChange;
use App\Support\People\ProfileFieldValueToSet;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The fields the organization defines and people's values of them (docs/design.md MEM-13, DIR-1): the one
 * place a field is made, changed, retired, found and listed, and a value is set or cleared. Who may do so
 * is the permission function's; each change is audited.
 *
 * A retired field is found by nothing here but its key's being taken: it is listed nowhere, takes no
 * value and gives none, and the values written before stay as they were. A field of the class an admin
 * keeps for their own work is never offered in the directory. A caller sets only the values of fields
 * whose class they see of the person, so a member never writes a value they cannot read back; the whole
 * set is refused when one value is, and nothing of it is written.
 */
final readonly class ProfileFields
{
    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  CursorPager  $pager  Pages the list.
     * @param  MembershipDays  $days  The time now.
     */
    public function __construct(
        private ConnectionInterface $database,
        private CursorPager $pager,
        private MembershipDays $days,
    ) {}

    /**
     * Make a field.
     *
     * @param  NewProfileField  $field  Its facts.
     * @return ProfileField|Refusal A refusal with code `malformed` naming `key` for a key taken already, by
     *                              a field in use or retired, and naming `inDirectory` for a field of the
     *                              admins' class offered in the directory.
     */
    public function create(NewProfileField $field): ProfileField|Refusal
    {
        if ($field->inDirectory && ! $field->visibility->mayBeShownInDirectory()) {
            return self::adminFieldInDirectory();
        }

        return $this->database->transaction(function () use ($field): ProfileField|Refusal {
            if (ProfileField::query()->where('key', $field->key)->exists()) {
                return StandardRefusals::malformed(['key' => 'A field has this key already, or had it before it was retired.']);
            }
            $record = new ProfileField([
                'key' => $field->key,
                'name' => $field->name,
                'visibility' => $field->visibility,
                'in_directory' => $field->inDirectory,
                'retired_at' => null,
            ]);
            $record->save();

            return $record;
        });
    }

    /**
     * Change a field's name, who sees a value of it and whether it is offered in the directory: each sent,
     * and nothing else. A change that changes nothing writes nothing.
     *
     * @param  ProfileField  $field  The field, in use; it is given the stored values after the change.
     * @param  ProfileFieldChange  $change  What changes.
     * @return ProfileField|Refusal A refusal with code `malformed` naming `inDirectory` where the field
     *                              would be of the admins' class and offered in the directory.
     */
    public function change(ProfileField $field, ProfileFieldChange $change): ProfileField|Refusal
    {
        return $this->database->transaction(function () use ($field, $change): ProfileField|Refusal {
            $stored = ProfileField::query()->whereKey($field->id)->lockForUpdate()->firstOrFail();
            if ($change->name !== null) {
                $stored->name = $change->name;
            }
            if ($change->visibility !== null) {
                $stored->visibility = $change->visibility;
            }
            if ($change->inDirectory !== null) {
                $stored->in_directory = $change->inDirectory;
            }
            if ($stored->in_directory && ! $stored->visibility->mayBeShownInDirectory()) {
                return self::adminFieldInDirectory();
            }
            if ($stored->isDirty()) {
                $stored->save();
            }
            $field->setRawAttributes($stored->getAttributes(), true);

            return $field;
        });
    }

    /**
     * Retire a field now: it takes and gives no value from now on, and its key stays taken.
     *
     * @param  ProfileField  $field  The field, in use.
     */
    public function retire(ProfileField $field): void
    {
        $this->database->transaction(function () use ($field): void {
            $stored = ProfileField::query()->whereKey($field->id)->lockForUpdate()->firstOrFail();
            if ($stored->retired_at === null) {
                $stored->retired_at = CarbonImmutable::instance($this->days->now());
                $stored->save();
            }
        });
    }

    /**
     * A field in use, by its key, or null for one retired or never made.
     *
     * @param  string  $key  The key as it arrived.
     */
    public function find(string $key): ?ProfileField
    {
        return ProfileField::query()->where('key', $key)->whereNull('retired_at')->first();
    }

    /**
     * One page of the fields in use, by their keys.
     *
     * @param  PageRequest  $page  The page asked for.
     * @return Page<ProfileField>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = ProfileField::query()->whereNull('retired_at')->orderBy('key');

        /** @var Page<ProfileField>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * A person's values of the fields in use, in the fields' key order, each with its field.
     *
     * @param  Person  $person  The person.
     * @return list<array{0: ProfileField, 1: ProfileFieldValue}>
     */
    public function valuesOf(Person $person): array
    {
        $values = ProfileFieldValue::query()->where('person_id', $person->id)->get()->keyBy('profile_field_id');
        if ($values->isEmpty()) {
            return [];
        }
        $found = [];
        foreach (ProfileField::query()->whereIn('id', $values->keys()->all())->whereNull('retired_at')->orderBy('key')->get() as $field) {
            $value = $values->get($field->id);
            if ($value instanceof ProfileFieldValue) {
                $found[] = [$field, $value];
            }
        }

        return $found;
    }

    /**
     * Set or clear some of a person's values, under a lock on the person, all of them or none: a value
     * sent as text is set, one sent as null is cleared, and every other stays as it is. A value whose text
     * changes keeps whether it is shown in the directory; a value set anew is not shown until its person
     * chooses it.
     *
     * @param  Person  $person  The person.
     * @param  list<ProfileFieldValueToSet>  $values  The values.
     * @param  list<VisibilityClass>  $seen  The classes of the person's fields the caller sees.
     * @return true|Refusal A refusal with code `malformed` naming, by its place in the list, each value of
     *                      a field not in use, of a class the caller does not see, or named twice.
     */
    public function set(Person $person, array $values, array $seen): true|Refusal
    {
        return $this->database->transaction(function () use ($person, $values, $seen): true|Refusal {
            Person::query()->whereKey($person->id)->lockForUpdate()->firstOrFail();
            $fields = [];
            $problems = [];
            $named = [];
            foreach ($values as $index => $value) {
                $field = $this->find($value->fieldKey);
                if (isset($named[$value->fieldKey])) {
                    $problems["values.{$index}.fieldKey"] = 'This field is named twice.';
                } elseif ($field === null) {
                    $problems["values.{$index}.fieldKey"] = 'No field in use has this key.';
                } elseif (! in_array($field->visibility->visibilityClass(), $seen, true)) {
                    $problems["values.{$index}.fieldKey"] = 'This field is not one you may set for this person.';
                } else {
                    $fields[$index] = $field;
                }
                $named[$value->fieldKey] = true;
            }
            if ($problems !== []) {
                return StandardRefusals::malformed($problems);
            }
            foreach ($values as $index => $value) {
                $this->write($person, $fields[$index], $value->value);
            }

            return true;
        });
    }

    /**
     * Write one value: set, changed or cleared.
     *
     * @param  Person  $person  The person, locked.
     * @param  ProfileField  $field  The field, in use.
     * @param  ?string  $text  The text; null clears it.
     */
    private function write(Person $person, ProfileField $field, ?string $text): void
    {
        $stored = ProfileFieldValue::query()->where('person_id', $person->id)->where('profile_field_id', $field->id)->first();
        if ($text === null) {
            $stored?->delete();

            return;
        }
        if ($stored === null) {
            (new ProfileFieldValue(['profile_field_id' => $field->id, 'person_id' => $person->id, 'value' => $text, 'shown_in_directory' => false]))->save();

            return;
        }
        $stored->value = $text;
        if ($stored->isDirty()) {
            $stored->save();
        }
    }

    /**
     * The refusal of a field of the admins' class offered in the directory.
     */
    private static function adminFieldInDirectory(): Refusal
    {
        return StandardRefusals::malformed(['inDirectory' => 'A field only admins see is never shown in the directory.']);
    }
}
