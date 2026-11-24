{{--
    One stored incoming webhook (App\Http\Controllers\Admin\Hooks\ShowIncomingWebhook). Its actions lead,
    in the page's header: processing it again, with its idempotency key, where something of the message is
    kept, and, where the API says it can be given up now, giving it up behind an "are you sure" that says
    what that throws away. Each is drawn disabled, with the kit's sentence, for a person who may not make
    its call. Beside the main column how its processing stands;
    in the main column the message as it arrived, as plain text, or why nothing of it is kept. Retry and
    Give it up redraw the head, the processing and the message in place (ShowIncomingWebhook::PARTS).
--}}
@inject('keys', 'App\Support\Admin\IdempotencyKeys')
@php
    use App\Support\Admin\IntegrationWords;
@endphp
<x-layouts.admin title="Incoming webhook">
    <div id="incomingHead" data-mh-part>
        <x-page-header :back="route('admin.incomingWebhooks')" back-label="Incoming webhooks" title="Message received">
            <span class="badge {{ IntegrationWords::stateBadge($call->state) }}" data-testid="callState">{{ IntegrationWords::incomingState($call->state) }}</span>
            <span class="ms-1">Received <x-moment :at="$call->receivedAt" /></span>
            <x-slot:actions>
                @if ($call->body !== null)
                    <x-permitted-action operation="replayIncomingWebhook" label="Retry" testid="replayForm">
                        <form method="post" action="{{ route('admin.incomingWebhooks.replay', ['incomingWebhookId' => $call->id]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Hooks\ShowIncomingWebhook::PARTS }}" data-testid="replayForm">
                            @csrf
                            <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $keys->forForm(request(), \App\Http\Controllers\Admin\Hooks\ReplayIncomingWebhook::FORM) }}">
                            <button type="submit" class="btn btn-primary">Retry</button>
                        </form>
                    </x-permitted-action>
                @endif
                @if ($call->mayBeGivenUp)
                    <x-permitted-action operation="refuseIncomingWebhook" label="Give it up" testid="refuseForm">
                        <x-confirm-action id="giveUp" testid="refuseForm" label="Give it up" title="Give up this message?" confirm="Give it up" :action="route('admin.incomingWebhooks.refuse', ['incomingWebhookId' => $call->id])" :target="\App\Http\Controllers\Admin\Hooks\ShowIncomingWebhook::PARTS">
                            @if ($call->proven && $call->body !== null)
                                <p>The message is marked rejected and nothing is done with it. You can still retry it from this page.</p>
                            @else
                                <p data-testid="refuseClears">The message is marked rejected and nothing is done with it. What was kept of it is deleted, because nobody has shown it came from its sender, or it cannot be read. It cannot be retried.</p>
                            @endif
                            <p class="mb-0">Later messages about the same record are waiting behind this one. They are processed once you give it up.</p>
                        </x-confirm-action>
                    </x-permitted-action>
                @endif
            </x-slot:actions>
        </x-page-header>
    </div>

    <x-admin.feedback :refusal="$refusal" :notice="$notice" />

    <x-split>
        <x-slot:side>
            <x-card title="What was done with it" id="processingTitle" part="incomingProcessing">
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
        <x-card title="The message as it arrived" id="messageTitle" part="incomingMessage">
            @if ($call->body !== null)
                <p class="text-secondary">It can hold a payer's address or a reference to a payment method.</p>
                <pre class="mb-0" tabindex="0" data-testid="message">{{ $call->body }}</pre>
            @elseif ($call->keptUnreadable === true)
                <p class="mb-0" data-testid="messageNotKept">The kept message cannot be read with the keys the server holds now. It cannot be retried until that key is put back. You can give it up.</p>
            @elseif ($call->bodyClearedAt !== null)
                <p class="mb-0" data-testid="messageNotKept">The kept message was deleted <x-moment :at="$call->bodyClearedAt" />, once it was resolved, so it cannot be retried.</p>
            @else
                <p class="mb-0" data-testid="messageNotKept">Nothing of this message is kept, because it was rejected. It cannot be retried.</p>
            @endif
        </x-card>
    </x-split>
</x-layouts.admin>
