<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * The limits every part of a plugin's page keeps (INT-6, INT-11): a key is lowerCamelCase of at
 * most 40 characters, and every word a section carries is plain text, not empty, of at most its length.
 * The value objects of the page ask here in their constructors, so a page that breaks a limit never
 * reaches the core.
 */
final class PluginPageLimits
{
    /** The most characters a key has. */
    public const int KEY_MAX_LENGTH = 40;

    /** The most characters a section's title has. */
    public const int TITLE_MAX_LENGTH = 80;

    /** The most characters a label has: of a field, a fact or an action. */
    public const int LABEL_MAX_LENGTH = 60;

    /** The most characters of a sentence the plugin says of an action: why it is off, or what it asks to confirm. */
    public const int REASON_MAX_LENGTH = 200;

    /**
     * Require a key: lowerCamelCase, a letter first, letters and digits after.
     *
     * @param  string  $key  The key.
     * @param  string  $what  What it is the key of, for the fault's words.
     *
     * @throws PluginNonsense When it is not one.
     */
    public static function requireKey(string $key, string $what): void
    {
        if (preg_match('/^[a-z][A-Za-z0-9]{0,'.(self::KEY_MAX_LENGTH - 1).'}$/', $key) !== 1) {
            throw new PluginNonsense("A {$what} has a key in lowerCamelCase of at most ".self::KEY_MAX_LENGTH.' characters.');
        }
    }

    /**
     * Require words: not empty, of at most a length.
     *
     * @param  string  $words  The words.
     * @param  int  $most  The most characters they have.
     * @param  string  $what  What they are, for the fault's words.
     *
     * @throws PluginNonsense When they are empty or too long.
     */
    public static function requireWords(string $words, int $most, string $what): void
    {
        if (trim($words) === '' || mb_strlen($words) > $most) {
            throw new PluginNonsense("A {$what} is not empty and has at most {$most} characters.");
        }
    }

    /**
     * Require words where they are given, as {@see self::requireWords()}.
     *
     * @param  ?string  $words  The words; null for none.
     * @param  int  $most  The most characters they have.
     * @param  string  $what  What they are, for the fault's words.
     *
     * @throws PluginNonsense When they are given and empty or too long.
     */
    public static function requireOptionalWords(?string $words, int $most, string $what): void
    {
        if ($words !== null) {
            self::requireWords($words, $most, $what);
        }
    }
}
