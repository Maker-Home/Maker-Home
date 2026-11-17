{{--
    The form that adds a service or changes one (App\Http\Controllers\Admin\Services\ShowServiceForm, SVC-1,
    SVC-3). $service is the service changed, or null for a new one. It asks the name, a price by the month and
    by the year, either left empty for a term it is not offered on, the currency, who may take it, the grace in
    days and whether it may be taken now; a new one also asks whether it hands out numbered units, which never
    changes. Each field is named as App\Http\Controllers\Admin\Services\ServiceInput reads it. It is a form's
    own page (<x-modal-page>): the list opens it in a modal, and it is a page of its own with script off.
--}}
@use('App\ApiClient\PlanTerm')
@use('App\ApiClient\ServiceTakenBy')
@use('App\Http\Controllers\Admin\Services\SaveService')
@use('App\Http\Controllers\Admin\Services\ServiceInput')
@use('App\Support\Admin\MoneyAmount')
@use('App\Support\Admin\ServiceWords')
@php
    $form = SaveService::FORM;
    $title = $service === null ? 'Add a service' : 'Edit '.$service->name;
    $typed = $faults->form === $form;
    $prices = [];
    $currency = '';
    foreach ($service?->terms ?? [] as $term) {
        if ($term->offered) {
            $prices[$term->term instanceof \BackedEnum ? $term->term->value : $term->term] = MoneyAmount::typed($term->price->amount, $term->price->currency);
            $currency = $term->price->currency;
        }
    }
    $takenBy = $service === null ? ServiceTakenBy::MembersInGoodStanding->value : ($service->takenBy instanceof \BackedEnum ? $service->takenBy->value : $service->takenBy);
    $takenBy = $typed ? old('takenBy', $takenBy) : $takenBy;
    $offered = $typed ? old('offered') === '1' : ($service?->offered ?? true);
    $numbered = $typed && old('numbered') === '1';
    $graceDays = $service === null ? '0' : (string) intdiv($service->gracePeriodSeconds, ServiceInput::DAY);
    $priceLabels = [PlanTerm::Monthly->value => 'Price by the month', PlanTerm::Yearly->value => 'Price by the year'];
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" id="service" testid="serviceForm" :save="$service === null ? 'Add the service' : 'Save the changes'" :method="$service === null ? 'post' : 'patch'"
                  :back="route('admin.services.index')" :action="$service === null ? route('admin.services.add') : route('admin.services.change', ['serviceId' => $service->id])"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>{{ $service === null ? 'Members see its name and its prices before they take it.' : 'Whether it hands out numbered units never changes.' }}</x-slot:line>
        @include('admin.shared.field', ['form' => $form, 'field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off', 'value' => $service?->name, 'hint' => 'As members read it, such as Storage tote.'])
        <div class="row g-3">
            @foreach ($priceLabels as $term => $label)
                <div class="col-12 col-md-6">
                    @include('admin.shared.field', ['form' => $form, 'field' => ServiceInput::PRICE.'.'.$term, 'apiField' => $term === PlanTerm::Monthly->value && $faults->fieldFor($form, 'terms') !== null ? 'terms' : null, 'name' => ServiceInput::PRICE.'['.$term.']', 'label' => $label, 'autocomplete' => 'off', 'value' => $prices[$term] ?? '', 'hint' => 'Such as 5.00. Leave it empty where it is not offered that way.'])
                </div>
            @endforeach
        </div>
        @include('admin.shared.field', ['form' => $form, 'field' => 'currency', 'name' => 'currency', 'label' => 'Currency', 'required' => true, 'autocomplete' => 'off', 'value' => $currency, 'hint' => 'Three letters, such as USD.'])
        <fieldset class="mb-3">
            <legend class="form-label required">Who takes it</legend>
            @foreach (ServiceTakenBy::cases() as $case)
                <label class="form-check">
                    <input @class(['form-check-input', 'is-invalid' => $faults->fieldFor($form, 'takenBy') !== null]) type="radio" name="takenBy" value="{{ $case->value }}" required @checked($takenBy === $case->value)>
                    <span class="form-check-label">{{ ServiceWords::takenBy($case) }}</span>
                </label>
            @endforeach
            @if ($faults->fieldFor($form, 'takenBy') !== null)
                <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'takenBy') }}</div>
            @endif
        </fieldset>
        @include('admin.shared.field', ['form' => $form, 'field' => 'gracePeriodDays', 'apiField' => 'gracePeriodSeconds', 'name' => 'gracePeriodDays', 'label' => 'Grace period, in days', 'type' => 'number', 'required' => true, 'value' => $graceDays, 'hint' => 'How many days a holding still runs after a missed payment.'])
        @if ($service === null)
            <div class="mb-3">
                <label class="form-check">
                    <input class="form-check-input" type="checkbox" name="numbered" value="1" @checked($numbered) aria-describedby="serviceNumberedHint">
                    <span class="form-check-label">It hands out numbered units</span>
                </label>
                <div class="form-hint" id="serviceNumberedHint">Such as totes or pallet spaces, each with its own number and place. Then it is limited to the units you add. This never changes.</div>
            </div>
        @endif
        <label class="form-check">
            <input class="form-check-input" type="checkbox" name="offered" value="1" @checked($offered)>
            <span class="form-check-label">It can be taken now</span>
        </label>
    </x-modal-page>
</x-layouts.admin>
