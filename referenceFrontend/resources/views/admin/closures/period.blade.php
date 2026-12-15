{{--
    The first page that declares a closure (App\Services\Admin\Closures\ClosurePages, EVT-27): From and
    Until, each a date and a time in the organization's time zone, and the reason, from $draft. $faults
    holds the refusal of the period, drawn above the form and on each field it names. Continue sends it to
    the sessions of the period, with the announcement and the choices already made. It is a step of a flow,
    so its form is a page of its own.
--}}
@use('App\Services\Admin\Closures\ClosurePages')
@use('App\Support\Admin\Closures\ClosureDraft')
@php($refusal = $faults->refusalFor(ClosurePages::FORM))
<x-layouts.admin title="Declare a closure" width="reading">
    <x-page-header title="Declare a closure" :back="route('admin.closures.index')" back-label="Closures">Step 1 of 3: the period and the reason. Step 2 chooses what happens to each session in the period and writes the announcement, and step 3 checks it all before it is declared.</x-page-header>
    @if ($refusal !== null)
        <x-refusal :refusal="$refusal->withoutFields(ClosureDraft::PERIOD_FIELDS)" />
    @endif
    <form method="post" action="{{ route('admin.closures.sessions') }}" class="card" data-testid="closurePeriod" data-mh-page>
        @csrf
        <div class="card-body">
            <x-field-row>
                <x-field :form="ClosurePages::FORM" :faults="$faults" field="startsAt" label="From" type="datetime-local" width="medium" :value="$draft->startsAt" required />
                <x-field :form="ClosurePages::FORM" :faults="$faults" field="endsAt" label="Until" type="datetime-local" width="medium" :value="$draft->endsAt" required />
            </x-field-row>
            <x-field :form="ClosurePages::FORM" :faults="$faults" field="reason" label="Reason" :value="$draft->reason" required autocomplete="off" />
            @foreach ($draft->announcement->hidden(false) as $field)
                <input type="hidden" name="{{ $field['name'] }}" value="{{ $field['value'] }}">
            @endforeach
            @foreach ($draft->choices as $sessionId => $choice)
                <input type="hidden" name="{{ ClosureDraft::CHOICES }}[{{ $sessionId }}]" value="{{ $choice }}">
            @endforeach
        </div>
        <div class="card-footer">
            <x-button variant="primary" operation="declareClosure" testid="periodContinue">Continue to step 2</x-button>
        </div>
    </form>
</x-layouts.admin>
