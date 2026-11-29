<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\ProfileField;
use App\ApiClient\ProfileFieldType;
use App\ApiClient\ProfileFieldValue;
use App\ApiClient\ProfileFieldVisibility;
use App\Support\Portal\OnboardingWords;

/**
 * The words of the Profile fields page (docs/design.md MEM-13): a field's type, who sees a person's value
 * of a field, by the field's `visibility`, whether a member may show it in the website directory, how
 * many people have a value, and the page's own sentences. The list and both forms say the same thing in
 * the same words. A person's value is shown by its type in the same words wherever it is shown
 * ({@see shown()}).
 */
final class ProfileFieldWords
{
    /** Under the page's title. */
    public const string LINE = 'Fields your organization adds to a person\'s profile. A member fills in their own on their profile, and an admin on the person\'s page.';

    /** The list with no field. */
    public const string EMPTY = 'No profile fields yet. Add the first one, and people can fill it in on their profile.';

    /** Each type of field, in the order New field offers them. */
    public const array TYPES = [
        'text' => 'Text',
        'number' => 'Number',
        'date' => 'Date',
        'boolean' => 'Yes or no',
        'choice' => 'Single choice',
        'multipleChoice' => 'Multiple choice',
    ];

    /** The type's hint on New field. */
    public const string TYPE_HINT = 'The type can\'t be changed later.';

    /** The choices' hint on New field. */
    public const string CHOICES_HINT = 'One per line, in the order people see them.';

    /** The choices' hint on Edit. */
    public const string CHOICES_KEPT = 'People who picked a choice you remove keep it until they change their answer.';

    /** The refusal drawn on Type where the form sent no type it offers. */
    public const string CHOOSE_TYPE = 'Choose the field\'s type.';

    /** A value of yes, as it is shown and chosen. */
    public const string YES = 'Yes';

    /** A value of no, as it is shown and chosen. */
    public const string NO = 'No';

    /** The choice of a select that holds no value, which clears it. */
    public const string NO_ANSWER = 'No answer';

    /** After a choice a person holds that the field no longer offers. */
    public const string NO_LONGER_OFFERED = ' (no longer offered)';

    /** Who sees a person's value, by the field's visibility, in the list and on each form's choices. */
    public const array VISIBLE_TO = [
        'name' => 'Everyone who sees the person\'s name',
        'profile' => 'The person, and admins who see contact details',
        'admin' => 'Admins only',
    ];

    /** The list's Website directory column, for a field a member may show there. */
    public const string IN_DIRECTORY = 'Members can show it';

    /** The list's Website directory column, for a field never shown there. */
    public const string NOT_IN_DIRECTORY = 'Not shown';

    /** The forms' tick. */
    public const string DIRECTORY_TICK = 'Members can show this in the website directory';

    /** Beside the tick while it is disabled. */
    public const string DIRECTORY_ADMIN_ONLY = 'A field only admins see is never shown in the website directory.';

    /** The key's hint on New field. */
    public const string KEY_HINT = 'Names the field in the API. A lower-case letter, then letters and digits. It can\'t be changed later.';

    /** The key's hint on Edit. */
    public const string KEY_FIXED = 'Can\'t be changed.';

    /** The refusal drawn on Visible to where the form sent no choice of it. */
    public const string CHOOSE_VISIBILITY = 'Choose who sees the field.';

    /**
     * Who sees a person's value of a field, as the list says it.
     *
     * @param  ProfileField  $field  The field, as the API answered it.
     */
    public static function visibleTo(ProfileField $field): string
    {
        $value = $field->visibility instanceof ProfileFieldVisibility ? $field->visibility->value : $field->visibility;

        return self::VISIBLE_TO[$value] ?? Words::of($value);
    }

    /**
     * Whether a member may show a person's value in the website directory, as the list says it.
     *
     * @param  ProfileField  $field  The field, as the API answered it.
     */
    public static function websiteDirectory(ProfileField $field): string
    {
        return $field->inWebsiteDirectory ? self::IN_DIRECTORY : self::NOT_IN_DIRECTORY;
    }

    /**
     * A field's type, as the list and Edit say it.
     *
     * @param  ProfileField  $field  The field, as the API answered it.
     */
    public static function type(ProfileField $field): string
    {
        $value = $field->type instanceof ProfileFieldType ? $field->type->value : $field->type;

        return self::TYPES[$value] ?? Words::of($value);
    }

    /**
     * How many people have a value of a field, as the list's Values column says it: empty where the API
     * did not count them for the person.
     *
     * @param  ProfileField  $field  The field, as the API answered it.
     */
    public static function values(ProfileField $field): string
    {
        return $field->valueCount === null ? '' : (string) $field->valueCount;
    }

    /**
     * What Delete's box says of the values it removes, by how many people have one; where the API did not
     * count them, that it removes every person's value.
     *
     * @param  ?int  $valueCount  How many people have a value; null where the API did not count them.
     */
    public static function valuesDeleted(?int $valueCount): string
    {
        return match ($valueCount) {
            null => 'Deleting it removes every person\'s value.',
            0 => 'Nobody has a value for this field.',
            1 => '1 person has a value for this field, and deleting it removes it.',
            default => $valueCount.' people have a value for this field, and deleting it removes them all.',
        };
    }

    /**
     * Why a field's page draws the classes of Visible to wider than the field's own disabled while people have a value.
     *
     * @param  int  $valueCount  How many people have a value, more than none.
     */
    public static function widerRefused(int $valueCount): string
    {
        return ($valueCount === 1 ? '1 person has a value.' : $valueCount.' people have a value.').' To show this field to more people, delete it and make a new one.';
    }

    /**
     * A person's value of a field, as a card or a step shows it, by the field's type: the text; the number
     * as the API gives it; the day as the frontend writes days ("January 15, 2030"); Yes or No; the
     * choice; the choices, joined with commas. Empty for no value.
     *
     * @param  ProfileFieldValue  $value  The value, as the API answered it.
     */
    public static function shown(ProfileFieldValue $value): string
    {
        $held = $value->value;

        return match (ProfileFieldInput::typeOf($value->type)) {
            ProfileFieldType::Number => ProfileFieldInput::numberText($held),
            ProfileFieldType::Date => is_string($held) && $held !== '' ? OnboardingWords::date($held) : '',
            ProfileFieldType::Boolean => is_bool($held) ? ($held ? self::YES : self::NO) : '',
            ProfileFieldType::MultipleChoice => is_array($held) ? implode(', ', ProfileFieldInput::listOf($held)) : '',
            default => is_string($held) ? $held : '',
        };
    }

    /**
     * What Delete says it did: the field's name and how many values went with it.
     *
     * @param  string  $name  The field's name, as the list drew it.
     * @param  int  $valuesRemoved  How many values the API says it removed.
     */
    public static function deleted(string $name, int $valuesRemoved): string
    {
        return 'Deleted '.$name.'. '.$valuesRemoved.' '.($valuesRemoved === 1 ? 'value' : 'values').' removed.';
    }
}
