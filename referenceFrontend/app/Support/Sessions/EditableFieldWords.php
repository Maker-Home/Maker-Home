<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\ApiClient\EditableField;
use App\ApiClient\InstructorEditableField;
use App\ApiClient\PermissionKey;
use App\ApiClient\ProfileField;
use App\Services\Admin\CurrentPerson;

/**
 * The fields a program can let its instructors edit for their students (EVT-1, MEM-13),
 * as its form offers them and its page names them: the private photo, the date of birth, the emergency
 * contact, and each of the organization's own fields in use, by its name. A form carries each one as a
 * token, the built-in field's value or `profileField:` and the organization's field's key, which the
 * server's keys allow (a letter, then letters and digits). Each choice asks of the person who adds it
 * the permission that sets that field for everyone, as the server asks it; removing one asks nothing.
 */
final readonly class EditableFieldWords
{
    /** What a list that names no field says. */
    public const string NONE = 'None';

    /** What a field of the organization's out of use is called, where its name can't be read. */
    public const string NOT_IN_USE = 'A field no longer in use';

    /** The built-in fields, by value, with their names, in the order offered. */
    private const array BUILT_IN = [
        'privatePhoto' => 'Private photo',
        'dateOfBirth' => 'Date of birth',
        'emergencyContact' => 'Emergency contact',
    ];

    /** What stands before an organization's field's key in its token. */
    private const string PROFILE_FIELD = 'profileField:';

    /**
     * The token a form carries for one item of a program's list.
     *
     * @param  EditableField  $item  The item, as the program answers it.
     */
    public static function token(EditableField $item): string
    {
        $field = $item->field instanceof InstructorEditableField ? $item->field->value : $item->field;

        return $field === InstructorEditableField::ProfileField->value ? self::PROFILE_FIELD.($item->profileFieldKey ?? '') : $field;
    }

    /**
     * The token a form carries for a field it read back ({@see fromToken()}).
     *
     * @param  ?string  $profileFieldKey  The organization's field's key, for `profileField`.
     */
    public static function tokenOf(InstructorEditableField $field, ?string $profileFieldKey): string
    {
        return $profileFieldKey === null ? $field->value : self::PROFILE_FIELD.$profileFieldKey;
    }

    /**
     * The field a token names, as the program operations take it.
     *
     * @param  string  $token  The token, as a form sent it.
     * @return array{0: InstructorEditableField, 1: ?string}|null The field and, for one of the
     *                                                            organization's, its key; null for a
     *                                                            token that names none.
     */
    public static function fromToken(string $token): ?array
    {
        if (str_starts_with($token, self::PROFILE_FIELD)) {
            $key = substr($token, strlen(self::PROFILE_FIELD));

            return preg_match('/^[a-z][A-Za-z0-9]{0,39}$/', $key) === 1 ? [InstructorEditableField::ProfileField, $key] : null;
        }
        $field = InstructorEditableField::tryFrom($token);

        return $field === null || $field === InstructorEditableField::ProfileField ? null : [$field, null];
    }

    /**
     * Every field a program can list, by token, with its name, in the order offered: the built-in ones,
     * then the organization's own in use, in the order the server lists them.
     *
     * @param  list<ProfileField>  $profileFields  The organization's fields in use.
     * @return array<string, string>
     */
    public static function choices(array $profileFields): array
    {
        $choices = self::BUILT_IN;
        foreach ($profileFields as $profileField) {
            $choices[self::PROFILE_FIELD.$profileField->key] = $profileField->name;
        }

        return $choices;
    }

    /**
     * The name of the field a token names.
     *
     * @param  array<string, string>  $choices  Every field a program can list ({@see choices()}).
     */
    public static function name(string $token, array $choices): string
    {
        return $choices[$token] ?? self::BUILT_IN[$token] ?? self::NOT_IN_USE;
    }

    /**
     * The names of a program's list, in its order, joined, or "None".
     *
     * @param  list<EditableField>  $items  The program's list.
     * @param  array<string, string>  $choices  Every field a program can list ({@see choices()}).
     */
    public static function listed(array $items, array $choices): string
    {
        $names = array_map(static fn (EditableField $item): string => self::name(self::token($item), $choices), $items);

        return $names === [] ? self::NONE : implode(', ', $names);
    }

    /**
     * Whether a program's list names one of the organization's fields, whose names the page then reads.
     *
     * @param  list<EditableField>  $items  The program's list.
     */
    public static function namesProfileField(array $items): bool
    {
        foreach ($items as $item) {
            if (str_starts_with(self::token($item), self::PROFILE_FIELD)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What a person must be allowed to add the field a token names to a program's list, as the server asks
     * it: the operation that sets the field for everyone, or, for the date of birth, which `changePerson`
     * sets under a permission of its own, that permission ({@see CurrentPerson::allows()}).
     */
    public static function asked(string $token): PermissionKey|string
    {
        return match (true) {
            $token === InstructorEditableField::PrivatePhoto->value => 'setPersonPrivatePhoto',
            $token === InstructorEditableField::DateOfBirth->value => PermissionKey::MembersDateOfBirthEdit,
            default => 'changePerson',
        };
    }
}
