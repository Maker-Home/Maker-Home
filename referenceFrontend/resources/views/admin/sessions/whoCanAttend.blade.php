{{--
    A session's section Who can attend, as the session's page draws it, a new session's page among them
    (docs/design.md EVT-1). A class's who can come is its program's: from $programFacts, the class as the API
    answered it or the program scheduled as readProgram answered it, drawn read only with a link to the program
    ($programFactsId) where it is changed. A session, $programFacts null, asks who can come
    (<x-feature::sessions.who-can-come>, as $group holds it, a new session's as it starts) and, as one tick, Override
    Agreements, ask for none, ticked where it asks none (`agreementsAsked` false) and unticked on a new session.

    It draws its fields alone: where it stands, and whether it is shown for the program chosen, is the
    caller's. admin/sessions/facts.blade.php draws it inside the program's facts or the session's.
    $form is the form's name, $faults the page's faults, $now the value a field stands at and $fault a
    field's fault (App\Support\Admin\Sessions\SessionDetailsDrawn), and $fromLabel, where not null, says under
    the choice that one left unchosen is the session's it starts from.
--}}
@if ($programFacts !== null)
    <x-feature::sessions.who-can-come :form="$form" :faults="$faults" :group="$programFacts->whoCanCome" :read-only="true" :program="$programFactsId === null ? null : route('admin.programs.show', ['programId' => $programFactsId])" testid="classWhoCanCome" />
@else
    <x-feature::sessions.who-can-come :form="$form" :faults="$faults" :group="$group" testid="eventWhoCanCome" />

    <div class="mb-3" data-testid="agreementsOverride">
        {{-- Ticked sends `0` after the hidden `1`: the API's agreementsAsked keeps its sense, and the tick says the override. --}}
        <input type="hidden" name="agreementsAsked" value="1">
        <x-field field="agreementsAsked" name="agreementsAsked" id="{{ $form }}-agreementsAsked" label="Override Agreements, ask for none" type="checkbox" value="0" :checked="$now('agreementsAsked') === '0'"
                 :error="$fault('agreementsAsked')" hint="The doors there still ask what they ask. A program that asks agreements takes no guests." testid="agreementsAskedOverride" />
        @if ($fromLabel !== null)
            <div class="form-hint">{{ $fromLabel }}</div>
        @endif
    </div>
@endif
