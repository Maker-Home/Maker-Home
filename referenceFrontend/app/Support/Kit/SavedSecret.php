<?php

declare(strict_types=1);

namespace App\Support\Kit;

/**
 * What the field of a secret setting shows (OPS-16): the field is always drawn empty, and where a value is
 * saved its placeholder is masked and its hint says that leaving it keeps the value. The same on every page.
 *
 *     <x-field type="password" value="" :placeholder="SavedSecret::placeholder($setting->hasValue)" :hint="SavedSecret::hint($setting->hasValue)" />
 */
final readonly class SavedSecret
{
    /** The placeholder of a secret's field where a value is saved: eight bullets. */
    public const string MASKED = '••••••••';

    /** The hint of a secret's field where a value is saved. */
    public const string SAVED = 'Saved. Type a new one to replace it, or leave it to keep it.';

    /** The hint of a secret's field where none is saved. */
    public const string NOT_SET = 'Not set yet.';

    /**
     * The field's placeholder: masked where a value is saved, none where it is not.
     *
     * @param  bool  $saved  Whether a value is saved.
     */
    public static function placeholder(bool $saved): ?string
    {
        return $saved ? self::MASKED : null;
    }

    /**
     * The field's hint: that leaving it keeps the value, or that none is set.
     *
     * @param  bool  $saved  Whether a value is saved.
     */
    public static function hint(bool $saved): string
    {
        return $saved ? self::SAVED : self::NOT_SET;
    }
}
