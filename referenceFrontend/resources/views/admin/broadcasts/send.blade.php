{{--
    The window that sends a broadcast (App\Http\Controllers\Admin\Broadcasts\ShowSendBroadcast, MSG-4, MSG-5, MSG-7,
    API-10), read fresh each time it opens. It names the broadcast's subject, its mailing lists and its
    channels, so the admin sees which broadcast this is and whom it goes to. Then it says how many each channel reaches now ($reach, from
    the server's counts alone, BroadcastWords::reach()), or that they could not be counted; no total is drawn,
    since one person may be counted on two channels and a chat channel's count is of channels. Then When:
    Now or At a set time, with the date and time in the organization's time, as the event form takes a
    start. The press is Send now (the window's Save) or Schedule, as When is chosen; formFits.js shows the
    one that fits, and with script off both are drawn and the server takes only the one When asks for. A
    refusal is drawn at the top in the server's words, the field it names marked. It is a form's own page
    (<x-modal-page>): the broadcast's page opens it in a modal, whose save redraws the page's status, actions
    and results; where the send asks the person to confirm it is them, the one dialog takes over and its
    answer sends this form again.
--}}
@use('App\ApiClient\BroadcastStatus')
@use('App\Http\Controllers\Admin\Broadcasts\SendBroadcast')
@php
    $form = SendBroadcast::FORM;
    $title = 'Send '.$broadcast->name;
    $typed = $faults->form === $form;
    $when = $typed ? (string) old('when', SendBroadcast::NOW) : SendBroadcast::NOW;
    $whenFault = $faults->fieldFor($form, 'when');
    $status = $broadcast->status instanceof BroadcastStatus ? $broadcast->status : BroadcastStatus::tryFrom($broadcast->status);
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="$title" id="sendBroadcast" testid="sendForm" save="Send now" save-shown-when="when:now" method="put"
                  :back="route('admin.broadcasts.show', ['broadcastId' => $broadcast->id])" :action="route('admin.broadcasts.order', ['broadcastId' => $broadcast->id])"
                  :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Broadcasts\SendBroadcast::FORM, $broadcast->etag)">
        <x-slot:line>Nothing is sent until you press Send now or Schedule.</x-slot:line>
        <dl class="row mb-3" data-testid="sendFacts">
            <dt class="col-4">Subject</dt>
            <dd class="col-8" data-testid="sendSubject">{{ $broadcast->longVersion?->subject ?? '—' }}</dd>
            <dt class="col-4">Mailing lists</dt>
            <dd class="col-8" data-testid="sendLists">{{ ($broadcast->lists ?? []) === [] ? 'None' : implode(', ', array_map(static fn (\App\ApiClient\MailingListSummary $list): string => $list->name, $broadcast->lists ?? [])) }}</dd>
            <dt class="col-4">Send by</dt>
            <dd class="col-8" data-testid="sendChannels">{{ \App\Http\Controllers\Admin\Broadcasts\BroadcastWords::channels($broadcast->channels) }}</dd>
        </dl>
        <p class="fs-3 mb-2" data-testid="reach">{{ $reach }}</p>
        <p class="text-secondary" data-testid="reachAgain">Who it goes to is worked out again when the send starts.</p>
        @if ($status !== BroadcastStatus::Draft && $status !== BroadcastStatus::Scheduled)
            <p class="text-secondary" data-testid="alreadyStarted">Its send has started, so it cannot be sent again.</p>
        @endif
        <fieldset class="mb-3">
            <legend class="form-label">When</legend>
            <label class="form-check">
                <input class="form-check-input" type="radio" name="when" value="{{ SendBroadcast::NOW }}" @checked($when !== SendBroadcast::LATER) data-testid="whenNow">
                <span class="form-check-label">Now</span>
            </label>
            <label class="form-check">
                <input class="form-check-input" type="radio" name="when" value="{{ SendBroadcast::LATER }}" @checked($when === SendBroadcast::LATER) data-testid="whenLater">
                <span class="form-check-label">At a set time</span>
            </label>
            @if ($whenFault !== null)
                <div class="invalid-feedback d-block">{{ $whenFault }}</div>
            @endif
        </fieldset>
        <div data-mh-shown-when="when:later">
            @include('admin.shared.field', ['form' => $form, 'field' => 'sendAt', 'name' => 'sendAt', 'label' => 'Date and time', 'type' => 'datetime-local', 'testid' => 'sendAt',
                'hint' => 'In the organization\'s time.'])
        </div>
        <p class="text-secondary mb-0">You may be asked to confirm it is you.</p>
        <x-slot:actions>
            <button type="submit" class="btn btn-primary" name="press" value="{{ SendBroadcast::LATER }}" data-mh-shown-when="when:later" data-testid="schedule">Schedule</button>
        </x-slot:actions>
    </x-modal-page>
</x-layouts.admin>
