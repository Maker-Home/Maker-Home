<?php

declare(strict_types=1);

namespace Tests\Support\Admin;

use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\RoutedApiTransport;

/**
 * The organization's terms for registering and canceling as readSetting answers them (docs/design.md EVT-7,
 * EVT-44), which the group Registration and cancellation of a program's form and a session's names in its hints:
 * the settings as they start, registration closing at the start, no switching of pricing level, a full refund
 * until a day before and nothing after; and the setting whether a program's classes ask their attendees for a
 * review (EVT-47), which the group Reviews of a program's form shows, on as it starts.
 */
final class SessionTermsAnswers
{
    /** Each setting, with the value it starts at. */
    public const array SETTINGS = ['sessionRegistrationClosesHoursBefore' => 0, 'sessionPricingLevelChangeHoursBefore' => -1, 'sessionCancelHoursBefore' => 24, 'sessionCancellationFeePercent' => 100];

    /** The setting of reviews asked. */
    public const string REVIEWS = 'reviewsAsked';

    /**
     * Answer the five settings whenever a test scripts nothing for them.
     *
     * @param  RoutedApiTransport  $api  The fake API.
     */
    public static function script(RoutedApiTransport $api): void
    {
        foreach (self::SETTINGS as $key => $value) {
            $api->fallback('GET', '/api/v1/settings/'.$key, 200, ViolationAnswers::setting($key, $value));
        }
        $api->fallback('GET', '/api/v1/settings/'.self::REVIEWS, 200, self::reviews(true));
    }

    /**
     * The setting of reviews asked as readSetting answers it.
     *
     * @param  bool  $asked  Its value.
     * @return array<string, mixed>
     */
    public static function reviews(bool $asked): array
    {
        return ['key' => self::REVIEWS, 'etag' => '"r'.substr(md5(self::REVIEWS), 0, 32).'"', 'secret' => false, 'isSet' => true, 'type' => 'boolean', 'keyed' => false, 'value' => $asked, 'updatedAt' => A::MOMENT, 'default' => true];
    }
}
