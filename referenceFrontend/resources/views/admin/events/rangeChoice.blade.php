{{--
    Which events of a run a cancel, a move, an edit or a change of instructors reaches (docs/design.md
    EVT-15), as a calendar's box for a recurring event asks it: three plain radios, This event, This and
    following events, All events. A choice that would change no event, as the event's read answered it
    ($ranges, App\ApiClient\EventRangeCounts), is drawn disabled, with $nothingLeft ("Nothing left to
    cancel") as its title and as words a screen reader reads after it; where $thisEventOpen is true, This
    event never is, since an edit or a change of instructors acts on an event that is over too. $form is the
    form, whose refusal of `range` is drawn under the choice, and whose sent choice is drawn again after a
    refusal; This event is chosen otherwise. The form's button follows the choice (<x-fits>), drawn by the
    choice as App\Support\Admin\Events\EventDetailsDrawn::rangeChosen(request(), ) gives it.
--}}
@use('App\ApiClient\EventRange')
@use('App\Http\Controllers\Admin\Events\EventInput')
@use('App\Support\Admin\Events\EventWords')
@php
    $name = EventInput::RANGE;
    $counts = [
        EventRange::ThisEvent->value => $ranges->thisEvent,
        EventRange::ThisAndFollowing->value => $ranges->thisAndFollowing,
        EventRange::AllEvents->value => $ranges->allEvents,
    ];
    $chosen = \App\Support\Admin\Events\EventDetailsDrawn::rangeChosen(request(), $ranges, $faults, $form, $thisEventOpen ?? false);
    $rangeFault = $faults->fieldFor($form, $name);
    $thisEventOpen ??= false;
@endphp
<fieldset class="mb-3" data-testid="rangeChoice">
    <legend class="visually-hidden">Which events</legend>
    @foreach ($counts as $value => $count)
        @if ($count !== null)
            @php($off = $count->events === 0 && ! ($thisEventOpen && $value === EventRange::ThisEvent->value))
            <div class="form-check" data-testid="range-{{ $value }}"@if ($off) title="{{ $nothingLeft }}"@endif>
                <input class="form-check-input" type="radio" id="{{ $form }}-range-{{ $loop->index }}" name="{{ $name }}" value="{{ $value }}" @checked(! $off && $value === $chosen) @disabled($off)>
                <label class="form-check-label" for="{{ $form }}-range-{{ $loop->index }}">{{ EventWords::range(EventRange::from($value)) }}@if ($off)<span class="visually-hidden">, {{ $nothingLeft }}</span>@endif</label>
            </div>
        @endif
    @endforeach
    @if ($rangeFault !== null)
        <div class="invalid-feedback d-block">{{ $rangeFault }}</div>
    @endif
</fieldset>
