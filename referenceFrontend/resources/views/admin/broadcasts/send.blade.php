{{--
    The window that sends a broadcast (App\Http\Controllers\Admin\Broadcasts\ShowSendBroadcast, MSG-4, MSG-5, MSG-7,
    API-10), read fresh each time it opens. It names the broadcast's subject, its mailing lists and its
    channels, so the admin sees which broadcast this is and whom it goes to. Then it says how many each channel reaches now ($reach, from
    the server's counts alone, BroadcastWords::reach()), or that they could not be counted; no total is drawn,
    since one person may be counted on two channels and a chat channel's count is of channels. Then When:
    Now or At a set time, with the date and time in the organization's time, as the session form takes a
    start. The press is Send now (the window's Save) or Schedule, as When is chosen; only the one that fits
    stands (<x-fits>), and the server takes only the one When asks for. A
    refusal is drawn at the top in the server's words, the field it names marked. It sends the saved text, and
    says so. It is a form's own page (<x-modal-page>): Send in More on the broadcast's page opens it in a modal,
    whose save redraws the page's head, fields and results; its addresses keep the place the broadcast's page was
    opened from ($kept), which it also carries among its fields; where the send asks the person to confirm it is them, the one dialog takes over and its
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
    $whenChosen = $when === SendBroadcast::LATER ? SendBroadcast::LATER : SendBroadcast::NOW;
    $status = $broadcast->status instanceof BroadcastStatus ? $broadcast->status : BroadcastStatus::tryFrom($broadcast->status);
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page operation="sendBroadcast" :title="$title" id="sendBroadcast" testid="sendForm" save="Send now" save-shown-when="when:now" :save-current="$whenChosen" method="put"
                  :back="route('admin.broadcasts.show', ['broadcastId' => $broadcast->id, ...$kept])" :action="route('admin.broadcasts.order', ['broadcastId' => $broadcast->id, ...$kept])"
                  :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Broadcasts\SendBroadcast::FORM, $broadcast->etag)">
        <x-slot:line>Nothing is sent until you press Send now or Schedule. It sends the saved text.</x-slot:line>
        @foreach ($kept as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <dl class="row mb-3" data-testid="sendFacts">
            <dt class="col-4">Subject</dt>
            <dd class="col-8" data-testid="sendSubject">{{ $broadcast->longVersion?->subject ?? '—' }}</dd>
            <dt class="col-4">Mailing lists</dt>
            <dd class="col-8" data-testid="sendLists">{{ ($broadcast->lists ?? []) === [] ? 'None' : implode(', ', array_map(static fn (\App\ApiClient\Reference $list): string => $list->name, $broadcast->lists ?? [])) }}</dd>
            <dt class="col-4">Send by</dt>
            <dd class="col-8" data-testid="sendChannels">{{ \App\Http\Controllers\Admin\Broadcasts\BroadcastWords::channels($broadcast->channels) }}</dd>
        </dl>
        <p class="fs-3 mb-2" data-testid="reach">{{ $reach }}</p>
        <p class="text-secondary" data-testid="reachAgain">Who it goes to is worked out again when the send starts.</p>
        @if ($status !== BroadcastStatus::Draft && $status !== BroadcastStatus::Scheduled)
            <p class="text-secondary" data-testid="alreadyStarted">Its send has started, so it cannot be sent again.</p>
        @endif
        <x-choices class="mb-3" name="when" id="broadcastWhen" label="When" :choices="[SendBroadcast::NOW => 'Now', SendBroadcast::LATER => 'At a set time']" :value="$whenChosen" :error="$whenFault" testid="when" stacked :hide-label="false" />
        <x-fits when="when:later" :current="$whenChosen">
            <x-field :form="$form" :faults="$faults" field="sendAt" label="Date and time" type="datetime-local" width="medium" hint="In the organization's time." testid="sendAt" />
        </x-fits>
        <p class="text-secondary mb-0">You may be asked to confirm it is you.</p>
        <x-slot:actions>
            <x-button variant="primary" name="press" :value="SendBroadcast::LATER" testid="schedule" shown-when="when:later" :current="$whenChosen">Schedule</x-button>
        </x-slot:actions>
    </x-modal-page>
</x-layouts.admin>
