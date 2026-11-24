<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\ProfileField;
use App\ApiClient\ProfileFieldVisibility;

/**
 * The words of the Profile fields page (docs/design.md MEM-13): who sees a person's value of a field, by
 * the field's `visibility`, whether a member may show it in the website directory, and the page's own
 * sentences. The list and both forms say the same thing in the same words.
 */
final class ProfileFieldWords
{
    /** Under the page's title. */
    public const string LINE = 'Fields your organization adds to a person\'s profile. A member fills in their own on their profile, and an admin on the person\'s page.';

    /** The list with no field. */
    public const string EMPTY = 'No profile fields yet. Add the first one, and people can fill it in on their profile.';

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
