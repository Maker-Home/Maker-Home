<?php

declare(strict_types=1);

namespace Tests\Support\Api\NotYetSwept;

/**
 * The writes of the operations in `app/Http/Controllers/Api/Messages` that declare nothing yet of the record's
 * version tag, waiting for their sweep ({@see NotYetSweptTable}).
 */
final class Messages
{
    /** @var list<string> The operations, by id. */
    public const array OPERATIONS = [
        'answerPhoneConfirmation',
        'beginPhoneConfirmation',
        'changeNotification',
        'changePersonNotificationPreference',
        'giveTextConsent',
        'previewNotification',
        'sendNotificationTest',
        'tieChatAccount',
        'untieChatAccount',
        'withdrawTextConsent',
    ];
}
