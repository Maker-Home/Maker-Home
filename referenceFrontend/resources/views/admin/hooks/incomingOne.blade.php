{{--
    One stored incoming webhook (App\Http\Controllers\Admin\Hooks\ShowIncomingWebhook, OPS-13, INT-9, ADM-1), a
    record's page with no field of its own under its head (<x-record-head>, the part #incomingHead), which stays
    in view: the way back and stepping ($steps), "Message received", and in the head's line where it stands, in
    its tone, and when it was received. It has no Save. Where Save would stand, where something of the message
    is kept, Retry processes it again with its idempotency key; where the API says it can be given up now, More
    holds Give it up, behind an "are you sure" that says what that throws away. Where neither applies the head
    draws no act and no More. Each is drawn disabled, with the kit's sentence, for a person who may not make its
    call, and keeps where the page was opened from ($kept). Retry and Give it up redraw the head, the processing
    and the message in place (ShowIncomingWebhook::PARTS).

    Two sections, which the head links to: What was done with it (#incomingProcessing), and The message as it
    arrived (#incomingMessage), as plain text, or why nothing of it is kept; each is a part of the page.
--}}
@inject('keys', 'App\Support\Admin\IdempotencyKeys')
@use('App\Http\Controllers\Admin\Hooks\ReplayIncomingWebhook')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\IntegrationWords')
@php
    $tone = IntegrationWords::stateTone($call->state);
@endphp
<x-layouts.admin title="Message received">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head title="Message received" :steps="$steps" part="incomingHead" :tone="$tone"
                   :sections="['incomingProcessing' => 'What was done with it', 'incomingMessage' => 'The message as it arrived']">
        <x-slot:line>
            <x-status :tone="$tone" data-testid="callState">{{ IntegrationWords::incomingState($call->state) }}</x-status>
            <span class="ms-1">Received <x-moment :at="$call->receivedAt" /></span>
        </x-slot:line>
        @if ($call->body !== null)
            <x-slot:act>
                <x-permitted-action operation="replayIncomingWebhook" label="Retry" testid="replayForm" small>
                    <form method="post" action="{{ route('admin.incomingWebhooks.replay', ['incomingWebhookId' => $call->id, ...$kept]) }}" class="d-inline" data-mh-target="{{ \App\Http\Controllers\Admin\Hooks\ShowIncomingWebhook::PARTS }}" data-testid="replayForm">
                        @csrf
                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $keys->forForm(request(), ReplayIncomingWebhook::FORM) }}">
                        <x-button small variant="primary">Retry</x-button>
                    </form>
                </x-permitted-action>
            </x-slot:act>
        @endif
        @if ($call->mayBeGivenUp)
            <x-slot:actions>
                <x-permitted-action item operation="refuseIncomingWebhook" label="Give it up" testid="refuseForm">
                    <x-confirm-action item id="giveUp" testid="refuseForm" label="Give it up" title="Give up this message?" confirm="Give it up" :action="route('admin.incomingWebhooks.refuse', ['incomingWebhookId' => $call->id, ...$kept])" :target="\App\Http\Controllers\Admin\Hooks\ShowIncomingWebhook::PARTS">
                        @if ($call->proven && $call->body !== null)
                            <p>The message is marked rejected and nothing is done with it. You can still retry it from this page.</p>
                        @else
                            <p data-testid="refuseClears">The message is marked rejected and nothing is done with it. What was kept of it is deleted, because nobody has shown it came from its sender, or it cannot be read. It cannot be retried.</p>
                        @endif
                        <p class="mb-0">Later messages about the same record are waiting behind this one. They are processed once you give it up.</p>
                    </x-confirm-action>
                </x-permitted-action>
            </x-slot:actions>
        @endif
    </x-record-head>
    @include('admin.shared.formRefusal', ['form' => ReplayIncomingWebhook::FORM, 'asNotice' => true])
    <div class="mh-record">
        <x-record-section id="incomingProcessing" title="What was done with it" card testid="sectionProcessing" data-mh-part>
            <dl class="row mb-0">
                <dt class="col-5">Plugin</dt>
                <dd class="col-7"><a href="{{ route('admin.plugins.show', ['pluginId' => $call->pluginId]) }}"><code>{{ $call->pluginId }}</code></a></dd>
                <dt class="col-5">Attempts</dt>
                <dd class="col-7">{{ $call->attempts }}</dd>
                <dt class="col-5">Last error</dt>
                <dd class="col-7 mb-0" data-testid="lastError">{{ $call->lastError ?? 'None' }}</dd>
            </dl>
        </x-record-section>
        <x-record-section id="incomingMessage" title="The message as it arrived" card testid="sectionMessage" data-mh-part>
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
        </x-record-section>
    </div>
</x-layouts.admin>
