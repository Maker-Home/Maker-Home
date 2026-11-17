<?php

declare(strict_types=1);

namespace App\Http\Requests\LegacySubscriptions;

/**
 * The rules the legacy subscriptions part's inputs share (docs/design.md PAY-53).
 */
final class LegacySubscriptionFields
{
    /** The longest id of a payment company's own a subscription is given. */
    public const int MOST_REFERENCE = 128;

    /** What a payment company's own id is written with: letters, digits and a few marks, with no space. */
    public const string REFERENCE_PATTERN = 'regex:/^[A-Za-z0-9._:-]+$/';

    /** The longest note of an end an admin records. */
    public const int MOST_NOTE = 500;
}
