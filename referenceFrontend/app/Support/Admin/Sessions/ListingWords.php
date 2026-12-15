<?php

declare(strict_types=1);

namespace App\Support\Admin\Sessions;

use App\ApiClient\SessionListing;
use App\ApiClient\SessionListingDue;
use App\ApiClient\SessionListingStatus;
use App\Enums\Tone;
use App\Support\Admin\Words;

/**
 * What the admins' screens say of where a session is posted (docs/design.md EVT-13, EVT-38, QUE-3): the
 * session's form's "Post to", the session's card "Posted to", the press that marks a listing posted by hand,
 * the posting defaults, and a task of the list "Listings to post". Each says what the API answered and
 * works nothing out. A value a newer server sends that this frontend's client does not know reads as its
 * text ({@see Words}).
 */
final class ListingWords
{
    /** The form's fieldset. */
    public const string POST_TO = 'Post to';

    /** The line under the form's ticks. */
    public const string POSTED_WHEN_PUBLISHED = 'Posted when the session is published.';

    /** What the form and the card say where no place is set up. */
    public const string NO_PLACE = 'No place to post sessions to is set up.';

    /** What a repeat's form says in place of its ticks, as a link to the first session of its run. */
    public const string WITH_THE_FIRST = 'Posted with the first session of its run';

    /** Why Post to is drawn disabled while a change of this and following sessions or of all sessions is chosen. */
    public const string SET_ON_THE_FIRST = 'Set on the first session of the run';

    /** What the form says to a person who may not read the places. */
    public const string CANNOT_SEE = 'You can\'t see where sessions are posted.';

    /** The session's card. */
    public const string POSTED_TO = 'Posted to';

    /** The field of the modal that marks a listing posted. */
    public const string URL = 'Address of the listing';

    /** What a waiting row says where the listing carries no picture. */
    public const string NO_PICTURE = 'No picture.';

    /** The press on the sessions list, and the title of its modal. */
    public const string DEFAULTS = 'Posting defaults';

    /** The line of the defaults' modal. */
    public const string DEFAULTS_LINE = 'A new session starts with these. Each session can change them.';

    /** What the defaults' modal says where it saved. */
    public const string DEFAULTS_SAVED = 'Listing defaults saved';

    /** The tick of a place's default for a class. */
    public const string CLASSES = 'Classes';

    /** The tick of a place's default for a session. */
    public const string GENERAL_EVENTS = 'Events';

    /**
     * Where a listing stands, as the card's Status says it: whether the session is posted there at all,
     * then what the API says of it.
     *
     * @param  SessionListing  $listing  The listing as readSession answered it.
     */
    public static function status(SessionListing $listing): string
    {
        return match ($listing->status) {
            SessionListingStatus::Posted => 'Posted',
            SessionListingStatus::Pending => 'Sending',
            SessionListingStatus::Failed => 'Failed',
            SessionListingStatus::Waiting => 'Waiting for you',
            SessionListingStatus::Canceled => 'Canceled',
            SessionListingStatus::NotPosted => $listing->posted ? 'Not posted yet' : 'Off',
            default => Words::of($listing->status),
        };
    }

    /**
     * The kit's colour for a listing's Status.
     *
     * @param  SessionListing  $listing  The listing.
     */
    public static function statusTone(SessionListing $listing): Tone
    {
        return match ($listing->status) {
            SessionListingStatus::Posted => Tone::Success,
            SessionListingStatus::Failed => Tone::Danger,
            SessionListingStatus::Waiting => Tone::Warning,
            default => Tone::Neutral,
        };
    }

    /**
     * The press that marks a waiting listing done, by what is due there, which is also its modal's
     * title; null where nothing this frontend knows is due.
     *
     * @param  SessionListingDue|string|null  $due  What is due there, as the API answered it.
     */
    public static function mark(SessionListingDue|string|null $due): ?string
    {
        return match ($due) {
            SessionListingDue::Post => 'Mark as posted',
            SessionListingDue::Change => 'Mark as changed',
            SessionListingDue::Cancel => 'Mark as canceled',
            default => null,
        };
    }

    /**
     * What the session's page says once a listing was marked, by what was due.
     *
     * @param  SessionListingDue|string|null  $due  What was due there.
     * @param  string  $place  The place's name.
     */
    public static function marked(SessionListingDue|string|null $due, string $place): string
    {
        return match ($due) {
            SessionListingDue::Change => 'Marked as changed at '.$place.'.',
            SessionListingDue::Cancel => 'Marked as canceled at '.$place.'.',
            default => 'Marked as posted at '.$place.'.',
        };
    }
}
