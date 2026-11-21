{{--
    The form of a new announcement (App\Http\Controllers\Admin\Announcements\ShowAnnouncementForm, MSG-12).
    It asks the title; the body, with the marks it may use listed under it, as a document's body lists
    them, without the marks of a file or a picture, since an announcement has none; and Send to: Homepage,
    ticked and disabled, saying it is always shown; Website; then each message transport in $transports
    (App\Http\Controllers\Admin\Announcements\AnnouncementTransport) under its name, with a tick for email
    and for text where it offers them, and a tick for each shared place it lists now, or the server's
    refusal to list them in their place. Where the transports cannot be read, $transportsRefused says so in
    the server's words, and Homepage and Website still work. $typed is what was typed and ticked, kept after
    a refusal or brought back from the confirm; null for a form opened afresh. The form carries
    $idempotencyKey, which its confirm carries on to the press that posts. Post opens the confirm, which
    names each tick before anything is sent. A form's own page (<x-modal-page>), which the list opens in a
    modal.
--}}
@use('App\Http\Controllers\Admin\Announcements\AnnouncementInput')
@use('App\Http\Controllers\Admin\Announcements\AnnouncementWords')
@use('App\Http\Controllers\Admin\Announcements\PostAnnouncement')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = PostAnnouncement::FORM;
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

        <fieldset class="mb-3" data-testid="sendTo">
            <legend class="form-label">Send to</legend>
            <label class="form-check">
                <input class="form-check-input" type="checkbox" checked disabled aria-describedby="announcementHomepageHint" data-testid="tickHomepage">
                <span class="form-check-label">Homepage</span>
                <span class="form-hint d-block" id="announcementHomepageHint">{{ AnnouncementWords::ALWAYS_SHOWN }}</span>
            </label>
            <label class="form-check">
                <input class="form-check-input" type="checkbox" name="{{ AnnouncementInput::WHERE }}[{{ AnnouncementInput::WEBSITE }}]" value="1" @checked($typed?->onWebsite ?? false) data-testid="tickWebsite">
                <span class="form-check-label">Website</span>
            </label>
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
                </div>
            @endforeach
        </fieldset>
    </x-modal-page>
</x-layouts.admin>
