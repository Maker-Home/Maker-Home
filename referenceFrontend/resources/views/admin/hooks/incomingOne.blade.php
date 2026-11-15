{{--
    One stored incoming webhook (App\Http\Controllers\Admin\Hooks\ShowIncomingWebhook). Its actions lead,
    in the page's header, for a person who may replay: processing it again, with its idempotency key, and,
    for one that failed, giving it up behind an "are you sure" that says what that throws away. Beside
    the main column how its processing stands; in the main column the message as it arrived, as plain
    text.
--}}
@inject('keys', 'App\Support\Admin\IdempotencyKeys')
@php
    use App\ApiClient\IncomingWebhookState;
    use App\Support\Admin\IntegrationWords;
@endphp
<x-layouts.admin title="Incoming webhook">
    <x-page-header :back="route('admin.incomingWebhooks')" back-label="Incoming webhooks" title="Message received">
        <span class="badge {{ IntegrationWords::stateBadge($call->state) }}" data-testid="callState">{{ IntegrationWords::incomingState($call->state) }}</span>
        <span class="ms-1">Received <x-moment :at="$call->receivedAt" /></span>
        @if ($mayReplay)
            <x-slot:actions>
                <form method="post" action="{{ route('admin.incomingWebhooks.replay', ['incomingWebhookId' => $call->id]) }}" data-testid="replayForm">
                    @csrf
                    <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $keys->forForm(request(), \App\Http\Controllers\Admin\Hooks\ReplayIncomingWebhook::FORM) }}">
                    <button type="submit" class="btn btn-primary">Process it again</button>
                </form>
                @if ($call->state === IncomingWebhookState::Failed)
                    <x-confirm-action id="giveUp" testid="refuseForm" label="Give it up" title="Give up this message?" confirm="Give it up" :action="route('admin.incomingWebhooks.refuse', ['incomingWebhookId' => $call->id])">
                        <p>The message is marked rejected and nothing is done with it. You can still process it again from this page.</p>
                        <p class="mb-0">Later messages about the same record are waiting behind this one. They are processed once you give it up.</p>
                    </x-confirm-action>
                @endif
            </x-slot:actions>
        @endif
    </x-page-header>

    <x-admin.feedback :refusal="$refusal" :notice="$notice" />

    <x-split>
        <x-slot:side>
            <x-card title="What was done with it" id="processingTitle">
                <dl class="mb-0">
                    <dt>Plugin</dt>
                    <dd><a href="{{ route('admin.plugins.show', ['pluginId' => $call->pluginId]) }}"><code>{{ $call->pluginId }}</code></a></dd>
                    <dt>Attempts</dt>
                    <dd>{{ $call->attempts }}</dd>
                    <dt>Last error</dt>
                    <dd class="mb-0" data-testid="lastError">{{ $call->lastError ?? 'None' }}</dd>
                </dl>
            </x-card>
        </x-slot:side>
        <x-card title="The message as it arrived" id="messageTitle">
            <p class="text-secondary">It can hold a payer's address or a reference to a payment method.</p>
            @if ($call->body === null)
                <p class="mb-0">Nothing of this message is kept. It was rejected, or it was cleared with age.</p>
            @else
                <pre class="mb-0" tabindex="0" data-testid="message">{{ $call->body }}</pre>
            @endif
        </x-card>
    </x-split>
</x-layouts.admin>
