{{--
    Giving a person a service (App\Http\Controllers\Admin\Services\ShowAssignService, SVC-2): $person is the
    person it is for, and $services the services on offer the API gave, with $servicesRefusal where it refused.
    Each price of each service is a choice, the term's id its value; a service with no free unit is said so and
    offers none. Then whether its first term is given without charge, with the reason, or charged to the saved
    card of the person who pays for them. $idempotencyKey is the key the form sends, so a second press gives no
    second holding. It is a form's own page (<x-modal-page>): the person's page opens it in a modal, and it is
    a page of its own with script off.
--}}
@use('App\Http\Controllers\Admin\Services\AssignService')
@use('App\Http\Controllers\Admin\Services\ShowAssignService')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\ServiceWords')
@php
    $form = AssignService::FORM;
    $typed = $faults->form === $form;
    $chosen = $typed ? old('serviceTermId') : null;
    $free = $typed && old('withoutCharge') === '1';
@endphp
<x-layouts.admin :title="ShowAssignService::TITLE" width="reading">
    <x-modal-page :title="ShowAssignService::TITLE" id="assignService" testid="assignServiceForm" save="Assign it"
                  :back="route('admin.people.show', ['personId' => $person->id])"
                  :action="route('admin.people.services.store', ['personId' => $person->id])"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>For {{ $person->name }}</x-slot:line>
        @if ($servicesRefusal !== null)
            <x-refusal :refusal="$servicesRefusal" />
        @endif
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <fieldset class="mb-3">
            <legend class="form-label required">Service</legend>
            @forelse ($services as $service)
                <div class="mb-2" data-testid="assignChoice">
                    <div class="fw-bold">{{ $service->name }}</div>
                    @if (ServiceWords::noneFree($service))
                        <div class="text-secondary small" data-testid="noneFree">{{ ServiceWords::NONE_FREE }}</div>
                    @else
                        @foreach ($service->terms as $term)
                            @if ($term->offered)
                                <label class="form-check">
                                    <input @class(['form-check-input', 'is-invalid' => $faults->fieldFor($form, 'serviceTermId') !== null]) type="radio" name="serviceTermId" value="{{ $term->id }}" required @checked($chosen === $term->id)>
                                    <span class="form-check-label">{{ MembershipWords::price($term->price, $term->term) }}</span>
                                </label>
                            @endif
                        @endforeach
                    @endif
                </div>
            @empty
                <p class="text-secondary mb-0" data-testid="noServicesToGive">No service is offered now.</p>
            @endforelse
            @if ($faults->fieldFor($form, 'serviceTermId') !== null)
                <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'serviceTermId') }}</div>
            @endif
        </fieldset>
        <div class="mb-3">
            <label class="form-check">
                <input class="form-check-input" type="checkbox" name="withoutCharge" value="1" @checked($free) aria-describedby="assignFreeHint">
                <span class="form-check-label">Give the first payment without charge</span>
            </label>
            <div class="form-hint" id="assignFreeHint">Left off, the first payment is charged now to the saved card of whoever pays for them. Later payments are charged as usual.</div>
        </div>
        @include('admin.shared.field', ['form' => $form, 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason for assigning it without charge', 'type' => 'textarea', 'hint' => 'Only when it is given without charge. Only admins read it.'])
    </x-modal-page>
</x-layouts.admin>
