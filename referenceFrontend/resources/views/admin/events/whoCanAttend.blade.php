{{--
    An event's section Who can attend, as the event's page draws it, a new event's page among them
    (docs/design.md EVT-1). A class's who can come is its course's: from $courseFacts, the class as the API
    answered it or the course scheduled as readCourse answered it, drawn read only with a link to the course
    ($courseFactsId) where it is changed. A general event, $courseFacts null, asks who can come
    (<x-feature::events.who-can-come>, as $group holds it, a new event's as it starts) and, as one tick, Override
    Agreements, ask for none, ticked where it asks none (`agreementsAsked` false) and unticked on a new event.

    It draws its fields alone: where it stands, and whether it is shown for the course chosen, is the
    caller's. admin/events/facts.blade.php draws it inside the course's facts or the general event's.
    $form is the form's name, $faults the page's faults, $now the value a field stands at and $fault a
    field's fault (App\Support\Admin\Events\EventDetailsDrawn), and $fromLabel, where not null, says under
    the choice that one left unchosen is the event's it starts from.
--}}
@if ($courseFacts !== null)
    <x-feature::events.who-can-come :form="$form" :faults="$faults" :group="$courseFacts->whoCanCome" :read-only="true" :course="$courseFactsId === null ? null : route('admin.courses.show', ['courseId' => $courseFactsId])" testid="classWhoCanCome" />
@else
    <x-feature::events.who-can-come :form="$form" :faults="$faults" :group="$group" testid="eventWhoCanCome" />

    <div class="mb-3" data-testid="agreementsOverride">
        {{-- Ticked sends `0` after the hidden `1`: the API's agreementsAsked keeps its sense, and the tick says the override. --}}
        <input type="hidden" name="agreementsAsked" value="1">
        <x-field field="agreementsAsked" name="agreementsAsked" id="{{ $form }}-agreementsAsked" label="Override Agreements, ask for none" type="checkbox" value="0" :checked="$now('agreementsAsked') === '0'"
                 :error="$fault('agreementsAsked')" hint="The doors there still ask what they ask. An event that asks agreements takes no guests." testid="agreementsAskedOverride" />
        @if ($fromLabel !== null)
            <div class="form-hint">{{ $fromLabel }}</div>
        @endif
    </div>
@endif
