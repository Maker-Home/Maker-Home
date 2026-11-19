<?php

declare(strict_types=1);

namespace App\Services\EventListings;

use App\Http\Resources\EventListings\EventListing as EventListingAnswer;
use App\Http\Resources\EventListings\EventPublisher;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\EventListings\EventListingView;

/**
 * The answers of event listings (docs/design.md EVT-13, EVT-38): each with its place, where it stands and
 * what is due now, and who marked it posted. A place whose plugin's folder is gone is named as its record
 * names it.
 */
final readonly class EventListingAnswers
{
    /**
     * @param  IntegrationKeyService  $keys  The id of a key that marked one posted.
     */
    public function __construct(private IntegrationKeyService $keys) {}

    /**
     * The answer for a listing as it stands.
     *
     * @param  EventListingView  $view  The listing.
     *
     * @throws \LogicException When the listing names a plugin that is not on record.
     */
    public function of(EventListingView $view): EventListingAnswer
    {
        $listing = $view->listing;
        if ($view->place !== null) {
            $publisher = EventPublisher::of($view->place);
        } else {
            $record = PluginRecord::query()->whereKey($listing->plugin_id)->first() ?? throw new \LogicException('A listing names a plugin on record.');
            $publisher = new EventPublisher($record->publicId(), $record->name);
        }
        $person = $listing->posted_by_person_id === null ? null : Person::query()->whereKey($listing->posted_by_person_id)->first();
        $keyId = $this->keys->publicIdOf($listing->posted_by_integration_key_id);

        return new EventListingAnswer(
            $publisher,
            $view->status,
            $view->due,
            $listing->address,
            $listing->posted_at,
            $person instanceof Person ? PersonSummary::of($person) : null,
            $keyId,
            $listing->failure,
        );
    }
}
