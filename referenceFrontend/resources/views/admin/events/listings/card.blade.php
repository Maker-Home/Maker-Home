{{--
    Where an event is posted, on the admins' page of it (admin/events/show.blade.php, EVT-13, EVT-38): the
    card "Posted to", from the listings readEvent answered ($event->listings). Each place by its
    name, with its Status (App\Support\Admin\Events\ListingWords::status()), the server's words of a failure
    or of why it waits for a person, and View where the place gave the listing's address. A listing that
    waits to be posted by hand shows what to post: its picture small with Download, or "No picture.", and
    its Title, Text and Link, each with Copy (assets/copy.js, which shows the button and acts in the browser
    alone). Under them Mark as posted, Mark as changed or Mark as canceled, by what is due, opens the form
    of App\Http\Controllers\Admin\Events\Listings\ShowMarkListing in a modal, drawn disabled where the person
    may not call markEventListingPosted. Its save redraws this card and the page's head, which takes the event's
    new tag (ShowEvent::LISTING_MARKS); it holds no field, so it stands inside the page's form, beside Post to. It is drawn in
    the part #eventListings, always, and holds nothing where the answer carries no listings.
--}}
@use('App\ApiClient\EventListingStatus')
@use('App\Support\Admin\Events\ListingWords')
<div id="{{ \App\Http\Controllers\Admin\Events\ShowEvent::LISTINGS }}" data-mh-part>
@if ($event->listings !== null)
    <section class="card mt-3" aria-labelledby="eventListingsTitle" data-testid="eventListings">
        <div class="card-header">
            <h2 class="card-title" id="eventListingsTitle">{{ ListingWords::POSTED_TO }}</h2>
        </div>
        @if ($event->listings === [])
            <div class="card-body"><p class="text-secondary mb-0" data-testid="noListingPlace">{{ ListingWords::NO_PLACE }}</p></div>
        @else
            <div class="list-group list-group-flush">
                @foreach ($event->listings as $listing)
                    @php
                        $place = $listing->publisher->id;
                        $view = $listing->address !== null && preg_match('#^https?://#i', $listing->address) === 1 ? $listing->address : null;
                        $mark = ListingWords::mark($listing->due);
                        $prepared = $listing->status === EventListingStatus::Waiting ? $listing->prepared : null;
                    @endphp
                    <div class="list-group-item" id="listing-{{ $place }}" data-testid="eventListing">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <span class="fw-medium" data-testid="listingPlace">{{ $listing->publisher->name }}</span>
                            <x-status :tone="ListingWords::statusTone($listing)" data-testid="listingStatus">{{ ListingWords::status($listing) }}</x-status>
                            @if ($view !== null)
                                <a class="ms-auto" href="{{ $view }}" target="_blank" rel="noopener noreferrer" data-testid="listingView">View</a>
                            @endif
                        </div>
                        @if ($listing->failure !== null && in_array($listing->status, [EventListingStatus::Failed, EventListingStatus::Waiting], true))
                            <p class="text-secondary mb-0 mt-1" data-testid="listingFailure">{{ $listing->failure }}</p>
                        @endif
                        @if ($prepared !== null)
                            <div class="mt-3" data-testid="listingPrepared">
                                <div class="mb-3" data-testid="listingPicture">
                                    @if ($prepared->picture !== null)
                                        <img class="mh-event-picture mh-event-picture--thumb d-block mb-2" src="{{ $prepared->picture->address }}" width="{{ $prepared->picture->width }}" height="{{ $prepared->picture->height }}" alt="{{ $prepared->title }}" data-testid="listingPictureImage">
                                        <x-button small :href="$prepared->picture->address" testid="listingPictureDownload" download>Download</x-button>
                                    @else
                                        <p class="text-secondary mb-0" data-testid="listingNoPicture">{{ ListingWords::NO_PICTURE }}</p>
                                    @endif
                                </div>
                                @foreach (['title' => ['Title', $prepared->title], 'text' => ['Text', $prepared->text], 'link' => ['Link', $prepared->link]] as $part => [$label, $value])
                                    <div class="mb-3">
                                        <label class="form-label" for="listing-{{ $place }}-{{ $part }}">{{ $label }}</label>
                                        <div class="input-group">
                                            @if ($part === 'text')
                                                <textarea class="form-control" id="listing-{{ $place }}-{{ $part }}" rows="5" readonly data-testid="listingText">{{ $value }}</textarea>
                                            @else
                                                <input class="form-control" type="text" id="listing-{{ $place }}-{{ $part }}" value="{{ $value }}" readonly data-testid="listing{{ ucfirst($part) }}">
                                            @endif
                                            <button type="button" class="btn" data-mh-copy="listing-{{ $place }}-{{ $part }}" hidden data-testid="listingCopy">Copy</button>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                        @if ($listing->status === EventListingStatus::Waiting && $mark !== null)
                            <div class="mt-2">
                                <x-permitted-action operation="markEventListingPosted" :label="$mark" testid="markListing" small>
                                    <x-button variant="primary" small :href="route('admin.events.listings.mark', ['eventId' => $event->id, 'publisherId' => $place, ...\App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request())])" modal :target="\App\Http\Controllers\Admin\Events\ShowEvent::LISTING_MARKS" testid="markListing">{{ $mark }}</x-button>
                                </x-permitted-action>
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
    </section>
@endif
</div>
