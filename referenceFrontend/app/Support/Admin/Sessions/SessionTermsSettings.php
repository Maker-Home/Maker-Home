<?php

declare(strict_types=1);

namespace App\Support\Admin\Sessions;

/**
 * The settings of the organization's terms for registering and canceling and of reviews, which the Session
 * settings page reads and sets (docs/design.md EVT-7, EVT-44, EVT-47, ADM-21): `sessionRegistrationClosesHoursBefore`,
 * `sessionPricingLevelChangeHoursBefore`, `sessionCancelHoursBefore` and `sessionCancellationFeePercent`, by
 * the field of the terms' table each is drawn in; `sessionKeepsMaterialsFee`, whether a person's cancel after
 * the full-refund deadline keeps the materials fee; and `reviewsAsked`, whether a program's classes ask
 * their attendees for a review. The setting of switching pricing level holds -1 ({@see NO_CHANGE}) where no
 * switching is allowed, since a setting holds no null. Every other page draws the terms in force from the
 * answer of the record it shows, or the organization's.
 */
final readonly class SessionTermsSettings
{
    /** The setting of each field, by the field's name. */
    public const array SETTINGS = [
        TermsForm::CLOSES => 'sessionRegistrationClosesHoursBefore',
        TermsForm::CHANGE => 'sessionPricingLevelChangeHoursBefore',
        TermsForm::CANCEL => 'sessionCancelHoursBefore',
        TermsForm::FEE => 'sessionCancellationFeePercent',
    ];

    /** The setting of whether a person's cancel after the full-refund deadline keeps the materials fee. */
    public const string KEEPS_FEE = 'sessionKeepsMaterialsFee';

    /** The setting of whether a program's classes ask their attendees for a review. */
    public const string REVIEWS = 'reviewsAsked';

    /** The value of the setting of switching pricing level that allows no switching: a setting holds no null. */
    public const int NO_CHANGE = -1;
}
