<?php

declare(strict_types=1);

namespace App\Support\IncomingWebhooks;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of the webhook queue (docs/design.md OPS-13, SEC-26, OPS-16): how large a call the door
 * takes, how much of a refused call's body is kept, and how long a call that is done with is kept.
 */
final readonly class IncomingWebhookSettings
{
    /** The most bytes of body the door takes in one call; a larger one is refused as too large. */
    public const string MAX_BYTES = 'incomingWebhookMaxBytes';

    /** The most bytes of body kept for a call that was refused; a larger body is not kept at all. */
    public const string REFUSED_BODY_BYTES = 'incomingWebhookRefusedBodyBytes';

    /** How many days a refused or processed call is kept before the daily purge removes it. */
    public const string KEEP_DAYS = 'incomingWebhookKeepDays';

    /** The default most bytes of one call: one mebibyte. */
    public const int DEFAULT_MAX_BYTES = 1_048_576;

    /** The default most bytes of a refused call's body kept: enough for one notification, not for a flood. */
    public const int DEFAULT_REFUSED_BODY_BYTES = 4096;

    /** The default days a call that is done with is kept. */
    public const int DEFAULT_KEEP_DAYS = 30;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::MAX_BYTES, SettingType::Integer, self::DEFAULT_MAX_BYTES),
            new SettingDeclaration(self::REFUSED_BODY_BYTES, SettingType::Integer, self::DEFAULT_REFUSED_BODY_BYTES),
            new SettingDeclaration(self::KEEP_DAYS, SettingType::Integer, self::DEFAULT_KEEP_DAYS),
        ];
    }
}
