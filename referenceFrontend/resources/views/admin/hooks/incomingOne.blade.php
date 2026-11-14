{{--
    One stored incoming webhook (App\Http\Controllers\Admin\Hooks\ShowIncomingWebhook): the message as it
    arrived, as plain text, and a replay for a person who may replay, with its idempotency key; for a call that failed, the same
    person may also give it up, behind a confirm that says what that throws away.
--}}
@inject('keys', 'App\Support\Admin\IdempotencyKeys')
@php
    use App\ApiClient\IncomingWebhookState;
    use App\Support\Admin\IntegrationWords;
@endphp
<x-layouts.admin title="Incoming webhook">
    <div class="page-header d-print-none">
        <div class="row align-items-center g-2">
            <div class="col">
                <div class="page-pretitle"><a href="{{ route('admin.incomingWebhooks') }}">Incoming webhooks</a></div>
                <h1 class="page-title">A call received <x-moment :at="$call->receivedAt" /></h1>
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
                        <dt class="col-sm-5">Plugin</dt>
                        <dd class="col-sm-7"><a href="{{ route('admin.plugins.show', ['pluginId' => $call->pluginId]) }}"><code>{{ $call->pluginId }}</code></a></dd>
                        <dt class="col-sm-5">Tries</dt>
                        <dd class="col-sm-7">{{ $call->attempts }}</dd>
                        <dt class="col-sm-5">Last error</dt>
                        <dd class="col-sm-7" data-testid="lastError">{{ $call->lastError ?? 'None' }}</dd>
                    </dl>
                </div>
                @if ($mayReplay)
                    <div class="card-footer">
                        <div class="btn-list">
                            <form method="post" action="{{ route('admin.incomingWebhooks.replay', ['incomingWebhookId' => $call->id]) }}" data-testid="replayForm">
                                @csrf
                                <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $keys->forForm(request(), \App\Http\Controllers\Admin\Hooks\ReplayIncomingWebhook::FORM) }}">
                                <button type="submit" class="btn btn-primary">Process it again</button>
                            </form>
                            @if ($call->state === IncomingWebhookState::Failed)
                                <button type="button" class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#refuseModal">Give it up</button>
                            @endif
                        </div>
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

    @if ($mayReplay && $call->state === IncomingWebhookState::Failed)
        <div class="modal modal-blur fade" id="refuseModal" tabindex="-1" aria-labelledby="refuseModalTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered" role="document">
                <form class="modal-content" method="post" action="{{ route('admin.incomingWebhooks.refuse', ['incomingWebhookId' => $call->id]) }}" data-testid="refuseForm">
                    @csrf
                    <div class="modal-header">
                        <h2 class="modal-title h3" id="refuseModalTitle">Give up this call?</h2>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p>It is marked refused and is not processed: what it told this system is thrown away, unless it is processed again from this page.</p>
                        <p class="mb-0">The later calls about its record, which wait behind it now, go on without it.</p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Keep it</button>
                        <button type="submit" class="btn btn-danger">Give it up</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</x-layouts.admin>
