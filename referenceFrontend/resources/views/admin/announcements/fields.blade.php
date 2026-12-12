{{--
    The fields of an announcement (docs/design.md MSG-12), drawn inside a form: the New announcement form
    and the closure's forms. It asks the title; the body, with the marks it may use listed under it, as a
    document's body lists them, without the marks of a file or a picture, since an announcement has none;
    by $period, Starts ($startsAt), carrying beside it the value it was drawn with ($startsAtShown), and
    Ends ($endsAt) (`startsAndEnds`), Ends alone (`ends`), or neither (`none`); Website, Everyone or Signed in
    only, $website chosen on a fresh form; and Send to: each message transport in $transports
    (App\Http\Controllers\Admin\Announcements\AnnouncementTransport) under its name, with a tick for email
    and for text where it offers them, a tick for each destination it lists now, or the server's refusal
    to list them in their destination, and, where it lists any, Pinned destinations with a tick for each. Where the
    transports cannot be read, $transportsRefused says so in the server's words. $typed is what was typed
    and ticked; null for a form opened afresh. $form is the form's name, which its refusal names, and
    $faultPrefix, empty unless given, is put before each field's name where the refusal names it, as an
    operation that takes the announcement as one of its fields names them (`announcement.title`). Each
    field takes the whole width and the radios stand one under the other, so it fits a phone.
--}}
@use('App\Http\Controllers\Admin\Announcements\AnnouncementInput')
@use('App\Http\Controllers\Admin\Announcements\AnnouncementWords')
@php
    $faultPrefix ??= '';
    $chosen = $typed?->websiteVisibility ?? $website;
    $websiteFault = $faults->fieldFor($form, $faultPrefix.AnnouncementInput::WEBSITE);
@endphp
<x-field :form="$form" :faults="$faults" field="title" label="Title" width="long" :value="$typed?->title" required :api-field="$faultPrefix.'title'" autocomplete="off" maxlength="200" testid="announcementTitle" />
<x-field :form="$form" :faults="$faults" field="body" label="Body" type="textarea" :value="$typed?->body" required hint="Plain text with the marks below. Everything else shows exactly as typed, a tag or a script included." :api-field="$faultPrefix.'body'" rows="8" testid="announcementBody" />
@include('admin.announcements.marks')
<x-field-row>
    @if ($period === 'startsAndEnds')
        <x-field :form="$form" :faults="$faults" :field="AnnouncementInput::STARTS" :name="AnnouncementInput::STARTS" label="Starts" type="datetime-local" width="medium" :value="$startsAt" :api-field="$faultPrefix.AnnouncementInput::STARTS" testid="announcementStarts" />
        <input type="hidden" name="{{ AnnouncementInput::STARTS_SHOWN }}" value="{{ $startsAtShown }}">
    @endif
    @if ($period === 'startsAndEnds' || $period === 'ends')
        <x-field :form="$form" :faults="$faults" :field="AnnouncementInput::ENDS" :name="AnnouncementInput::ENDS" label="Ends" type="datetime-local" width="medium" :value="$endsAt" required :api-field="$faultPrefix.AnnouncementInput::ENDS" testid="announcementEnds" />
    @endif
</x-field-row>

<x-choices class="mb-3" data-testid="website" :name="AnnouncementInput::WEBSITE" id="announcementWebsite" label="Website" :choices="AnnouncementWords::WEBSITE" :value="$chosen->value" :error="$websiteFault" testid="website" stacked :hide-label="false" />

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
            @if ($transport->destinationsRefused !== null)
                <div data-testid="destinationsRefused"><x-refusal :refusal="$transport->destinationsRefused" /></div>
            @elseif ($transport->destinations === [])
                <p class="form-hint mb-0" data-testid="noPlaces">No destination to post to is set up.</p>
            @endif
            @foreach ($transport->destinations ?? [] as $destination)
                <label class="form-check">
                    <input class="form-check-input" type="checkbox" name="{{ AnnouncementInput::PLACES }}[]" value="{{ $destination->value() }}" @checked($typed?->ticksDestination($destination) ?? false) data-testid="tickPlace">
                    <span class="form-check-label">{{ $destination->name }}</span>
                </label>
            @endforeach
            @if ($transport->pinnedDestinations !== [])
                <h4 class="h5 mt-2 mb-1" data-testid="pinnedDestinations">Pinned destinations</h4>
                @foreach ($transport->pinnedDestinations as $persistent)
                    <label class="form-check">
                        <input class="form-check-input" type="checkbox" name="{{ AnnouncementInput::PERSISTENT }}[]" value="{{ $persistent['destination']->value() }}" @checked($typed?->ticksPin($persistent['destination']) ?? false) data-testid="tickPin">
                        <span class="form-check-label">{{ AnnouncementWords::pinTick($persistent['destination']->name, $persistent['most']) }}</span>
                    </label>
                @endforeach
            @endif
        </div>
    @endforeach
</fieldset>
