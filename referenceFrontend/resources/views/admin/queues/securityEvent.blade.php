{{--
    One item of the security events queue (App\Http\Controllers\Admin\Queues\ShowSecurityEvent, SEC-28):
    $event is readSecurityEvent's answer; $mayBlock whether the person may block an address, so is led to
    the blocked addresses.
--}}
@use('App\Support\Admin\Words')
<x-layouts.admin title="Security event">
    <div class="page-header d-print-none">
        <div class="page-pretitle"><a href="{{ route('admin.queues.show', ['queueKey' => 'securityEvents']) }}">Security events</a></div>
        <h1 class="page-title">{{ Words::of($event->kind) }}</h1>
    </div>
    <section class="card" aria-labelledby="eventTitle" data-testid="securityEvent">
        <div class="card-header">
            <h2 class="card-title" id="eventTitle">What was refused, and how often</h2>
            @if ($mayBlock)
                <div class="card-actions"><a class="btn btn-outline-primary" href="{{ route('admin.limits.blocked') }}">The blocked addresses</a></div>
            @endif
        </div>
        <div class="card-body">
            <dl class="row mb-0">
                <dt class="col-6 col-md-3">What</dt><dd class="col-6 col-md-9">{{ Words::of($event->kind) }}</dd>
                @if ($event->rateLimitClass !== null)
                    <dt class="col-6 col-md-3">Limit</dt><dd class="col-6 col-md-9">{{ Words::of($event->rateLimitClass) }}</dd>
                @endif
                @if ($event->countedBy !== null)
                    <dt class="col-6 col-md-3">Counted by</dt><dd class="col-6 col-md-9">{{ Words::of($event->countedBy) }}</dd>
                @endif
                <dt class="col-6 col-md-3">Against</dt><dd class="col-6 col-md-9" data-testid="subject"><code>{{ $event->subject }}</code></dd>
                <dt class="col-6 col-md-3">Times</dt><dd class="col-6 col-md-9" data-testid="count">{{ $event->count }}</dd>
                <dt class="col-6 col-md-3">First</dt><dd class="col-6 col-md-9"><x-moment :at="$event->firstCountedAt" /></dd>
                <dt class="col-6 col-md-3">Last</dt><dd class="col-6 col-md-9"><x-moment :at="$event->lastCountedAt" /></dd>
            </dl>
        </div>
    </section>
</x-layouts.admin>
