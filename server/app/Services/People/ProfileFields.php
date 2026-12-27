<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\NamedLock;
use App\Contracts\People\RetiredProfileFieldUses;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\ProfileFieldVisibility;
use App\Models\People\Person;
use App\Models\People\ProfileField;
use App\Models\People\ProfileFieldValue;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Contract\AtMost;
use App\Support\People\NewProfileField;
use App\Support\People\ProfileFieldChange;
use App\Support\People\ProfileFieldValueCheck;
use App\Support\People\ProfileFieldValueToSet;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The fields the organization defines and people's values of them (MEM-13, DIR-1): the one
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
 *
 * A field's type is chosen when it is made and never changes; a field of a type that chooses from a list
 * has its choices, which may be changed whole. Every value set is held to its field's type here, by
 * {@see ProfileFieldValueCheck}, and nowhere else. A choice taken off the list stays on each person who has
 * it, and is taken when sent back unchanged.
 */
final readonly class ProfileFields
{
    /** The refusal of a field only admins see that would be offered in the website directory. */
    public const string ADMIN_FIELD_IN_WEBSITE_DIRECTORY = 'You can\'t show a field only admins see in the website directory.';

    /** The refusal of a key that is taken. */
    public const string KEY_TAKEN = 'You can\'t use this key. A field has it already, or had it before it was deleted.';

    /** The most choices a field has. */
    public const int CHOICES_MAX = 100;

    /** The most characters a choice has. */
    public const int CHOICE_LENGTH_MAX = 100;

    /** The lock a field is made under, so the count of those in use is taken one at a time. */
    private const string MAKE_LOCK = 'profileFields.make';

    /** How long a making waits for another to finish, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /** The column a page of fields counts each field's values in. */
    private const string VALUE_COUNT = 'value_count';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages the list.
     * @param  MembershipDays  $days  The time now.
     * @param  RetiredProfileFieldUses  $uses  What else names a field, told as it is retired: the programs' lists of the fields their instructors may set.
     * @param  UnmergedPeople  $standing  Holds the person's row as every write of the person does.
     * @param  NamedLock  $locks  The lock fields are made under, one at a time.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private MembershipDays $days,
        private RetiredProfileFieldUses $uses,
        private UnmergedPeople $standing,
        private NamedLock $locks,
    ) {}

    /**
     * Make a field.
     *
     * @param  NewProfileField  $field  Its facts.
     * @return ProfileField|Refusal A refusal with code `invalidArgument` naming `key` for a key taken already, by
     *                              a field in use or retired, naming `inWebsiteDirectory` for a field of the
     *                              admins' class offered in the website directory, and naming `choices`, or
     *                              the one choice at fault, for choices missing, refused or not fit, or with no
     *                              field where {@see AtMost::MOST_IN_RECORD} fields are in use already.
     *
     * @throws \RuntimeException When another field being made holds the lock past the wait.
     */
    public function create(NewProfileField $field): ProfileField|Refusal
    {
        if ($field->inWebsiteDirectory && ! $field->visibility->mayBeShownInWebsiteDirectory()) {
            return self::adminFieldInWebsiteDirectory();
        }
        if (! $field->type->hasChoices() && $field->choices !== null) {
            return StandardRefusals::invalidArgument(['choices' => 'Only Single choice and Multiple choice fields have choices.']);
        }
        if ($field->type->hasChoices() && $field->choices === null) {
            return StandardRefusals::invalidArgument(['choices' => 'A Single choice or Multiple choice field needs its choices.']);
        }
        $choices = $field->choices === null ? null : self::choices($field->choices);
        if ($choices instanceof Refusal) {
            return $choices;
        }

        return $this->connections->connection()->transaction(function () use ($field, $choices): ProfileField|Refusal {
            if (ProfileField::query()->where('key', $field->key)->exists()) {
                return StandardRefusals::invalidArgument(['key' => self::KEY_TAKEN]);
            }
            // Fields are made one at a time under one lock, so two made at once are counted one after the other.
            if (! $this->locks->acquireForTransaction(self::MAKE_LOCK, self::LOCK_WAIT_SECONDS)) {
                throw new \RuntimeException('Another profile field is still being made.');
            }
            if (ProfileField::query()->whereNull('retired_at')->count() >= AtMost::MOST_IN_RECORD) {
                return new Refusal(RefusalCode::InvalidArgument, 'You can have at most '.AtMost::MOST_IN_RECORD.' profile fields in use. Retire one before you add another.', 'There are '.AtMost::MOST_IN_RECORD.' profile fields in use, the most there are.');
            }
            $record = new ProfileField([
                'key' => $field->key,
                'name' => $field->name,
                'type' => $field->type,
                'choices' => $choices,
                'visibility' => $field->visibility,
                'in_website_directory' => $field->inWebsiteDirectory,
                'retired_at' => null,
            ]);
            $record->save();

            return $record;
        });
    }

    /**
     * Change a field's name, who sees a value of it, whether it is offered in the website directory and the
     * choices of a field of a type that has them: each sent, and nothing else. A change that changes nothing
     * writes nothing. No value held changes: a choice taken off or reworded stays on each person who has it.
     *
     * @param  ProfileField  $field  The field, in use; it is given the stored values after the change.
     * @param  ProfileFieldChange  $change  What changes.
     * @return ProfileField|Refusal A refusal with code `invalidArgument` naming `inWebsiteDirectory` where the field
     *                              would be of the admins' class and offered in the website directory, and
     *                              naming `visibility` for a class wider than the field's while it has
     *                              values, and naming `choices`, or the one choice at fault, for choices
     *                              sent for a field of a type without them or not fit; nothing changed.
     */
    public function change(ProfileField $field, ProfileFieldChange $change): ProfileField|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($field, $change): ProfileField|Refusal {
            $stored = ProfileField::query()->whereKey($field->id)->lockForUpdate()->firstOrFail();
            if ($change->name !== null) {
                $stored->name = $change->name;
            }
            if ($change->choices !== null) {
                if (! $stored->type->hasChoices()) {
                    return StandardRefusals::invalidArgument(['choices' => 'Only Single choice and Multiple choice fields have choices.']);
                }
                $choices = self::choices($change->choices);
                if ($choices instanceof Refusal) {
                    return $choices;
                }
                $stored->choices = $choices;
            }
            if ($change->visibility !== null && $change->visibility->isWiderThan($stored->visibility)
                && ProfileFieldValue::query()->where('profile_field_id', $stored->id)->exists()) {
                return StandardRefusals::invalidArgument(['visibility' => 'You can\'t show this field to more people while people have values for it. Delete it and make a new field.']);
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
            $this->uses->handleFieldRetired($stored);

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
     * One page of the fields in use, by their keys, each with how many people have a value of it, counted in
     * the page's own statement ({@see valueCount()}).
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  bool  $withAdminFields  Whether the fields of the class admins keep for their own work are
     *                                 listed too; left out, the list tells nobody what is recorded there.
     * @return Page<ProfileField>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(PageRequest $page, bool $withAdminFields): Page|Refusal
    {
        $query = $this->listQuery($withAdminFields)->select('profile_fields.*')
            ->selectSub(ProfileFieldValue::query()->selectRaw('count(*)')->whereColumn('profile_field_values.profile_field_id', 'profile_fields.id'), self::VALUE_COUNT);

        /** @var Page<ProfileField>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * A field's neighbors in the list of fields, read from the same query as a page of it ({@see self::page()}):
     * the fields on either side of it, its place and the total. A field of the admins' class, asked by a caller
     * the list does not give those fields to, is none of the caller's.
     *
     * @param  ProfileField  $field  The field, in use.
     * @param  bool  $withAdminFields  Whether the fields of the class admins keep for their own work are listed
     *                                 to the caller, as the list answers it.
     * @return Neighbors<ProfileField>|false False for a field the list does not give the caller.
     */
    public function neighbors(ProfileField $field, bool $withAdminFields): Neighbors|false
    {
        if (! $withAdminFields && $field->visibility === ProfileFieldVisibility::Admin) {
            return false;
        }

        /** @var Neighbors<ProfileField> */
        return $this->pager->neighbors($this->listQuery($withAdminFields), $field);
    }

    /**
     * How many people have a value of a field: counted with the field where a page read it, and counted now
     * otherwise. Derived, never stored.
     */
    public function valueCount(ProfileField $field): int
    {
        $counted = $field->getAttributes()[self::VALUE_COUNT] ?? null;

        return is_numeric($counted) ? (int) $counted : ProfileFieldValue::query()->where('profile_field_id', $field->id)->count();
    }

    /**
     * A person's values of the fields in use, in the fields' key order, each with its field.
     *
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
     * sent is held to its field's type and set as {@see ProfileFieldValueCheck} stores it, one sent as null
     * is cleared, and every other stays as it is. A value that changes keeps whether it is shown in the
     * website directory; a value set anew is not shown until its person chooses it.
     *
     * @param  list<VisibilityClass>  $seen  The classes of the person's fields the caller sees.
     * @param  list<string>  $listed  The keys of the fields the caller may set beyond those classes, as a program they teach the person in lists them (EVT-1).
     * @param  string  $list  The name of the list the call sent the values in, which a refusal names each by its place in.
     * @param  list<ProfileFieldValueToSet>  $values  The values.
     * @return true|Refusal A refusal with code `invalidArgument` naming, by its place in the list, each value of
     *                      a field not in use, of a class the caller does not see, or named twice, and
     *                      each value that does not fit its field's type; `notFound` where the person was
     *                      merged into another while the call waited for the lock (MEM-14).
     */
    public function set(Person $person, array $values, array $seen, array $listed = [], string $list = 'values'): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($person, $values, $seen, $listed, $list): true|Refusal {
            if (! $this->standing->stands($person)) {
                return StandardRefusals::notFound();
            }
            $fields = [];
            $checked = [];
            $problems = [];
            $named = [];
            foreach ($values as $index => $value) {
                $field = $this->find($value->fieldKey);
                if (isset($named[$value->fieldKey])) {
                    $problems["{$list}.{$index}.fieldKey"] = 'This field is named twice.';
                } elseif ($field === null) {
                    $problems["{$list}.{$index}.fieldKey"] = 'No field in use has this key.';
                } elseif (! in_array($field->visibility->visibilityClass(), $seen, true) && ! in_array($field->key, $listed, true)) {
                    $problems["{$list}.{$index}.fieldKey"] = 'This field is not one you may set for this person.';
                } else {
                    $fields[$index] = $field;
                    $checked[$index] = ProfileFieldValueCheck::of($field, $value->value, $this->valueOf($person, $field)?->value);
                    if ($checked[$index]->refusal !== null) {
                        $problems["{$list}.{$index}.value"] = $checked[$index]->refusal;
                    }
                }
                $named[$value->fieldKey] = true;
            }
            if ($problems !== []) {
                return StandardRefusals::invalidArgument($problems);
            }
            foreach ($fields as $index => $field) {
                $this->write($person, $field, $checked[$index]->value);
            }

            return true;
        });
    }

    /**
     * A person's stored value of a field, or null where they have none.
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
     * @param  string|int|float|bool|list<string>|null  $value  The value as it is stored, held to the field's type; null clears it.
     */
    private function write(Person $person, ProfileField $field, string|int|float|bool|array|null $value): void
    {
        $stored = ProfileFieldValue::query()->where('person_id', $person->id)->where('profile_field_id', $field->id)->first();
        if ($value === null) {
            $stored?->delete();

            return;
        }
        if ($stored === null) {
            (new ProfileFieldValue(['profile_field_id' => $field->id, 'person_id' => $person->id, 'value' => $value, 'shown_in_website_directory' => false]))->save();

            return;
        }
        $stored->value = $value;
        if ($stored->isDirty()) {
            $stored->save();
        }
    }

    /**
     * The fields the list gives a caller, as a page of it and a field's neighbors both read them: those in
     * use, without the admins' class unless the caller is given it, by key, which is unique and holds no null.
     *
     * @param  bool  $withAdminFields  Whether the fields of the class admins keep for their own work are listed.
     * @return Builder<Model> The pager takes any model's query.
     */
    private function listQuery(bool $withAdminFields): Builder
    {
        /** @var Builder<Model> */
        return ProfileField::query()
            ->whereNull('retired_at')
            ->when(! $withAdminFields, static fn (Builder $query): Builder => $query->where('visibility', '!=', ProfileFieldVisibility::Admin->value))
            ->orderBy('key');
    }

    /**
     * The refusal of a field of the admins' class offered in the website directory.
     */
    private static function adminFieldInWebsiteDirectory(): Refusal
    {
        return StandardRefusals::invalidArgument(['inWebsiteDirectory' => self::ADMIN_FIELD_IN_WEBSITE_DIRECTORY]);
    }

    /**
     * A list of choices as it is stored: one to the most, each one line of one to the most characters with
     * its ends trimmed and no control character, no two alike whatever their case, in the order sent.
     *
     * @param  list<string>  $sent  The choices sent.
     * @return list<string>|Refusal The choices, trimmed; a refusal with code `invalidArgument` naming `choices`,
     *                              or the place of the one choice at fault.
     */
    private static function choices(array $sent): array|Refusal
    {
        $words = 'Enter 1 to '.self::CHOICES_MAX.' choices, each one line of up to '.self::CHOICE_LENGTH_MAX.' characters.';
        if ($sent === [] || count($sent) > self::CHOICES_MAX) {
            return StandardRefusals::invalidArgument(['choices' => $words]);
        }
        $choices = [];
        $seen = [];
        foreach ($sent as $index => $choice) {
            $text = trim($choice);
            $length = mb_strlen($text);
            if ($length < 1 || $length > self::CHOICE_LENGTH_MAX || preg_match('/\p{Cc}/u', $text) === 1) {
                return StandardRefusals::invalidArgument(["choices.{$index}" => $words]);
            }
            $folded = mb_strtolower($text);
            if (isset($seen[$folded])) {
                return StandardRefusals::invalidArgument(["choices.{$index}" => 'You can\'t have the same choice twice.']);
            }
            $seen[$folded] = true;
            $choices[] = $text;
        }

        return $choices;
    }
}
