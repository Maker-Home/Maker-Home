{{--
    One item of the security events queue (App\Http\Controllers\Admin\Queues\ShowSecurityEvent, SEC-28):
    $event is readSecurityEvent's answer. The page's head leads to the blocked addresses, drawn disabled
    where the person may not block an address ($mayBlock).
--}}
@use('App\Support\Admin\Words')
@php
    $word = static fn (string $of, \BackedEnum|string $value): string => trim(view('admin.queues.words', ['of' => $of, 'value' => $value])->render());
@endphp
<x-layouts.admin :title="$word('event', $event->type)">
    <x-page-header :title="$word('event', $event->type)" :back="route('admin.queues.show', ['queueKey' => 'securityEvents'])" back-label="Security events">
        <x-slot:actions>
            <x-permitted-action :when="$mayBlock" label="Blocked IP addresses" testid="blockedAddresses">
                <a class="btn btn-outline-primary" href="{{ route('admin.limits.blocked') }}" data-testid="blockedAddresses">Blocked IP addresses</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    <section class="card" aria-labelledby="eventTitle" data-testid="securityEvent">
        <div class="card-header">
            <h2 class="card-title" id="eventTitle">What happened, and how often</h2>
        </div>
        <div class="card-body">
            <dl class="row mb-0">
                <dt class="col-6 col-md-3">What happened</dt><dd class="col-6 col-md-9">{{ $word('event', $event->type) }}</dd>
                @if ($event->rateLimitClass !== null)
                    <dt class="col-6 col-md-3">Limit</dt><dd class="col-6 col-md-9">{{ Words::of($event->rateLimitClass) }}</dd>
                @endif
                @if ($event->countedBy !== null)
                    <dt class="col-6 col-md-3">Per</dt><dd class="col-6 col-md-9">{{ $word('per', $event->countedBy) }}</dd>
                @endif
                <dt class="col-6 col-md-3">Who or what</dt><dd class="col-6 col-md-9" data-testid="subject"><code>{{ $event->subject }}</code></dd>
                <dt class="col-6 col-md-3">How many times</dt><dd class="col-6 col-md-9" data-testid="count">{{ $event->count }}</dd>
                <dt class="col-6 col-md-3">First time</dt><dd class="col-6 col-md-9"><x-moment :at="$event->firstCountedAt" /></dd>
                <dt class="col-6 col-md-3">Last time</dt><dd class="col-6 col-md-9"><x-moment :at="$event->lastCountedAt" /></dd>
            </dl>
        </div>
    </section>
</x-layouts.admin>
