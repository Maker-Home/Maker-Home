{{--
    The form of a new announcement (App\Http\Controllers\Admin\Announcements\ShowAnnouncementForm, MSG-12).
    It asks the title; the body, with the marks it may use listed under it, as a document's body lists
    them, without the marks of a file or a picture, since an announcement has none; Starts ($startsAt,
    filled with now), carrying beside it the value it was drawn with ($startsAtShown); Ends ($endsAt, empty
    on a fresh form); Website, Everyone or Signed in only, Signed in only chosen on a fresh form; and Send
    to: each message transport in $transports (App\Http\Controllers\Admin\Announcements\AnnouncementTransport)
    under its name, with a tick for email and for text where it offers them, a tick for each shared place it
    lists now, or the server's refusal to list them in their place, and, where it lists any, Persistent
    places with a tick for each. Where the transports cannot be read, $transportsRefused says so in the
    server's words. $typed is what was typed and ticked, kept after a refusal or brought back from the
    confirm; null for a form opened afresh. The form carries $idempotencyKey, which its confirm carries on to
    the press that posts. Post opens the confirm, which names each tick before anything is sent. A form's own
    page (<x-modal-page>), which the list opens in a modal; each field takes the modal's whole width and the
    radios stand one under the other, so it fits a phone.
--}}
@use('App\ApiClient\AnnouncementWebsiteVisibility')
@use('App\Http\Controllers\Admin\Announcements\AnnouncementInput')
@use('App\Http\Controllers\Admin\Announcements\AnnouncementWords')
@use('App\Http\Controllers\Admin\Announcements\PostAnnouncement')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = PostAnnouncement::FORM;
    $website = $typed?->websiteVisibility ?? AnnouncementWebsiteVisibility::SignedIn;
@endphp
<x-layouts.admin title="New announcement" width="reading">
    <x-modal-page title="New announcement" id="announcementForm" testid="announcementForm" save="Post"
                  :back="route('admin.announcements.index')" :action="route('admin.announcements.review')" :refusal="$faults->refusalFor($form)">
        <x-slot:line>Nothing is posted or sent until you confirm.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @include('admin.shared.field', ['form' => $form, 'field' => 'title', 'name' => 'title', 'label' => 'Title', 'required' => true, 'autocomplete' => 'off', 'maxlength' => 200, 'value' => $typed?->title, 'testid' => 'announcementTitle'])
        @include('admin.shared.field', ['form' => $form, 'field' => 'body', 'name' => 'body', 'label' => 'Body', 'type' => 'textarea', 'rows' => 8, 'required' => true, 'value' => $typed?->body, 'testid' => 'announcementBody',
            'hint' => 'Plain text with the marks below. Everything else shows exactly as typed, a tag or a script included.'])
        @include('admin.announcements.marks')
        @include('admin.shared.field', ['form' => $form, 'field' => AnnouncementInput::STARTS, 'name' => AnnouncementInput::STARTS, 'label' => 'Starts', 'type' => 'datetime-local', 'value' => $startsAt, 'testid' => 'announcementStarts'])
        <input type="hidden" name="{{ AnnouncementInput::STARTS_SHOWN }}" value="{{ $startsAtShown }}">
        @include('admin.shared.field', ['form' => $form, 'field' => AnnouncementInput::ENDS, 'name' => AnnouncementInput::ENDS, 'label' => 'Ends', 'type' => 'datetime-local', 'required' => true, 'value' => $endsAt, 'testid' => 'announcementEnds'])

        <fieldset class="mb-3" data-testid="website">
            <legend class="form-label">Website</legend>
            @foreach (AnnouncementWords::WEBSITE as $value => $words)
                <label class="form-check">
                    <input class="form-check-input" type="radio" name="{{ AnnouncementInput::WEBSITE }}" value="{{ $value }}" @checked($website->value === $value) data-testid="website-{{ $value }}">
                    <span class="form-check-label">{{ $words }}</span>
                </label>
            @endforeach
        </fieldset>

        <fieldset class="mb-3" data-testid="sendTo">
            <legend class="form-label">Send to</legend>
            @if ($transportsRefused !== null)
                <div class="mt-2" data-testid="transportsRefused"><x-refusal :refusal="$transportsRefused" /></div>
            @endif
            @foreach ($transports as $transport)
                <div class="mt-3" data-testid="transport">
                    <h3 class="h4 mb-1">{{ $transport->name }}</h3>
                    @foreach ($transport->channels as $channel)
                        <label class="form-check">
                            <input class="form-check-input" type="checkbox" name="{{ AnnouncementInput::CHANNELS }}[{{ $channel->value }}]" value="1" @checked($typed?->ticks($channel) ?? false) data-testid="tick-{{ $channel->value }}">
                            <span class="form-check-label">{{ AnnouncementWords::tick($channel) }}</span>
                        </label>
                    @endforeach
                    @if ($transport->placesRefused !== null)
                        <div data-testid="placesRefused"><x-refusal :refusal="$transport->placesRefused" /></div>
                    @elseif ($transport->places === [])
                        <p class="form-hint mb-0" data-testid="noPlaces">No place to post to is set up.</p>
                    @endif
                    @foreach ($transport->places ?? [] as $place)
                        <label class="form-check">
                            <input class="form-check-input" type="checkbox" name="{{ AnnouncementInput::PLACES }}[]" value="{{ $place->value() }}" @checked($typed?->ticksPlace($place) ?? false) data-testid="tickPlace">
                            <span class="form-check-label">{{ $place->name }}</span>
                        </label>
                    @endforeach
                    @if ($transport->persistentPlaces !== [])
                        <h4 class="h5 mt-2 mb-1" data-testid="persistentPlaces">Persistent places</h4>
                        @foreach ($transport->persistentPlaces as $persistent)
                            <label class="form-check">
                                <input class="form-check-input" type="checkbox" name="{{ AnnouncementInput::PERSISTENT }}[]" value="{{ $persistent['place']->value() }}" @checked($typed?->ticksPersistent($persistent['place']) ?? false) data-testid="tickPersistent">
                                <span class="form-check-label">{{ AnnouncementWords::persistentTick($persistent['place']->name, $persistent['most']) }}</span>
                            </label>
                        @endforeach
                    @endif
                </div>
            @endforeach
        </fieldset>
    </x-modal-page>
</x-layouts.admin>
