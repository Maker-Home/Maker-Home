{{--
    An event's section Links and posting, as the event's page draws it, in two parts, each drawn where
    `parts` names it, or both where it is null:
    - `links`: where the read gives the event's links ($links, App\Http\Controllers\Admin\Events\EventLinksInput,
      EVT-11), the rows the instructor's Links draws (events.linkRow, <x-repeater>), each with Edit, Remove,
      and Move up and Move down where there are two or more (public/assets/orderRows.js), and "+ Add link"
      under them, twenty at most, beside what the list was drawn with, so Save sends the list whole only where
      it changed. It is drawn disabled with the kit's sentence ($linksWhyOff) where the event's answer says the
      person may not set them (`yours.maySetLinks`), and without it where $closed says the event is
      canceled, so nothing of it is sent. A refusal of a link is drawn at
      its row, and one of the list under the rows.
    - `posting`: where the event is posted (admin.events.listings.choices, $listingChoices), as its listings
      say, drawn disabled while another choice than This event is chosen for an event of a run ($runRanges,
      with $rangeNow the choice the form is drawn with); $courseNow is the course the form is drawn with.
      On a new event's page ($drawn false) it is drawn as nothing was posted yet, and $leftGeneral, where
      true, says that a choice left for a general event is the one of the event it starts from.

    It draws its fields alone: where it stands is the caller's. $form is the form's name, $faults the page's
    faults, $courses the courses the API gave, and $typedKept whether the refusal kept what was typed.
--}}
@use('App\ApiClient\EventRange')
@php
    $parts ??= null;
    $drawn ??= true;
    $leftGeneral ??= false;
    $runRanges ??= null;
    $rangeNow ??= null;
    $courseNow ??= null;
@endphp
@if (($parts === null || in_array('links', $parts, true)) && $links !== null)
    <fieldset class="mb-3" @disabled($linksWhyOff !== null || ($closed ?? false)) data-testid="eventLinksGroup">
        <legend class="form-label">Links</legend>
        <p class="form-hint mt-0">Slides, a video or a page to read, in this order. Only the people registered see them.</p>
        <input type="hidden" name="{{ \App\Http\Controllers\Admin\Events\EventLinksInput::DRAWN }}" value="{{ $links['drawn'] }}">
        <x-repeater :name="\App\Support\Events\EventLinkRows::FIELD" thing="link" :rows="$links['rows']" :blank="['title' => '', 'address' => '', 'position' => '']" row="events.linkRow"
                    :with="['form' => $form, 'faults' => $faults]" testid="eventLinkRow" :most="\App\Support\Events\EventLinkRows::MOST" :most-words="\App\Http\Controllers\Admin\Events\EventLinksInput::MOST_WORDS" ordered
                    :disabled="$linksWhyOff === null ? null : 'eventLinksNoPermission'" />
        @if ($faults->fieldFor($form, \App\Support\Events\EventLinkRows::FIELD) !== null)
            <div class="invalid-feedback d-block" data-testid="eventLinksFault">{{ $faults->fieldFor($form, \App\Support\Events\EventLinkRows::FIELD) }}</div>
        @endif
        @if ($linksWhyOff !== null)
            <div class="form-hint mb-3" id="eventLinksNoPermission" data-testid="eventLinksNoPermission">{{ $linksWhyOff }}</div>
        @endif
    </fieldset>
@endif
@if ($parts === null || in_array('posting', $parts, true))
    @include('admin.events.listings.choices', ['form' => $form, 'courses' => $courses, 'leftGeneral' => $leftGeneral, 'drawn' => $drawn, 'typedKept' => $typedKept, 'listingChoices' => $listingChoices,
        'rangeShownWhen' => $runRanges === null ? null : ['on' => 'range:'.EventRange::ThisEvent->value, 'off' => 'range:'.EventRange::ThisAndFollowing->value.' '.EventRange::AllEvents->value],
        'rangeCurrent' => $rangeNow, 'courseNow' => $courseNow])
@endif
