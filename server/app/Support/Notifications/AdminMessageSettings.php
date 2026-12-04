<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Enums\Notifications\AdminMessageSentAs;
use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of a message an admin writes to a person (docs/design.md ADM-2): the organization's general
 * sender, the words a message sent as the organization names as its sender, and which choice the form starts
 * on. A message from the organization's staff goes out under the shared name unless its writer puts their own
 * to it, so the form starts on the organization.
 */
final readonly class AdminMessageSettings
{
    /** The words a message sent as the organization names as its sender. */
    public const string SENDER_NAME = 'adminMessageSenderName';

    /** Whom the form starts on sending a message as: `admin` or `organization`. */
    public const string SENT_AS = 'adminMessageSentAs';

    /** The general sender's words before anyone sets them. */
    public const string DEFAULT_SENDER_NAME = 'The admins';

    /** The most characters the general sender's words hold. */
    public const int SENDER_NAME_MAX_LENGTH = 80;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::SENDER_NAME, SettingType::Text, self::DEFAULT_SENDER_NAME),
            new SettingDeclaration(self::SENT_AS, SettingType::Text, AdminMessageSentAs::Organization->value),
        ];
    }

    /**
     * What is wrong with a value of each setting; null where nothing is.
     *
     * @return array<string, \Closure(string|int|bool|array<array-key, mixed>): ?string>
     */
    public static function checks(): array
    {
        return [
            self::SENDER_NAME => static fn (string|int|bool|array $name): ?string => is_string($name) && trim($name) !== '' && mb_strlen($name) <= self::SENDER_NAME_MAX_LENGTH && preg_match('/[\r\n\v\f\x{85}\x{2028}\x{2029}]/u', $name) === 0
                ? null : 'The general sender is one line of 1 to '.self::SENDER_NAME_MAX_LENGTH.' characters.',
            self::SENT_AS => static fn (string|int|bool|array $sentAs): ?string => is_string($sentAs) && AdminMessageSentAs::tryFrom($sentAs) !== null
                ? null : 'A message starts as sent by the admin or by the organization.',
        ];
    }
}
