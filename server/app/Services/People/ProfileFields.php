<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\RetiredProfileFieldUses;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\ProfileFieldVisibility;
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
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The fields the organization defines and people's values of them (docs/design.md MEM-13, DIR-1): the one
 * place a field is made, changed, retired, found and listed, and a value is set or cleared. Who may do so
 * is the permission function's; each change is audited.
 *
 * A retired field is found by nothing here but its key's being taken: it is listed nowhere and takes no
 * value, and the values written before are removed as it is retired, through the audit path, since a
 * value nobody can read or clear is personal data kept for nothing. A field's class is never made wider
 * while it has values, so a value is never read by more people than when it was written; a narrower
 * class goes through. A field of the class an admin keeps for their own work is never offered in the
 * directory. A caller sets only the values of fields
 * whose class they see of the person, so a member never writes a value they cannot read back; the whole
 * set is refused when one value is, and nothing of it is written.
 */
final readonly class ProfileFields
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages the list.
     * @param  MembershipDays  $days  The time now.
     * @param  RetiredProfileFieldUses  $uses  What else names a field, told as it is retired: the courses' lists of the fields their instructors may set.
     * @param  StandingPeople  $standing  Holds the person's row as every write of the person does.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private MembershipDays $days,
        private RetiredProfileFieldUses $uses,
        private StandingPeople $standing,
    ) {}

    /**
     * Make a field.
     *
     * @param  NewProfileField  $field  Its facts.
     * @return ProfileField|Refusal A refusal with code `malformed` naming `key` for a key taken already, by
     *                              a field in use or retired, and naming `inWebsiteDirectory` for a field of the
     *                              admins' class offered in the website directory.
     */
    public function create(NewProfileField $field): ProfileField|Refusal
    {
        if ($field->inWebsiteDirectory && ! $field->visibility->mayBeShownInWebsiteDirectory()) {
            return self::adminFieldInWebsiteDirectory();
        }

        return $this->connections->connection()->transaction(function () use ($field): ProfileField|Refusal {
            if (ProfileField::query()->where('key', $field->key)->exists()) {
                return StandardRefusals::malformed(['key' => 'A field has this key already, or had it before it was deleted.']);
            }
            $record = new ProfileField([
                'key' => $field->key,
                'name' => $field->name,
                'visibility' => $field->visibility,
                'in_website_directory' => $field->inWebsiteDirectory,
                'retired_at' => null,
            ]);
            $record->save();

            return $record;
        });
    }

    /**
     * Change a field's name, who sees a value of it and whether it is offered in the website directory: each sent,
     * and nothing else. A change that changes nothing writes nothing.
     *
     * @param  ProfileField  $field  The field, in use; it is given the stored values after the change.
     * @param  ProfileFieldChange  $change  What changes.
     * @return ProfileField|Refusal A refusal with code `malformed` naming `inWebsiteDirectory` where the field
     *                              would be of the admins' class and offered in the website directory, and
     *                              naming `visibility` for a class wider than the field's while it has
     *                              values; nothing changed.
     */
    public function change(ProfileField $field, ProfileFieldChange $change): ProfileField|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($field, $change): ProfileField|Refusal {
            $stored = ProfileField::query()->whereKey($field->id)->lockForUpdate()->firstOrFail();
            if ($change->name !== null) {
                $stored->name = $change->name;
            }
            if ($change->visibility !== null && $change->visibility->isWiderThan($stored->visibility)
                && ProfileFieldValue::query()->where('profile_field_id', $stored->id)->exists()) {
                return StandardRefusals::malformed(['visibility' => 'People have written values of this field for fewer readers. Delete it and make a new field to open it wider.']);
            }
            if ($change->visibility !== null) {
                $stored->visibility = $change->visibility;
            }
            if ($change->inWebsiteDirectory !== null) {
                $stored->in_website_directory = $change->inWebsiteDirectory;
            }
            if ($stored->in_website_directory && ! $stored->visibility->mayBeShownInWebsiteDirectory()) {
                return self::adminFieldInWebsiteDirectory();
            }
            if ($stored->isDirty()) {
                $stored->save();
            }
            $field->setRawAttributes($stored->getAttributes(), true);

            return $field;
        });
    }

    /**
     * Retire a field now: it takes no value from now on, its key stays taken, and every value of it is
     * removed, each through the audit path, in the same change.
     *
     * @param  ProfileField  $field  The field, in use.
     * @return int How many values were removed.
     */
    public function retire(ProfileField $field): int
    {
        return $this->connections->connection()->transaction(function () use ($field): int {
            $stored = ProfileField::query()->whereKey($field->id)->lockForUpdate()->firstOrFail();
            if ($stored->retired_at === null) {
                $stored->retired_at = CarbonImmutable::instance($this->days->now());
                $stored->save();
            }
            $removed = 0;
            foreach (ProfileFieldValue::query()->where('profile_field_id', $stored->id)->orderBy('id')->lockForUpdate()->get() as $value) {
                $value->delete();
                $removed++;
            }
            $this->uses->retired($stored);

            return $removed;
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
     * The fields in use among some keys, in their key order; a key of a field retired or never made is
     * left out.
     *
     * @param  list<string>  $keys  The keys.
     * @return list<ProfileField>
     */
    public function inUseByKeys(array $keys): array
    {
        return $keys === [] ? [] : array_values(ProfileField::query()->whereIn('key', array_values(array_unique($keys)))->whereNull('retired_at')->orderBy('key')->get()->all());
    }

    /**
     * One page of the fields in use, by their keys.
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  bool  $withAdminFields  Whether the fields of the class admins keep for their own work are
     *                                 listed too; left out, the list tells nobody what is recorded there.
     * @return Page<ProfileField>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page, bool $withAdminFields): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = ProfileField::query()->whereNull('retired_at')
            ->when(! $withAdminFields, static fn (Builder $query): Builder => $query->where('visibility', '!=', ProfileFieldVisibility::Admin->value))
            ->orderBy('key');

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
     * changes keeps whether it is shown in the website directory; a value set anew is not shown until its person
     * chooses it.
     *
     * @param  Person  $person  The person.
     * @param  list<ProfileFieldValueToSet>  $values  The values.
     * @param  list<VisibilityClass>  $seen  The classes of the person's fields the caller sees.
     * @param  list<string>  $listed  The keys of the fields the caller may set beyond those classes, as a course they teach the person in lists them (EVT-1).
     * @return true|Refusal A refusal with code `malformed` naming, by its place in the list, each value of
     *                      a field not in use, of a class the caller does not see, or named twice;
     *                      `notFound` where the person was merged into another while the call waited
     *                      for the lock (MEM-14).
     */
    public function set(Person $person, array $values, array $seen, array $listed = []): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($person, $values, $seen, $listed): true|Refusal {
            if (! $this->standing->stands($person)) {
                return StandardRefusals::notFound();
            }
            $fields = [];
            $problems = [];
            $named = [];
            foreach ($values as $index => $value) {
                $field = $this->find($value->fieldKey);
                if (isset($named[$value->fieldKey])) {
                    $problems["values.{$index}.fieldKey"] = 'This field is named twice.';
                } elseif ($field === null) {
                    $problems["values.{$index}.fieldKey"] = 'No field in use has this key.';
                } elseif (! in_array($field->visibility->visibilityClass(), $seen, true) && ! in_array($field->key, $listed, true)) {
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
     * A person's stored value of a field, or null where they have none.
     *
     * @param  Person  $person  The person.
     * @param  ProfileField  $field  The field.
     */
    public function valueOf(Person $person, ProfileField $field): ?ProfileFieldValue
    {
        return ProfileFieldValue::query()->where('person_id', $person->id)->where('profile_field_id', $field->id)->first();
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
            (new ProfileFieldValue(['profile_field_id' => $field->id, 'person_id' => $person->id, 'value' => $text, 'shown_in_website_directory' => false]))->save();

            return;
        }
        $stored->value = $text;
        if ($stored->isDirty()) {
            $stored->save();
        }
    }

    /**
     * The refusal of a field of the admins' class offered in the website directory.
     */
    private static function adminFieldInWebsiteDirectory(): Refusal
    {
        return StandardRefusals::malformed(['inWebsiteDirectory' => 'A field only admins see is never shown in the website directory.']);
    }
}
