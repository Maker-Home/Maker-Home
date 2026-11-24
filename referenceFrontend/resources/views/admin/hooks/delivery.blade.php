{{--
    One delivery to an outgoing webhook (App\Http\Controllers\Admin\Hooks\ShowWebhookDelivery). Sending it
    again leads, in the page's header, with its idempotency key, so a second press sends it once; it is
    drawn disabled, with the kit's sentence, for a person who may not resend it. Beside the main column its tries; in the main column what was sent.
    Resend redraws the head and the attempts in place (ShowWebhookDelivery::PARTS).
--}}
@inject('keys', 'App\Support\Admin\IdempotencyKeys')
@php
    use App\Support\Admin\IntegrationWords;
@endphp
<x-layouts.admin title="Webhook delivery">
    <div id="deliveryHead" data-mh-part>
        <x-page-header :title="IntegrationWords::hook($delivery->hookName)" :back="route('admin.webhookDeliveries')" back-label="Webhook deliveries">
            <span class="badge {{ IntegrationWords::stateBadge($delivery->state) }}" data-testid="deliveryState">{{ IntegrationWords::deliveryState($delivery->state) }}</span>
            <x-slot:actions>
                <x-permitted-action operation="replayWebhookDelivery" label="Resend" testid="replayForm">
                    <form method="post" action="{{ route('admin.webhookDeliveries.replay', ['webhookDeliveryId' => $delivery->id]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Hooks\ShowWebhookDelivery::PARTS }}" data-testid="replayForm">
                        @csrf
                        <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $keys->forForm(request(), \App\Http\Controllers\Admin\Hooks\ReplayWebhookDelivery::FORM) }}">
                        <button type="submit" class="btn btn-primary">Resend</button>
                    </form>
                </x-permitted-action>
            </x-slot:actions>
        </x-page-header>
    </div>

    <x-admin.feedback :refusal="$refusal" :notice="$notice" />

    <x-split>
        <x-slot:side>
            <x-card title="Attempts" id="triesTitle" part="deliveryAttempts">
                <dl class="mb-0">
                    <dt>Sent to</dt>
                    <dd><a href="{{ route('admin.webhooks.show', ['webhookSubscriptionId' => $delivery->webhookSubscriptionId]) }}">The outgoing webhook</a></dd>
                    <dt>Attempts</dt>
                    <dd>{{ $delivery->attempts }}</dd>
                    <dt>Last attempt</dt>
                    <dd><x-moment :at="$delivery->lastAttemptAt" /></dd>
                    <dt>Last response</dt>
                    <dd>{{ IntegrationWords::reply($delivery->lastStatus) }}</dd>
                    <dt>Next attempt</dt>
                    <dd class="mb-0"><x-moment :at="$delivery->nextAttemptAt" /></dd>
                </dl>
            </x-card>
        </x-slot:side>
        <x-card title="What was sent" id="sentTitle">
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
        </x-card>
    </x-split>
</x-layouts.admin>
