{{--
    One membership (App\Http\Controllers\Admin\Memberships\ShowMembership, MEM-6, MEM-11): its plan, its
    dates and its standing as the API derives it, why an admin assigned it and why one ended it early,
    where one did. One that covers a household is the payer's (R207): the page names the household and who
    pays. The reasons and who assigned it are there only for a caller the API shows them to (SEC-10).
    $mayEnd offers the form that ends an assigned membership early, which asks for a recent proof.
--}}
@use('App\Http\Controllers\Admin\Memberships\EndMembership')
@use('App\Support\Admin\Words')
<x-layouts.admin title="Membership">
    <x-slot:scripts>
        <script src="/assets/sendOnce.js?v={{ (int) filemtime(public_path('assets/sendOnce.js')) }}" defer></script>
    </x-slot:scripts>
    <div class="page-header d-print-none">
        <div class="page-pretitle"><a href="{{ route('admin.people.show', ['personId' => $membership->person->id]) }}">{{ $membership->person->name }}</a></div>
        <h1 class="page-title">{{ $membership->plan->name }}</h1>
    </div>
    @include('admin.shared.done')
    @if ($membership->inChargeElsewhere)
        <div class="alert alert-info" role="status" data-testid="inChargeElsewhere">
            The import source is in charge of this membership's dates and standing, so they are read-only here until that changes.
        </div>
    @endif
    <div class="row row-cards">
        <div class="col-12 col-lg-6">
            <section class="card" aria-labelledby="membershipTitle" data-testid="membership">
                <div class="card-header"><h2 class="card-title" id="membershipTitle">The membership</h2></div>
                <div class="card-body">
                    <dl class="row mb-0">
                        @if ($membership->householdId !== null)
                            <dt class="col-6 col-md-4">Covers</dt>
                            <dd class="col-6 col-md-8" data-testid="household"><a href="{{ route('admin.memberships.index', ['householdId' => $membership->householdId]) }}">A household</a></dd>
                            <dt class="col-6 col-md-4">Paid for by</dt>
                            <dd class="col-6 col-md-8" data-testid="holder"><a href="{{ route('admin.people.show', ['personId' => $membership->person->id]) }}">{{ $membership->person->name }}</a></dd>
                        @else
                            <dt class="col-6 col-md-4">Person</dt>
                            <dd class="col-6 col-md-8" data-testid="holder"><a href="{{ route('admin.people.show', ['personId' => $membership->person->id]) }}">{{ $membership->person->name }}</a></dd>
                        @endif
                        <dt class="col-6 col-md-4">Plan</dt><dd class="col-6 col-md-8"><a href="{{ route('admin.plans.show', ['planId' => $membership->plan->id]) }}">{{ $membership->plan->name }}</a></dd>
                        <dt class="col-6 col-md-4">Standing</dt><dd class="col-6 col-md-8" data-testid="standing">{{ Words::of($membership->standing) }}</dd>
                        <dt class="col-6 col-md-4">Started</dt><dd class="col-6 col-md-8">{{ $membership->startedOn ?? 'Not yet' }}</dd>
                        <dt class="col-6 col-md-4">Paid through</dt><dd class="col-6 col-md-8">{{ $membership->paidThrough ?? '—' }}</dd>
                        <dt class="col-6 col-md-4">Ends</dt><dd class="col-6 col-md-8" data-testid="endsOn">{{ $membership->endsOn ?? '—' }}</dd>
                        @if ($membership->canceledAt !== null)
                            <dt class="col-6 col-md-4">Canceled</dt><dd class="col-6 col-md-8"><x-moment :at="$membership->canceledAt" /></dd>
                        @endif
                        @if ($membership->assignment !== null)
                            <dt class="col-6 col-md-4">Assigned as</dt><dd class="col-6 col-md-8" data-testid="assignmentKind">{{ Words::of($membership->assignment->kind) }}</dd>
                            @if ($membership->assignment->reason !== null)
                                <dt class="col-6 col-md-4">Why</dt><dd class="col-6 col-md-8" data-testid="assignmentReason">{{ $membership->assignment->reason }}</dd>
                            @endif
                            @if ($membership->assignment->assignedByPersonId !== null)
                                <dt class="col-6 col-md-4">Assigned by</dt><dd class="col-6 col-md-8"><a href="{{ route('admin.people.show', ['personId' => $membership->assignment->assignedByPersonId]) }}">Who assigned it</a></dd>
                            @endif
                            @if ($membership->assignment->endReason !== null)
                                <dt class="col-6 col-md-4">Why it was ended</dt><dd class="col-6 col-md-8" data-testid="endReason">{{ $membership->assignment->endReason }}</dd>
                            @endif
                        @endif
                        @if ($membership->lastBroughtAt !== null)
                            <dt class="col-6 col-md-4">Last brought</dt><dd class="col-6 col-md-8" data-testid="lastBroughtAt"><x-moment :at="$membership->lastBroughtAt" /></dd>
                        @elseif ($membership->inChargeElsewhere)
                            <dt class="col-6 col-md-4">Last brought</dt><dd class="col-6 col-md-8" data-testid="lastBroughtAt">Not yet</dd>
                        @endif
                        <dt class="col-6 col-md-4">Last changed</dt><dd class="col-6 col-md-8"><x-moment :at="$membership->updatedAt" /></dd>
                    </dl>
                </div>
            </section>
        </div>
        @if ($mayEnd)
            <div class="col-12 col-lg-6">
                <section class="card" aria-labelledby="endTitle" data-testid="endForm">
                    <div class="card-header"><h2 class="card-title" id="endTitle">End it early</h2></div>
                    <div class="card-body">
                        @include('admin.shared.formRefusal', ['form' => EndMembership::FORM])
                        <p>An end moves earlier, never later. A membership assigned by mistake is ended here and assigned again. You will be asked to prove it is you.</p>
                        <form method="post" action="{{ route('admin.memberships.end', ['membershipId' => $membership->id]) }}" data-mh-send-once>
                            @csrf
                            @include('admin.shared.field', ['form' => EndMembership::FORM, 'field' => 'reason', 'name' => 'reason', 'label' => 'Why', 'type' => 'textarea', 'required' => true, 'hint' => 'Only admins read it.', 'value' => ''])
                            @include('admin.shared.field', ['form' => EndMembership::FORM, 'field' => 'endsOn', 'name' => 'endsOn', 'label' => 'Its last day', 'type' => 'date', 'hint' => 'Left empty, it ends at once: its last day is yesterday.', 'value' => ''])
                            <button type="submit" class="btn btn-danger">End the membership</button>
                        </form>
                    </div>
                </section>
            </div>
        @endif
    </div>
</x-layouts.admin>
