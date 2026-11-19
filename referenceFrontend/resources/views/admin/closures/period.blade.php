{{--
    The first page that declares a closure (App\Services\Admin\Closures\ClosurePages, EVT-27): From and
    Until, each a date and a time in the organization's time zone, the reason, and the announcement, from
    $draft. $faults holds the refusal of the period or the texts, drawn above the form and on each field it
    names. Continue sends it to the events of the period, with the choices already made. It is a step of
    a flow, so its form is a page of its own.
--}}
@use('App\Services\Admin\Closures\ClosurePages')
@use('App\Support\Admin\Closures\ClosureDraft')
@use('App\Support\Admin\Closures\ClosureWords')
@php($refusal = $faults->refusalFor(ClosurePages::FORM))
<x-layouts.admin title="Declare a closure" width="reading">
    <x-page-header title="Declare a closure" :back="route('admin.closures.index')" back-label="Closures" />
    @if ($refusal !== null)
        <x-refusal :refusal="$refusal->withoutFields(ClosureDraft::PERIOD_FIELDS)" />
    @endif
    <form method="post" action="{{ route('admin.closures.events') }}" class="card" data-testid="closurePeriod" data-mh-page>
        @csrf
        <div class="card-body">
            @include('admin.shared.field', ['form' => ClosurePages::FORM, 'field' => 'startsAt', 'name' => 'startsAt', 'label' => 'From', 'type' => 'datetime-local', 'required' => true, 'value' => $draft->startsAt])
            @include('admin.shared.field', ['form' => ClosurePages::FORM, 'field' => 'endsAt', 'name' => 'endsAt', 'label' => 'Until', 'type' => 'datetime-local', 'required' => true, 'value' => $draft->endsAt])
            @include('admin.shared.field', ['form' => ClosurePages::FORM, 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason', 'required' => true, 'autocomplete' => 'off', 'value' => $draft->reason])
            @include('admin.shared.field', ['form' => ClosurePages::FORM, 'field' => 'announcement', 'name' => 'announcement', 'label' => 'Announcement', 'type' => 'textarea', 'rows' => 6, 'required' => true, 'hint' => ClosureWords::SENT_TO, 'value' => $draft->announcement])
            @foreach ($draft->choices as $eventId => $choice)
                <input type="hidden" name="{{ ClosureDraft::CHOICES }}[{{ $eventId }}]" value="{{ $choice }}">
            @endforeach
        </div>
        <div class="card-footer">
            <button type="submit" class="btn btn-primary">Continue</button>
        </div>
    </form>
</x-layouts.admin>
