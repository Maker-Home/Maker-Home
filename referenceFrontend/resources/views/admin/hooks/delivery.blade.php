{{--
    One delivery to an outgoing webhook (App\Http\Controllers\Admin\Hooks\ShowWebhookDelivery, INT-8, ADM-1), a
    record's page with no field of its own under its head (<x-record-head>, the part #deliveryHead), which stays
    in view: the way back and stepping ($steps), what happened, and in the head's line where it stands, in its
    tone. It has no Save and no More. Where Save would stand, Resend sends it again with its idempotency key,
    so a second press sends it once; it is drawn disabled, with the kit's sentence, for a person who may not
    resend it, and keeps where the page was opened from ($kept). Resend redraws the head and the attempts in
    place (ShowWebhookDelivery::PARTS).

    Two sections, which the head links to: Attempts (#deliveryAttempts, a part of the page), where it was sent,
    leading to the outgoing webhook's page, and its tries; and What was sent (#deliverySent).
--}}
@inject('keys', 'App\Support\Admin\IdempotencyKeys')
@use('App\Http\Controllers\Admin\Hooks\ReplayWebhookDelivery')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\IntegrationWords')
@php
    $title = IntegrationWords::hook($delivery->hookName);
@endphp
<x-notices.from every-refusal />
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$title" :steps="$steps" part="deliveryHead" :tone="IntegrationWords::stateTone($delivery->state)"
                   :sections="['deliveryAttempts' => 'Attempts', 'deliverySent' => 'What was sent']">
        <x-slot:line>
            <x-status :tone="IntegrationWords::stateTone($delivery->state)" data-testid="deliveryState">{{ IntegrationWords::deliveryState($delivery->state) }}</x-status>
        </x-slot:line>
        <x-slot:act>
            <x-permitted-action operation="replayWebhookDelivery" label="Resend" testid="replayForm" small>
                <form method="post" action="{{ route('admin.webhookDeliveries.replay', ['webhookDeliveryId' => $delivery->id, ...$kept]) }}" class="d-inline" data-mh-target="{{ \App\Http\Controllers\Admin\Hooks\ShowWebhookDelivery::PARTS }}" data-testid="replayForm">
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $keys->forForm(request(), ReplayWebhookDelivery::FORM) }}">
                    <x-button small variant="primary">Resend</x-button>
                </form>
            </x-permitted-action>
        </x-slot:act>
    </x-record-head>
    <div class="mh-record">
        <x-record-section id="deliveryAttempts" title="Attempts" card testid="sectionAttempts" data-mh-part>
            <dl class="row mb-0">
                <dt class="col-5">Sent to</dt>
                <dd class="col-7"><a href="{{ route('admin.webhooks.show', ['webhookSubscriptionId' => $delivery->webhookSubscriptionId]) }}">The outgoing webhook</a></dd>
                <dt class="col-5">Attempts</dt>
                <dd class="col-7">{{ $delivery->attempts }}</dd>
                <dt class="col-5">Last attempt</dt>
                <dd class="col-7"><x-moment :at="$delivery->lastAttemptAt" /></dd>
                <dt class="col-5">Last response</dt>
                <dd class="col-7">{{ IntegrationWords::reply($delivery->lastStatus) }}</dd>
                <dt class="col-5">Next attempt</dt>
                <dd class="col-7 mb-0"><x-moment :at="$delivery->nextAttemptAt" /></dd>
            </dl>
        </x-record-section>
        <x-record-section id="deliverySent" title="What was sent" card testid="sectionSent">
            @if ($delivery->body === null)
                <x-empty>What was sent is not available.</x-empty>
            @else
                <dl data-testid="sent">
                    <dt>Message id</dt>
                    <dd><code>{{ $delivery->body->id }}</code></dd>
                    <dt>Format version</dt>
                    <dd>{{ $delivery->body->version }}</dd>
                    <dt>Happened</dt>
                    <dd><x-moment :at="$delivery->body->happenedAt" /></dd>
                    <dt>Records</dt>
                    <dd>
                        @foreach ($delivery->body->ids as $name => $id)
                            <div>{{ \App\Support\Admin\Words::of((string) preg_replace('/Id$/', '', $name)) }}: <code>{{ $id }}</code></div>
                        @endforeach
                    </dd>
                    <dt>Fields changed</dt>
                    <dd>{{ $delivery->body->changedFields === [] ? 'None' : implode(', ', $delivery->body->changedFields) }}</dd>
                </dl>
                @if ($delivery->body->facts !== null)
                    <h3 class="h4">Personal data it included</h3>
                    <pre class="mb-0" tabindex="0" data-testid="facts">{{ json_encode($delivery->body->facts, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                @endif
            @endif
        </x-record-section>
    </div>
</x-layouts.admin>
