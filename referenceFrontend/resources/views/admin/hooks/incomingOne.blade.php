{{--
    One stored incoming webhook (App\Http\Controllers\Admin\Hooks\ShowIncomingWebhook). Its actions lead,
    in the page's header, for a person who may replay: processing it again, with its idempotency key, where
    something of the message is kept, and, where the API says it can be given up now, giving it up behind
    an "are you sure" that says what that throws away. Beside the main column how its processing stands;
    in the main column the message as it arrived, as plain text, or why nothing of it is kept.
--}}
@inject('keys', 'App\Support\Admin\IdempotencyKeys')
@php
    use App\Support\Admin\IntegrationWords;
@endphp
<x-layouts.admin title="Incoming webhook">
    <x-page-header :back="route('admin.incomingWebhooks')" back-label="Incoming webhooks" title="Message received">
        <span class="badge {{ IntegrationWords::stateBadge($call->state) }}" data-testid="callState">{{ IntegrationWords::incomingState($call->state) }}</span>
        <span class="ms-1">Received <x-moment :at="$call->receivedAt" /></span>
        @if ($mayReplay)
            <x-slot:actions>
                @if ($call->body !== null)
                    <form method="post" action="{{ route('admin.incomingWebhooks.replay', ['incomingWebhookId' => $call->id]) }}" data-testid="replayForm">
                        @csrf
                        <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $keys->forForm(request(), \App\Http\Controllers\Admin\Hooks\ReplayIncomingWebhook::FORM) }}">
                        <button type="submit" class="btn btn-primary">Process it again</button>
                    </form>
                @endif
                @if ($call->mayBeGivenUp)
                    <x-confirm-action id="giveUp" testid="refuseForm" label="Give it up" title="Give up this message?" confirm="Give it up" :action="route('admin.incomingWebhooks.refuse', ['incomingWebhookId' => $call->id])">
                        @if ($call->proven && $call->body !== null)
                            <p>The message is marked rejected and nothing is done with it. You can still process it again from this page.</p>
                        @else
                            <p data-testid="refuseClears">The message is marked rejected and nothing is done with it. What was kept of it is deleted, because nobody has shown it came from its sender, or it cannot be read. It cannot be processed again.</p>
                        @endif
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
            @if ($call->body !== null)
                <p class="text-secondary">It can hold a payer's address or a reference to a payment method.</p>
                <pre class="mb-0" tabindex="0" data-testid="message">{{ $call->body }}</pre>
            @elseif ($call->keptUnreadable === true)
                <p class="mb-0" data-testid="messageNotKept">The kept message cannot be read with the keys the server holds now. It cannot be processed again until that key is put back. You can give it up.</p>
            @elseif ($call->bodyClearedAt !== null)
                <p class="mb-0" data-testid="messageNotKept">The kept message was deleted <x-moment :at="$call->bodyClearedAt" />, once it was dealt with, so it cannot be processed again.</p>
            @else
                <p class="mb-0" data-testid="messageNotKept">Nothing of this message is kept, because it was rejected. It cannot be processed again.</p>
            @endif
        </x-card>
    </x-split>
</x-layouts.admin>
