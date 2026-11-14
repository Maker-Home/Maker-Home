<?php

declare(strict_types=1);

namespace App\Support\IncomingWebhooks;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of the webhook queue (docs/design.md OPS-13, SEC-26, SEC-7, OPS-16, R205): how large a call
 * the door takes, how large a call to be proven by asking its sender back with no signature that verified,
 * how many of a plugin's unproven calls may wait, how long a call that is done with is kept whole, and
 * how long the sender's id of such a call outlives its body.
 */
final readonly class IncomingWebhookSettings
{
    /** The most bytes of body the door takes in one call; a larger one is refused as too large. */
    public const string MAX_BYTES = 'incomingWebhookMaxBytes';

    /** The most bytes of body the door takes in a call to be asked back whose signature did not verify. */
    public const string UNPROVEN_BODY_BYTES = 'incomingWebhookUnprovenBodyBytes';

    /** How many of one plugin's unproven calls may wait; past it the door answers that it cannot take one now. */
    public const string UNPROVEN_WAITING_MAX = 'incomingWebhookUnprovenWaitingMax';

    /** How many days a refused or processed call is kept whole before the daily purge removes or clears it. */
    public const string KEEP_DAYS = 'incomingWebhookKeepDays';

    /**
     * How many days the row of a call that is done with and names its sender's id is kept once its body is
     * cleared, so a second arrival of the call is still known (R205). The purge never keeps it for less
     * than the longest any installed receiver says its sender may send a call again.
     */
    public const string SENDER_ID_KEEP_DAYS = 'incomingWebhookSenderIdKeepDays';

    /** The default most bytes of one call: one mebibyte. */
    public const int DEFAULT_MAX_BYTES = 1_048_576;

    /** The default most bytes of an unproven call's body: room for any one notification a sender sends. */
    public const int DEFAULT_UNPROVEN_BODY_BYTES = 65_536;

    /** The default most unproven calls of one plugin waiting: a day of a busy sender's outage. */
    public const int DEFAULT_UNPROVEN_WAITING_MAX = 2000;

    /** The default days a call that is done with is kept. */
    public const int DEFAULT_KEEP_DAYS = 30;

    /** The default days a sender's id is kept. */
    public const int DEFAULT_SENDER_ID_KEEP_DAYS = 90;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::MAX_BYTES, SettingType::Integer, self::DEFAULT_MAX_BYTES),
            new SettingDeclaration(self::KEEP_DAYS, SettingType::Integer, self::DEFAULT_KEEP_DAYS),
            new SettingDeclaration(self::SENDER_ID_KEEP_DAYS, SettingType::Integer, self::DEFAULT_SENDER_ID_KEEP_DAYS),
            new SettingDeclaration(self::UNPROVEN_BODY_BYTES, SettingType::Integer, self::DEFAULT_UNPROVEN_BODY_BYTES),
            new SettingDeclaration(self::UNPROVEN_WAITING_MAX, SettingType::Integer, self::DEFAULT_UNPROVEN_WAITING_MAX),
        ];
    }
}
