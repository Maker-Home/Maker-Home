{{--
    One stored incoming webhook (App\Http\Controllers\Admin\Hooks\ShowIncomingWebhook): the message as it
    arrived, as plain text, and a replay for a person who may replay.
--}}
@php
    use App\Support\Admin\IntegrationWords;
@endphp
<x-layouts.admin title="Incoming webhook">
    <div class="page-header d-print-none">
        <div class="row align-items-center g-2">
            <div class="col">
                <div class="page-pretitle"><a href="{{ route('admin.incomingWebhooks') }}">Incoming webhooks</a></div>
                <h1 class="page-title">A call received <x-admin.moment :at="$call->receivedAt" /></h1>
            </div>
            <div class="col-auto">
                <span class="badge {{ IntegrationWords::stateBadge($call->state) }}" data-testid="callState">{{ IntegrationWords::incomingState($call->state) }}</span>
            </div>
        </div>
    </div>

    <x-admin.feedback :refusal="$refusal" :notice="$notice" />

    <div class="row row-cards">
        <div class="col-12 col-lg-5">
            <section class="card" aria-labelledby="processingTitle">
                <div class="card-header"><h2 class="card-title" id="processingTitle">Its processing</h2></div>
                <div class="card-body">
                    <dl class="row mb-0">
                        <dt class="col-sm-5">Provider</dt>
                        <dd class="col-sm-7"><a href="{{ route('admin.providers.show', ['providerId' => $call->providerId]) }}"><code>{{ $call->providerId }}</code></a></dd>
                        <dt class="col-sm-5">Tries</dt>
                        <dd class="col-sm-7">{{ $call->attempts }}</dd>
                        <dt class="col-sm-5">Last error</dt>
                        <dd class="col-sm-7" data-testid="lastError">{{ $call->lastError ?? 'None' }}</dd>
                    </dl>
                </div>
                @if ($mayReplay)
                    <div class="card-footer">
                        <form method="post" action="{{ route('admin.incomingWebhooks.replay', ['incomingWebhookId' => $call->id]) }}" data-testid="replayForm">
                            @csrf
                            <button type="submit" class="btn btn-primary">Process it again</button>
                        </form>
                    </div>
                @endif
            </section>
        </div>
        <div class="col-12 col-lg-7">
            <section class="card" aria-labelledby="messageTitle">
                <div class="card-header"><h2 class="card-title" id="messageTitle">The message as it arrived</h2></div>
                <div class="card-body">
                    <p class="text-secondary">It can hold a payer's address or a reference to a payment method.</p>
                    @if ($call->body === null)
                        <p class="mb-0">The API did not send the message.</p>
                    @else
                        <pre class="mb-0" tabindex="0" data-testid="message">{{ $call->body }}</pre>
                    @endif
                </div>
            </section>
        </div>
    </div>
</x-layouts.admin>
