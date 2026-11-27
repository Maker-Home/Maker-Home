<?php

declare(strict_types=1);

namespace App\Support\Admin\Events;

use App\ApiClient\EventListing;
use App\ApiClient\EventListingDue;
use App\ApiClient\EventListingStatus;
use App\Enums\Tone;
use App\Support\Admin\Words;

/**
 * What the admins' screens say of where an event is posted (docs/design.md EVT-13, EVT-38, QUE-3): the
 * event's form's "Post to", the event's card "Posted to", the press that marks a listing posted by hand,
 * the posting defaults, and an item of the queue "Listings to post". Each says what the API answered and
 * works nothing out. A value a newer server sends that this frontend's client does not know reads as its
 * text ({@see Words}).
 */
final class ListingWords
{
    /** The form's fieldset. */
    public const string POST_TO = 'Post to';

    /** The line under the form's ticks. */
    public const string POSTED_WHEN_PUBLISHED = 'Posted when the event is published.';

    /** What the form and the card say where no place is set up. */
    public const string NO_PLACE = 'No place to post events to is set up.';

    /** What a repeat's form says in place of its ticks, as a link to the first event of its run. */
    public const string WITH_THE_FIRST = 'Posted with the first event of its run';

    /** Why Post to is drawn disabled while a change of this and following events or of all events is chosen. */
    public const string SET_ON_THE_FIRST = 'Set on the first event of the run';

    /** What the form says to a person who may not read the places. */
    public const string CANNOT_SEE = 'You can\'t see where events are posted.';

    /** The event's card. */
    public const string POSTED_TO = 'Posted to';

    /** The field of the modal that marks a listing posted. */
    public const string ADDRESS = 'Address of the listing';

    /** What a waiting row says where the listing carries no picture. */
    public const string NO_PICTURE = 'No picture.';

    /** The press on the events list, and the title of its modal. */
    public const string DEFAULTS = 'Posting defaults';

    /** The line of the defaults' modal. */
    public const string DEFAULTS_LINE = 'A new event starts with these. Each event can change them.';

    /** What the defaults' modal says where it saved. */
    public const string DEFAULTS_SAVED = 'The posting defaults were saved.';

    /** The tick of a place's default for a class. */
    public const string CLASSES = 'Classes';

    /** The tick of a place's default for a general event. */
    public const string GENERAL_EVENTS = 'General events';

    /**
     * Where a listing stands, as the card's Status says it: whether the event is posted there at all,
     * then what the API says of it.
     *
     * @param  EventListing  $listing  The listing as readEvent answered it.
     */
    public static function status(EventListing $listing): string
    {
        return match ($listing->status) {
            EventListingStatus::Posted => 'Posted',
            EventListingStatus::Pending => 'Sending',
            EventListingStatus::Failed => 'Failed',
            EventListingStatus::Waiting => 'Waiting for you',
            EventListingStatus::Canceled => 'Canceled',
            EventListingStatus::NotPosted => $listing->posted ? 'Not posted yet' : 'Off',
            default => Words::of($listing->status),
        };
    }

    /**
     * The kit's colour for a listing's Status.
     *
     * @param  EventListing  $listing  The listing.
     */
    public static function statusTone(EventListing $listing): Tone
    {
        return match ($listing->status) {
            EventListingStatus::Posted => Tone::Success,
            EventListingStatus::Failed => Tone::Danger,
            EventListingStatus::Waiting => Tone::Warning,
            default => Tone::Neutral,
        };
    }

    /**
     * The press that marks a waiting listing done, by what is due there, which is also its modal's
     * title; null where nothing this frontend knows is due.
     *
     * @param  EventListingDue|string|null  $due  What is due there, as the API answered it.
     */
    public static function mark(EventListingDue|string|null $due): ?string
    {
        return match ($due) {
            EventListingDue::Post => 'Mark as posted',
            EventListingDue::Change => 'Mark as changed',
            EventListingDue::Cancel => 'Mark as canceled',
            default => null,
        };
    }

    /**
     * What the event's page says once a listing was marked, by what was due.
     *
     * @param  EventListingDue|string|null  $due  What was due there.
     * @param  string  $place  The place's name.
     */
    public static function marked(EventListingDue|string|null $due, string $place): string
    {
        return match ($due) {
            EventListingDue::Change => 'Marked as changed at '.$place.'.',
            EventListingDue::Cancel => 'Marked as canceled at '.$place.'.',
            default => 'Marked as posted at '.$place.'.',
        };
    }
}
