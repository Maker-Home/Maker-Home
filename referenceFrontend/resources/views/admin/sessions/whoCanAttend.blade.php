{{--
    A session's section Who can attend, as the session's page and a new session's draw it: a class's is its
    program's, read only with a link to the program, and a session's asks who can come and, as one tick,
    Override Agreements, ask for none (EVT-1). $programFacts is the class or the program scheduled as the API
    answered it, with $programFactsId the program the link leads to, or null for a session, which asks the
    fields as $group holds them, a new session's as it starts, the tick ticked where it asks no agreements and
    unticked on a new session; $form the form's name, $faults the page's faults, $now the value a field stands
    at, $fault a field's fault, and $fromLabel, where not null, the line that a choice left unchosen is the
    session's it starts from. It draws its fields alone: where it stands, and whether it is shown for the
    program chosen, is the caller's.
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
