{{--
    One task of the security events task list (App\Http\Controllers\Admin\TaskLists\ShowSecurityEvent, SEC-28,
    ADM-1): $event is readSecurityEvent's answer. A record's page with no field of its own, under its head
    (<x-record-head>, the part #eventHead), which stays in view: Back alone ($steps, Steps::backAlone(), saying
    where it leads), and the title, what happened. It has no Save and no act of its own: where Save would
    stand, the head leads to the blocked IP addresses, where an address is blocked, drawn disabled with the
    kit's words where the person may not list them.

    It is one section, a card of its own name, so the head draws no links: what happened, the limit and what
    it counts, where it was a limit, who or what it is counted against, how many times, and the first and the
    last time.
--}}
@use('App\Support\Admin\Words')
@php
    $word = static fn (string $of, \BackedEnum|string $value): string => trim(view('admin.taskLists.words', ['of' => $of, 'value' => $value])->render());
    $title = $word('event', $event->type);
@endphp
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$title" :steps="$steps" part="eventHead">
        <x-slot:act>
            <x-button small :href="route('admin.limits.blocked')" testid="blockedAddresses" operation="listBlockedAddresses">Blocked IP addresses</x-button>
        </x-slot:act>
    </x-record-head>

    <div class="mh-record">
        <x-record-section id="eventSection" title="What happened, and how often" card testid="securityEvent">
            <x-facts testid="eventFacts">
                <x-facts.fact label="What happened" :value="$title" />
                @if ($event->rateLimitClass !== null)
                    <x-facts.fact label="Limit" :value="Words::of($event->rateLimitClass)" />
                @endif
                @if ($event->countedBy !== null)
                    <x-facts.fact label="Per" :value="$word('per', $event->countedBy)" />
                @endif
                <div class="mh-fact">
                    <dt class="mh-fact__label">Who or what</dt>
                    <dd class="mh-fact__value" data-testid="subject"><code>{{ $event->subject }}</code></dd>
                </div>
                <div class="mh-fact">
                    <dt class="mh-fact__label">How many times</dt>
                    <dd class="mh-fact__value" data-testid="count">{{ $event->count }}</dd>
                </div>
                <div class="mh-fact">
                    <dt class="mh-fact__label">First time</dt>
                    <dd class="mh-fact__value"><x-moment :at="$event->firstCountedAt" /></dd>
                </div>
                <div class="mh-fact">
                    <dt class="mh-fact__label">Last time</dt>
                    <dd class="mh-fact__value"><x-moment :at="$event->lastCountedAt" /></dd>
                </div>
            </x-facts>
        </x-record-section>
    </div>
</x-layouts.admin>
