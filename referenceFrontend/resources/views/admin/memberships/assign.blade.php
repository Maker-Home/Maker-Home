{{--
    Assigning a membership (App\Http\Controllers\Admin\Memberships\ShowAssignMembership, MEM-11): $person
    is the person it is for, and $plans the plans the API gave, with $plansRefusal where it refused;
    $idempotencyKey is the key the form sends, so a second press assigns no second membership.
--}}
@use('App\ApiClient\AssignmentKind')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\Words')
<x-layouts.admin title="Assign a membership">
    <x-slot:scripts>
        <script src="/assets/sendOnce.js?v={{ (int) filemtime(public_path('assets/sendOnce.js')) }}" defer></script>
    </x-slot:scripts>
    <div class="page-header d-print-none">
        <div class="page-pretitle"><a href="{{ route('admin.people.show', ['personId' => $person->id]) }}">{{ $person->name }}</a></div>
        <h1 class="page-title">Assign a membership</h1>
    </div>
    <section class="card" aria-labelledby="assignTitle">
        <div class="card-header"><h2 class="card-title" id="assignTitle">For {{ $person->name }}</h2></div>
        <div class="card-body">
            @include('admin.shared.formRefusal', ['form' => 'assign'])
            @if ($plansRefusal !== null)
                <x-refusal :refusal="$plansRefusal" />
            @endif
            <p>It starts without an invoice. The plan's other start conditions still apply. You may be asked to prove it is you.</p>
            <form method="post" action="{{ route('admin.people.memberships.store', ['personId' => $person->id]) }}" data-testid="assignForm" data-mh-send-once>
                @csrf
                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                <div class="mb-3">
                    <label class="form-label required" for="assign-planId">Plan</label>
                    <select @class(['form-select', 'is-invalid' => $faults->fieldFor('assign', 'planId') !== null]) id="assign-planId" name="planId" required>
                        <option value="">Choose a plan</option>
                        @foreach ($plans as $plan)
                            <option value="{{ $plan->id }}" @selected(old('planId') === $plan->id)>{{ $plan->name }}</option>
                        @endforeach
                    </select>
                    @if ($faults->fieldFor('assign', 'planId') !== null)
                        <div class="invalid-feedback">{{ $faults->fieldFor('assign', 'planId') }}</div>
                    @endif
                </div>
                <fieldset class="mb-3">
                    <legend class="form-label required">What kind</legend>
                    @foreach (AssignmentKind::cases() as $kind)
                        <label class="form-check">
                            <input @class(['form-check-input', 'is-invalid' => $faults->fieldFor('assign', 'kind') !== null]) type="radio" name="kind" value="{{ $kind->value }}" required @checked(old('kind') === $kind->value)>
                            <span class="form-check-label">{{ Words::of($kind) }}</span>
                        </label>
                    @endforeach
                    @if ($faults->fieldFor('assign', 'kind') !== null)
                        <div class="invalid-feedback d-block">{{ $faults->fieldFor('assign', 'kind') }}</div>
                    @endif
                </fieldset>
                @include('admin.shared.field', ['form' => 'assign', 'field' => 'reason', 'name' => 'reason', 'label' => 'Why', 'type' => 'textarea', 'required' => true, 'hint' => 'Only admins read it.'])
                @include('admin.shared.field', ['form' => 'assign', 'field' => 'endsOn', 'name' => 'endsOn', 'label' => 'Ends on', 'type' => 'date', 'hint' => 'Left empty, it has no end.'])
                <button type="submit" class="btn btn-primary">Assign it</button>
            </form>
        </div>
    </section>
</x-layouts.admin>
