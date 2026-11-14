<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Enums\SettingType;
use App\Support\PublicId;
use App\Support\SettingDeclaration;

/**
 * The settings of texts (docs/design.md MSG-9, NTF-7, INT-13): which message transport carries them,
 * where more than one does (a plugin's id, or empty for the first that carries text in name order); the
 * wording a person is shown when they consent, whose version is worked out from its words; the words a
 * reply of HELP is answered with and those that confirm a STOP; and the decent hours a text is sent in,
 * as whole hours of the organization's time zone, from the first hour up to the second.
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
            new SettingDeclaration(self::TRANSPORT, SettingType::Text, ''),
            new SettingDeclaration(self::CONSENT_WORDING, SettingType::Text, self::DEFAULT_CONSENT_WORDING),
            new SettingDeclaration(self::HELP_REPLY, SettingType::Text, self::DEFAULT_HELP_REPLY),
            new SettingDeclaration(self::STOP_REPLY, SettingType::Text, self::DEFAULT_STOP_REPLY),
            new SettingDeclaration(self::DECENT_FROM, SettingType::Integer, self::DEFAULT_DECENT_FROM),
            new SettingDeclaration(self::DECENT_UNTIL, SettingType::Integer, self::DEFAULT_DECENT_UNTIL),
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
