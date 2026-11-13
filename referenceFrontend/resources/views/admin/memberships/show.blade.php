{{--
    One membership (App\Http\Controllers\Admin\Memberships\ShowMembership, MEM-6, MEM-11): its plan, its
    dates and its standing as the API derives it, and why an admin assigned it where one did. The reason
    and who assigned it are there only for a caller the API shows them to (SEC-10).
--}}
@use('App\Support\Admin\Words')
<x-layouts.admin title="Membership">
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
    <section class="card" aria-labelledby="membershipTitle" data-testid="membership">
        <div class="card-header"><h2 class="card-title" id="membershipTitle">The membership</h2></div>
        <div class="card-body">
            <dl class="row mb-0">
                <dt class="col-6 col-md-3">Person</dt><dd class="col-6 col-md-9"><a href="{{ route('admin.people.show', ['personId' => $membership->person->id]) }}">{{ $membership->person->name }}</a></dd>
                <dt class="col-6 col-md-3">Plan</dt><dd class="col-6 col-md-9"><a href="{{ route('admin.plans.show', ['planId' => $membership->plan->id]) }}">{{ $membership->plan->name }}</a></dd>
                <dt class="col-6 col-md-3">Standing</dt><dd class="col-6 col-md-9" data-testid="standing">{{ Words::of($membership->standing) }}</dd>
                <dt class="col-6 col-md-3">Started</dt><dd class="col-6 col-md-9">{{ $membership->startedOn ?? 'Not yet' }}</dd>
                <dt class="col-6 col-md-3">Paid through</dt><dd class="col-6 col-md-9">{{ $membership->paidThrough ?? '—' }}</dd>
                <dt class="col-6 col-md-3">Ends</dt><dd class="col-6 col-md-9">{{ $membership->endsOn ?? '—' }}</dd>
                @if ($membership->canceledAt !== null)
                    <dt class="col-6 col-md-3">Canceled</dt><dd class="col-6 col-md-9">{{ Words::moment($membership->canceledAt) }}</dd>
                @endif
                @if ($membership->assignment !== null)
                    <dt class="col-6 col-md-3">Assigned as</dt><dd class="col-6 col-md-9" data-testid="assignmentKind">{{ Words::of($membership->assignment->kind) }}</dd>
                    @if ($membership->assignment->reason !== null)
                        <dt class="col-6 col-md-3">Why</dt><dd class="col-6 col-md-9" data-testid="assignmentReason">{{ $membership->assignment->reason }}</dd>
                    @endif
                    @if ($membership->assignment->assignedByPersonId !== null)
                        <dt class="col-6 col-md-3">Assigned by</dt><dd class="col-6 col-md-9"><a href="{{ route('admin.people.show', ['personId' => $membership->assignment->assignedByPersonId]) }}">Who assigned it</a></dd>
                    @endif
                @endif
                <dt class="col-6 col-md-3">Last changed</dt><dd class="col-6 col-md-9">{{ Words::moment($membership->updatedAt) }}</dd>
            </dl>
        </div>
    </section>
</x-layouts.admin>
