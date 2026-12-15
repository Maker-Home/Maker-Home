{{--
    The check before a closure is declared (App\Services\Admin\Closures\ClosurePages, EVT-27): what is about
    to happen as counted lines, $canceled sessions canceled with their $registrations, the instructors of
    $asked sessions asked, then where and until when the announcement is shown and each of its ticks
    ($announcementLines); under Announcement its title and its body; then the period, $startsAt and
    $endsAt, and the reason. Its form carries what the pages took and $idempotencyKey, and Declare the
    closure sends it, which may ask to confirm it is you, drawn disabled with $declareRefused where the
    person may not declare it. Back draws the sessions' page again with the choices made and the
    announcement as typed. $faults holds a refusal that names neither the period nor a session. It is the last
    step of a flow, whose Declare leads to the closure's page, so its form is a page of its own, sent once
    by its press.
--}}
@use('App\Services\Admin\Closures\ClosurePages')
@use('App\Support\Admin\Closures\ClosureWords')
@use('App\Support\Admin\IdempotencyKeys')
@php($refusal = $faults->refusalFor(ClosurePages::FORM))
<x-layouts.admin title="Declare a closure" width="reading">
    <x-page-header title="Declare a closure" :back="route('admin.closures.index')" back-label="Closures">Step 3 of 3: check what will happen. Nothing is declared until you press Declare the closure.</x-page-header>
    @if ($refusal !== null)
        <x-refusal :refusal="$refusal" />
    @endif
    <section class="card mb-3" aria-labelledby="closureCheckTitle" data-testid="closureCheck">
        <div class="card-header"><h2 class="card-title" id="closureCheckTitle">What happens</h2></div>
        <div class="card-body">
            <ul data-testid="closureCounts">
                @if ($canceled > 0)
                    <li data-testid="canceledLine">{{ ClosureWords::canceled($canceled, $registrations) }}</li>
                @endif
                @if ($asked > 0)
                    <li data-testid="askedLine">{{ ClosureWords::asked($asked) }}</li>
                @endif
                @foreach ($announcementLines as $line)
                    <li data-testid="announcementLine">{{ $line }}</li>
                @endforeach
            </ul>
            <h3 class="h4">Announcement</h3>
            <p class="fw-bold mb-2" data-testid="announcementTitle">{{ $draft->announcement->title }}</p>
            <div class="mb-3">@include('admin.closures.text', ['text' => $draft->announcement->body, 'testid' => 'announcement'])</div>
            <dl class="mb-0">
                <dt>From</dt>
                <dd><x-moment :at="$startsAt" /></dd>
                <dt>Until</dt>
                <dd><x-moment :at="$endsAt" /></dd>
                <dt>Reason</dt>
                <dd data-testid="reason">{{ $draft->reason }}</dd>
            </dl>
        </div>
    </section>
    <form method="post" action="{{ route('admin.closures.declare') }}" data-testid="closureDeclare" data-mh-page>
        @csrf
        @include('admin.closures.carried', ['draft' => $draft])
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <div class="btn-list">
            <x-permitted-action operation="declareClosure" :when="$declareRefused === null" label="Declare the closure" testid="declareTheClosure" :words="$declareRefused ?? ''"><x-button variant="danger" testid="declareTheClosure">Declare the closure</x-button></x-permitted-action>
            <x-button formaction="{{ route('admin.closures.sessions') }}" shows-only>Back</x-button>
        </div>
    </form>
</x-layouts.admin>
