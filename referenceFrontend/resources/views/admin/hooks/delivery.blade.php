{{--
    One delivery to an outgoing webhook (App\Http\Controllers\Admin\Hooks\ShowWebhookDelivery), with what
    was sent, and a replay for a person who may replay, with its idempotency key.
--}}
@inject('keys', 'App\Support\Admin\IdempotencyKeys')
@php
    use App\Support\Admin\IntegrationWords;
    $hookName = is_string($delivery->hookName) ? $delivery->hookName : $delivery->hookName->value;
@endphp
<x-layouts.admin title="Webhook delivery">
    <div class="page-header d-print-none">
        <div class="row align-items-center g-2">
            <div class="col">
                <div class="page-pretitle"><a href="{{ route('admin.webhookDeliveries') }}">Webhook deliveries</a></div>
                <h1 class="page-title">{{ $hookName }}</h1>
            </div>
            <div class="col-auto">
                <span class="badge {{ IntegrationWords::stateBadge($delivery->state) }}" data-testid="deliveryState">{{ IntegrationWords::deliveryState($delivery->state) }}</span>
            </div>
        </div>
    </div>

    <x-admin.feedback :refusal="$refusal" :notice="$notice" />

    <div class="row row-cards">
        <div class="col-12 col-lg-5">
            <section class="card" aria-labelledby="triesTitle">
                <div class="card-header"><h2 class="card-title" id="triesTitle">Its tries</h2></div>
                <div class="card-body">
                    <dl class="row mb-0">
                        <dt class="col-sm-5">Subscription</dt>
                        <dd class="col-sm-7"><a href="{{ route('admin.webhooks.show', ['webhookSubscriptionId' => $delivery->webhookSubscriptionId]) }}">The subscription</a></dd>
                        <dt class="col-sm-5">Tries</dt>
                        <dd class="col-sm-7">{{ $delivery->attempts }}</dd>
                        <dt class="col-sm-5">Last try</dt>
                        <dd class="col-sm-7"><x-moment :at="$delivery->lastAttemptAt" /></dd>
                        <dt class="col-sm-5">Last answer</dt>
                        <dd class="col-sm-7">{{ $delivery->lastStatus ?? 'None' }}</dd>
                        <dt class="col-sm-5">Next try</dt>
                        <dd class="col-sm-7"><x-moment :at="$delivery->nextAttemptAt" /></dd>
                    </dl>
                </div>
                @if ($mayReplay)
                    <div class="card-footer">
                        <form method="post" action="{{ route('admin.webhookDeliveries.replay', ['webhookDeliveryId' => $delivery->id]) }}" data-testid="replayForm">
                            @csrf
                            <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $keys->forForm(request(), \App\Http\Controllers\Admin\Hooks\ReplayWebhookDelivery::FORM) }}">
                            <button type="submit" class="btn btn-primary">Replay it</button>
                        </form>
                    </div>
                @endif
            </section>
        </div>
        <div class="col-12 col-lg-7">
            <section class="card" aria-labelledby="sentTitle">
                <div class="card-header"><h2 class="card-title" id="sentTitle">What was sent</h2></div>
                <div class="card-body">
                    @if ($delivery->body === null)
                        <p class="mb-0">The API did not send what was delivered.</p>
                    @else
                        <dl class="row" data-testid="sent">
                            <dt class="col-sm-4">Hook id</dt>
                            <dd class="col-sm-8"><code>{{ $delivery->body->id }}</code></dd>
                            <dt class="col-sm-4">Payload version</dt>
                            <dd class="col-sm-8">{{ $delivery->body->version }}</dd>
                            <dt class="col-sm-4">Happened</dt>
                            <dd class="col-sm-8"><x-moment :at="$delivery->body->happenedAt" /></dd>
                            <dt class="col-sm-4">Records</dt>
                            <dd class="col-sm-8">
                                @foreach ($delivery->body->ids as $name => $id)
                                    <div>{{ $name }}: <code>{{ $id }}</code></div>
                                @endforeach
                            </dd>
                            <dt class="col-sm-4">Fields changed</dt>
                            <dd class="col-sm-8">{{ $delivery->body->changedFields === [] ? 'None' : implode(', ', $delivery->body->changedFields) }}</dd>
                        </dl>
                        @if ($delivery->body->facts !== null)
                            <h3 class="h4">The facts it carried</h3>
                            <pre class="mb-0" tabindex="0" data-testid="facts">{{ json_encode($delivery->body->facts, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                        @endif
                    @endif
                </div>
            </section>
        </div>
    </div>
</x-layouts.admin>
