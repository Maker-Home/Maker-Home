{{--
    A session's own links and where it is posted, as the tab Session of the session's page and of New session
    draws them, in the parts `links` and `posting`, each drawn where `parts` names it, or both where it is null
    (EVT-11, EVT-15, EVT-38). $form is the form's name, $faults the page's faults, $typedKept whether the
    refusal kept what was typed; $links the session's links, each row with Edit, Remove and, with two or more,
    Move up and Move down, "+ Add link" under them, beside what the list was drawn with, so Save sends the list
    whole only where it changed; $linksWhyOff the kit's sentence where the person may not set them, and $closed
    whether the session is canceled, when the rows are drawn disabled without it and nothing is sent;
    $listingChoices where the session is posted, drawn disabled while another choice than This session is chosen
    for a session of a run ($runRanges, with $rangeNow the choice the form is drawn with); $drawn false on New
    session, where nothing is posted. A refusal of a link is drawn at its row, and one of the list under the
    rows. It draws its fields alone: where it stands is the caller's.
--}}
@use('App\ApiClient\SessionRange')
@php
    $parts ??= null;
    $drawn ??= true;
    $runRanges ??= null;
    $rangeNow ??= null;
@endphp
@if (($parts === null || in_array('links', $parts, true)) && $links !== null)
    <fieldset class="mb-3" @disabled($linksWhyOff !== null || ($closed ?? false)) data-testid="eventLinksGroup">
        <legend class="form-label">Links</legend>
        <p class="form-hint mt-0">Slides, a video or a page to read, in this order. Only the people registered see them.</p>
        <input type="hidden" name="{{ \App\Http\Controllers\Admin\Sessions\SessionLinksInput::DRAWN }}" value="{{ $links['drawn'] }}">
        <x-repeater :name="\App\Support\Sessions\SessionLinkRows::FIELD" thing="link" :rows="$links['rows']" :blank="['title' => '', 'description' => '', 'url' => '', 'position' => '']" row="sessions.linkRow"
                    :with="['form' => $form, 'faults' => $faults]" testid="eventLinkRow" ordered
                    :disabled="$linksWhyOff === null ? null : 'eventLinksNoPermission'" />
        @if ($faults->fieldFor($form, \App\Support\Sessions\SessionLinkRows::FIELD) !== null)
            <div class="invalid-feedback d-block" data-testid="eventLinksFault">{{ $faults->fieldFor($form, \App\Support\Sessions\SessionLinkRows::FIELD) }}</div>
        @endif
        @if ($linksWhyOff !== null)
            <div class="form-hint mb-3" id="eventLinksNoPermission" data-testid="eventLinksNoPermission">{{ $linksWhyOff }}</div>
        @endif
    </fieldset>
@endif
@if ($parts === null || in_array('posting', $parts, true))
    @include('admin.sessions.listings.choices', ['form' => $form, 'drawn' => $drawn, 'typedKept' => $typedKept, 'listingChoices' => $listingChoices,
        'rangeShownWhen' => $runRanges === null ? null : ['on' => 'range:'.SessionRange::ThisSession->value, 'off' => 'range:'.SessionRange::ThisAndFollowing->value.' '.SessionRange::AllSessions->value],
        'rangeCurrent' => $rangeNow])
@endif
