{{--
    Ask people to save a payment method (App\Http\Controllers\Admin\Money\MethodRequests\ShowStartMethodRequests,
    PAY-49, MIG-5, PAY-59): $people a page of the people found ($cursor its cursor), or the refusal of the
    search, drawn in their place; $search and $standing what they were found by, in a GET form of its own.
    The form below asks why and lists the people found, each with a box to tick, and sends those ticked,
    carrying $idempotencyKey. It says what each person is sent.
--}}
@use('App\ApiClient\RecoveryMethodRequestReason')
@use('App\ApiClient\Standing')
@use('App\Http\Controllers\Admin\Money\MethodRequests\ShowStartMethodRequests')
@use('App\Support\Admin\BillingWords')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Api\ShownRefusal')
@php
    $form = ShowStartMethodRequests::FORM;
    $kept = array_filter(['search' => $search, 'standing' => $standing?->value]);
    $standings = ['' => 'Any'];
    foreach (Standing::cases() as $one) {
        $standings[$one->value] = MembershipWords::standing($one);
    }
    $chosen = $faults->form === $form ? (string) old('reason', '') : '';
    $ticked = $faults->form === $form ? (array) old('personIds', []) : [];
@endphp
<x-layouts.admin title="Ask people to save a payment method">
    <x-page-header title="Ask people to save a payment method" :back="route('admin.methodRequests.index')" back-label="Payment method requests">
        Each person ticked gets the same series of messages a failed payment sends, which lead to their payment page. Someone already asked for the same reason is not asked again.
    </x-page-header>
    @include('admin.shared.done')
    <x-filters :action="route('admin.methodRequests.create')" id="peopleFilters" :active="count($kept)" label="Find people" data-testid="peopleFilters">
        <div>
            <label class="form-label" for="search">Name or email</label>
            <input type="search" class="form-control" id="search" name="search" value="{{ $search ?? '' }}">
        </div>
        <x-choices name="standing" label="Membership" :choices="$standings" :value="$standing?->value ?? ''" id="standing" />
    </x-filters>
    <x-card title="People" id="peopleTitle" testid="startForm">
        @include('admin.shared.formRefusal', ['form' => $form])
        @if ($people instanceof ShownRefusal)
            <x-refusal :refusal="$people" />
        @else
            <form method="post" action="{{ route('admin.methodRequests.start') }}">
                @csrf
                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                <fieldset class="mb-3">
                    <legend class="form-label required">Why they are asked</legend>
                    @foreach (RecoveryMethodRequestReason::cases() as $one)
                        <label class="form-check">
                            <input class="form-check-input" type="radio" name="reason" value="{{ $one->value }}" @checked($chosen === $one->value)>
                            <span class="form-check-label">{{ BillingWords::requestReason($one) }}</span>
                        </label>
                    @endforeach
                    @if ($faults->fieldFor($form, 'reason') !== null)
                        <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'reason') }}</div>
                    @endif
                </fieldset>
                <fieldset class="mb-3">
                    <legend class="form-label required">Who is asked</legend>
                    @if ($people->items === [])
                        <p class="text-secondary" data-testid="nobodyFound">Nobody is found. Search by another name, or for another membership.</p>
                    @else
                        @foreach ($people->items as $person)
                            <label class="form-check" data-testid="personChoice">
                                <input class="form-check-input" type="checkbox" name="personIds[]" value="{{ $person->id }}" @checked(in_array($person->id, $ticked, true))>
                                <span class="form-check-label">{{ $person->name }}</span>
                            </label>
                        @endforeach
                    @endif
                    @if ($faults->fieldFor($form, 'personIds') !== null)
                        <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'personIds') }}</div>
                    @endif
                </fieldset>
                <button type="submit" class="btn btn-primary" data-testid="startRequests">Ask the people ticked</button>
            </form>
            <x-admin.pager :first="$cursor !== null ? route('admin.methodRequests.create', $kept) : null"
                           :next="$people->nextCursor !== null ? route('admin.methodRequests.create', [...$kept, 'cursor' => $people->nextCursor]) : null" label="Pages of the people found" />
        @endif
    </x-card>
</x-layouts.admin>
