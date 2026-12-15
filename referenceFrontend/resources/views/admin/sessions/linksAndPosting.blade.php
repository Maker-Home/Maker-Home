{{--
    A session's section Links and posting, as the session's page draws it, in two parts, each drawn where
    `parts` names it, or both where it is null:
    - `links`: where the read gives the session's links ($links, App\Http\Controllers\Admin\Sessions\SessionLinksInput,
      EVT-11), the rows the instructor's Links draws (events.linkRow, <x-repeater>), each with Edit, Remove,
      and Move up and Move down where there are two or more (public/assets/orderRows.js), and "+ Add link"
      under them, twenty at most, beside what the list was drawn with, so Save sends the list whole only where
      it changed. It is drawn disabled with the kit's sentence ($linksWhyOff) where the session's answer says the
      person may not set them (`yours.maySetLinks`), and without it where $closed says the session is
      canceled, so nothing of it is sent. A refusal of a link is drawn at
      its row, and one of the list under the rows.
    - `posting`: where the session is posted (admin.events.listings.choices, $listingChoices), as its listings
      say, drawn disabled while another choice than This session is chosen for a session of a run ($runRanges,
      with $rangeNow the choice the form is drawn with). On New session ($drawn false) it is drawn as nothing
      was posted yet.

    It draws its fields alone: where it stands is the caller's. $form is the form's name, $faults the page's
    faults, and $typedKept whether the refusal kept what was typed.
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
        <x-repeater :name="\App\Support\Sessions\SessionLinkRows::FIELD" thing="link" :rows="$links['rows']" :blank="['title' => '', 'url' => '', 'position' => '']" row="sessions.linkRow"
                    :with="['form' => $form, 'faults' => $faults]" testid="eventLinkRow" :most="\App\Support\Sessions\SessionLinkRows::MOST" :most-words="\App\Http\Controllers\Admin\Sessions\SessionLinksInput::MOST_WORDS" ordered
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
