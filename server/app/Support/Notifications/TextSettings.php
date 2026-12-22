<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Enums\Integrations\Capability;
use App\Enums\SettingType;
use App\Support\PublicId;
use App\Support\SettingDeclaration;

/**
 * The settings of texts (docs/design.md MSG-9, NTF-7, INT-13): which message transport carries them,
 * where more than one does (a plugin's id, or empty for the first that carries text in name order); the
 * wording a person is shown when they consent, whose version is worked out from its words; the words a
 * reply of HELP is answered with and those that confirm a STOP; and the decent hours a text is sent in,
 * as whole hours of the organization's time zone, from the first hour up to the second, the first always
 * below the second, so the hours come every day and never run across midnight; and the country code of a
 * number written without one ({@see PhoneNumbers}), empty where every number must be written with its own.
 *
 * Nothing names the organization: the defaults are plain words an admin replaces with the terms the
 * organization publishes for its texts.
 */
final readonly class TextSettings
{
    /** The id of the message transport that carries texts; empty for the first that carries them. */
    public const string TRANSPORT = 'notificationTextTransport';

    /** The wording a person is shown when they consent to texts. */
    public const string CONSENT_WORDING = 'textConsentWording';

    /** Its default, until an admin writes the organization's own. */
    public const string DEFAULT_CONSENT_WORDING = 'I agree to be sent text messages about my membership at this number. Message and data rates may apply. Reply STOP to end them, or HELP for help.';

    /** The words a reply of HELP is answered with. */
    public const string HELP_REPLY = 'textHelpReply';

    /** Its default. */
    public const string DEFAULT_HELP_REPLY = 'These texts are about your membership. Reply STOP to end them. For help, sign in to the portal.';

    /** The words that confirm that a reply of STOP ended the texts. */
    public const string STOP_REPLY = 'textStopReply';

    /** Its default. */
    public const string DEFAULT_STOP_REPLY = 'You will be sent no more texts. You can agree to them again in the portal.';

    /** The first hour of the day a text may be sent in, in the organization's time zone. */
    public const string DECENT_FROM = 'textDecentHoursFrom';

    /** Its default. */
    public const int DEFAULT_DECENT_FROM = 9;

    /** The hour of the day from which no text is sent until the next day's first, in the organization's time zone. */
    public const string DECENT_UNTIL = 'textDecentHoursUntil';

    /** Its default. */
    public const int DEFAULT_DECENT_UNTIL = 21;

    /** The lock every writer of either decent hour takes before its check, so the two are never changed past each other at once. */
    public const string DECENT_HOURS_LOCK = 'textSettings.decentHours';

    /** The country code, its digits alone, of a number written without one; empty for none. */
    public const string COUNTRY_CODE = 'textCountryCode';

    /** The most characters of a wording or a reply. */
    public const int MOST_CHARACTERS = 1000;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::TRANSPORT, SettingType::Text, '', pluginCapability: Capability::MessageTransportInterface),
            new SettingDeclaration(self::CONSENT_WORDING, SettingType::Text, self::DEFAULT_CONSENT_WORDING),
            new SettingDeclaration(self::HELP_REPLY, SettingType::Text, self::DEFAULT_HELP_REPLY),
            new SettingDeclaration(self::STOP_REPLY, SettingType::Text, self::DEFAULT_STOP_REPLY),
            new SettingDeclaration(self::DECENT_FROM, SettingType::Integer, self::DEFAULT_DECENT_FROM),
            new SettingDeclaration(self::DECENT_UNTIL, SettingType::Integer, self::DEFAULT_DECENT_UNTIL),
            new SettingDeclaration(self::COUNTRY_CODE, SettingType::Text, ''),
        ];
    }

    /**
     * What is wrong with a value of the transport's setting, or null: it is empty or a plugin's id.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value.
     */
    public static function transportProblem(string|int|bool|array $value): ?string
    {
        return is_string($value) && ($value === '' || PublicId::fromText($value) instanceof PublicId)
            ? null : 'This is a message transport\'s id, or empty for the one that carries texts.';
    }

    /**
     * What is wrong with a value of a wording or a reply, or null: plain words, not blank, and not too long.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value.
     */
    public static function wordsProblem(string|int|bool|array $value): ?string
    {
        return is_string($value) && trim($value) !== '' && mb_strlen($value) <= self::MOST_CHARACTERS
            ? null : 'This is words to show a person: not blank, and at most '.self::MOST_CHARACTERS.' characters.';
    }

    /**
     * What is wrong with a value of the country code, or null: empty, or one to three digits that do not
     * begin with 0, as every country code is.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value.
     */
    public static function countryCodeProblem(string|int|bool|array $value): ?string
    {
        return is_string($value) && preg_match('/^([1-9][0-9]{0,2})?$/', $value) === 1
            ? null : 'This is a country code, one to three digits with no plus, or empty for none.';
    }

    /**
     * What is wrong with a value of the first decent hour, or null: a whole hour from 0 to 23, below the
     * last hour as stored now. A pair whose first hour is not below the last would never come, so a step
     * that names text would wait for good; a window across midnight is not read from it, since a slip of
     * one digit would then text people at night.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value.
     * @param  \Closure(): int  $until  The last hour as stored now, read when the value is checked.
     */
    public static function decentFromProblem(string|int|bool|array $value, \Closure $until): ?string
    {
        if (! is_int($value) || $value < 0 || $value > 23) {
            return 'This setting is a whole number from 0 to 23.';
        }

        return $value < $until() ? null : 'The first hour texts may be sent in is below the hour they stop, '.self::DECENT_UNTIL.', which is '.$until().'.';
    }

    /**
     * What is wrong with a value of the last decent hour, or null: a whole hour from 1 to 24, above the
     * first hour as stored now, for the reason {@see decentFromProblem()} gives.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value.
     * @param  \Closure(): int  $from  The first hour as stored now, read when the value is checked.
     */
    public static function decentUntilProblem(string|int|bool|array $value, \Closure $from): ?string
    {
        if (! is_int($value) || $value < 1 || $value > 24) {
            return 'This setting is a whole number from 1 to 24.';
        }

        return $value > $from() ? null : 'The hour texts stop is above the first hour they may be sent in, '.self::DECENT_FROM.', which is '.$from().'.';
    }

    /**
     * The version of a consent wording: a short fingerprint of its words, so a change of a word is a new
     * version and the same words are always the same one.
     *
     * @param  string  $wording  The words.
     */
    public static function versionOf(string $wording): string
    {
        return substr(hash('sha256', $wording), 0, 16);
    }
}
