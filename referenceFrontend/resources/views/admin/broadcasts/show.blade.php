{{--
    One broadcast, a page that is its form while it is a draft, with its acts in More and the sections Preview
    and Results (MSG-4, MSG-5, MSG-7, MSG-8, ADM-1). $steps is the way back and the stepping, $editable
    whether it is a draft with a form, $saveWhyOff why Save is drawn disabled, $etag its version tag, $drawn the
    fields as drawn, so a form sent unchanged sends nothing, $fieldsOpen whether the fields are open, $testKeys
    an idempotency key for each test send, $preview what Preview showed, and $kept the page it was opened from,
    which every address of the page keeps. A draft's acts are Preview, a test of each version, Send, which opens
    its window in a modal, and Delete; a scheduled or sending broadcast's one act is Cancel send; a sent or
    canceled one has none, and each is drawn disabled where the person may not make its call, or with the
    server's words where an announcement holds the broadcast. Preview redraws the head and the preview, every
    other act the head, the form and the results, and the page asks first where the form holds changes not
    saved. Results are drawn as they were when the page loaded.
--}}
@use('App\ApiClient\BroadcastStatus')
@use('App\ApiClient\WordingVersion')
@use('App\Http\Controllers\Admin\Broadcasts\BroadcastWords')
@use('App\Http\Controllers\Admin\Broadcasts\CancelBroadcastSend')
@use('App\Http\Controllers\Admin\Broadcasts\ChangeBroadcast')
@use('App\Http\Controllers\Admin\Broadcasts\PreviewBroadcast')
@use('App\Http\Controllers\Admin\Broadcasts\RemoveBroadcast')
@use('App\Http\Controllers\Admin\Broadcasts\SendBroadcastTest')
@use('App\Http\Controllers\Admin\Broadcasts\ShowBroadcast')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Kit\NoPermission')
@php
    $form = ChangeBroadcast::FORM;
    $held = $broadcast->announcementId !== null;
    $heldWords = $held ? BroadcastWords::OF_ANNOUNCEMENT : NoPermission::WORDS;
    $tone = BroadcastWords::tone($broadcast->status);
    $draft = $status === BroadcastStatus::Draft;
    $cancellable = $status === BroadcastStatus::Scheduled || $status === BroadcastStatus::Sending;
    $started = BroadcastWords::started($broadcast);
    $waiting = array_sum(array_map(static fn (\App\ApiClient\BroadcastChannelResults $row): int => $row->waiting, $broadcast->results));
    $count = static fn (?int $figure): string => $figure === null ? '—' : \App\Support\Admin\SystemWords::number($figure);
    $sections = ['broadcastMessageSection' => 'Message', 'broadcastSendToSection' => 'Send to'];
    if ($preview !== null) {
        $sections['broadcastPreviewSection'] = 'Preview';
    }
    if ($started) {
        $sections['broadcastResultsSection'] = 'Results';
    }
    $whyOff = match (true) {
        $fieldsOpen => null,
        $held => BroadcastWords::OF_ANNOUNCEMENT,
        $status === BroadcastStatus::Scheduled => 'Its send is set. Cancel the send to change it.',
        $status === BroadcastStatus::Sending => 'It is being sent.',
        $saveWhyOff !== null => $saveWhyOff,
        default => null,
    };
    $versions = BroadcastWords::versions($broadcast->channels);
@endphp
<x-layouts.admin :title="$broadcast->name">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/pillsField.js?v={{ (int) filemtime(public_path('assets/pillsField.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$broadcast->name" :steps="$steps" part="broadcastHead" :tone="$tone" :form="$editable ? ShowBroadcast::FORM_ID : null" :save-why-off="$saveWhyOff" :sections="$sections"
                   :discard="route('admin.broadcasts.show', ['broadcastId' => $broadcast->id, ...$kept])" :redraw="ShowBroadcast::SAVE" :changed="$faults->form === $form">
        <x-slot:line>
            <x-status :tone="$tone" data-testid="status">{{ BroadcastWords::status($broadcast->status) }}</x-status>
            @if ($status === BroadcastStatus::Scheduled)
                <span data-testid="scheduledFor">Scheduled for <x-moment :at="$broadcast->sendAt" />.</span>
            @elseif ($status === BroadcastStatus::Sending)
                <span data-testid="sendingNow">Sending now. Reload the page to see the latest results.</span>
            @elseif ($status === BroadcastStatus::Sent)
                <span data-testid="sentAt">Sent. It finished <x-moment :at="$broadcast->finishedAt" />.</span>
            @elseif ($status === BroadcastStatus::Canceled)
                <span data-testid="canceledAt">The send was stopped <x-moment :at="$broadcast->canceledAt" />. Those not yet sent to were not sent to.</span>
            @endif
            @if ($held)
                <a href="{{ route('admin.announcements.show', ['announcementId' => $broadcast->announcementId]) }}" data-testid="broadcastAnnouncement">Open the announcement</a>
            @endif
        </x-slot:line>
        @if ($cancellable)
            <x-slot:act>
                <x-permitted-action operation="cancelBroadcastSend" :when="! $held" label="Cancel send" testid="cancelSend" :words="$heldWords" small>
                    @if ($status === BroadcastStatus::Scheduled)
                        <x-confirm-action id="cancelSend" testid="cancelSend" label="Cancel send" title="Cancel this send?" confirm="Cancel send" keep-label="Keep it" method="delete" small
                                          :target="\App\Http\Controllers\Admin\Broadcasts\ShowBroadcast::SEND" :action="route('admin.broadcasts.cancel', ['broadcastId' => $broadcast->id, ...$kept])" :etag="RecordTags::forForm(request(), CancelBroadcastSend::FORM, $broadcast->etag)">
                            <p class="mb-0">The broadcast goes back to a draft.</p>
                        </x-confirm-action>
                    @else
                        <x-confirm-action id="cancelSend" testid="cancelSend" label="Cancel send" title="Stop this send?" confirm="Stop the send" keep-label="Keep sending" method="delete" small
                                          :target="\App\Http\Controllers\Admin\Broadcasts\ShowBroadcast::SEND" :action="route('admin.broadcasts.cancel', ['broadcastId' => $broadcast->id, ...$kept])" :etag="RecordTags::forForm(request(), CancelBroadcastSend::FORM, $broadcast->etag)">
                            <p class="mb-0">Those not yet sent to are not sent to.</p>
                        </x-confirm-action>
                    @endif
                </x-permitted-action>
            </x-slot:act>
        @endif
        @if ($draft)
            <x-slot:actions>
                <x-dropdown.header data-testid="savedText">These use the saved text</x-dropdown.header>
                <x-permitted-action item operation="previewBroadcast" label="Preview" testid="previewBroadcast">
                    <form method="post" action="{{ route('admin.broadcasts.preview', ['broadcastId' => $broadcast->id, ...$kept]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Broadcasts\ShowBroadcast::PREVIEW }}">
                        @csrf
                        <x-dropdown.item testid="previewBroadcast" data-mh-shows-only>Preview</x-dropdown.item>
                    </form>
                </x-permitted-action>
                @forelse ($versions as $version)
                    @php($label = $version === WordingVersion::Long ? 'Send a test email' : 'Send a test text')
                    <x-permitted-action item operation="sendBroadcastTest" :label="$label" :testid="'sendTest-'.$version->value">
                        <form method="post" action="{{ route('admin.broadcasts.test', ['broadcastId' => $broadcast->id, ...$kept]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Broadcasts\ShowBroadcast::TEST }}">
                            @csrf
                            <input type="hidden" name="version" value="{{ $version->value }}">
                            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $testKeys[$version->value] }}">
                            <x-dropdown.item :testid="'sendTest-'.$version->value" title="Only you get it. It is marked as a test.">{{ $label }}</x-dropdown.item>
                        </form>
                    </x-permitted-action>
                @empty
                    <x-dropdown.header data-testid="noTest">Choose how it is sent before you send yourself a test.</x-dropdown.header>
                @endforelse
                <x-dropdown.divider />
                <x-dropdown.item :href="route('admin.broadcasts.send', ['broadcastId' => $broadcast->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\Broadcasts\ShowBroadcast::SEND" operation="sendBroadcast" :when="! $held" :words="$heldWords" testid="sendBroadcast">Send</x-dropdown.item>
                <x-permitted-action item operation="removeBroadcast" :when="! $held" label="Delete" testid="removeBroadcast" :words="$heldWords">
                    <x-confirm-action item id="removeBroadcast" testid="removeBroadcast" label="Delete" :title="'Delete '.$broadcast->name.'?'" confirm="Delete" method="delete" page
                                      :action="route('admin.broadcasts.remove', ['broadcastId' => $broadcast->id, ...$kept])" :etag="RecordTags::forForm(request(), RemoveBroadcast::FORM, $broadcast->etag)">
                        <p class="mb-0">It is removed for good. A broadcast with a test on record is kept.</p>
                    </x-confirm-action>
                </x-permitted-action>
            </x-slot:actions>
        @endif
    </x-record-head>
    <div class="mh-record">
        @include('admin.shared.formRefusal', ['form' => PreviewBroadcast::FORM, 'asNotice' => true])
        @foreach (WordingVersion::cases() as $version)
            @include('admin.shared.formRefusal', ['form' => SendBroadcastTest::formOf($version), 'asNotice' => true])
        @endforeach
        @include('admin.shared.formRefusal', ['form' => RemoveBroadcast::FORM, 'asNotice' => true])
        @include('admin.shared.formRefusal', ['form' => CancelBroadcastSend::FORM, 'asNotice' => true])
        <div id="broadcastDetails" data-mh-part>
            <form id="{{ ShowBroadcast::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.broadcasts.change', ['broadcastId' => $broadcast->id, ...$kept]) }}"
                  data-mh-target="{{ \App\Http\Controllers\Admin\Broadcasts\ShowBroadcast::SAVE }}" data-testid="broadcastForm">
                @csrf
                @method('PATCH')
                <x-record-tag :etag="$etag" />
                <input type="hidden" name="{{ ChangeBroadcast::DRAWN }}" value="{{ $drawn }}">
                @if ($faults->refusalFor($form) !== null)
                    <div class="mh-record__refusal" data-testid="broadcastRefused"><x-refusal :refusal="$faults->refusalFor($form)" /></div>
                @endif
                @if ($whyOff !== null)
                    <div class="form-hint mb-3" data-testid="broadcastFieldsOff">{{ $whyOff }}</div>
                @endif
                <fieldset @disabled(! $fieldsOpen) class="mh-record__fields" data-testid="broadcastFields">
                    @include('admin.broadcasts.fields', ['form' => $form, 'started' => $started])
                </fieldset>
            </form>
        </div>

        <div id="broadcastPreview" data-mh-part>
            @if ($preview !== null)
                <x-record-section id="broadcastPreviewSection" title="Preview" card testid="preview" data-mh-reveal>
                    <p class="text-secondary">As it will arrive, from the saved text. Nothing was sent.</p>
                    @forelse ($preview as $message)
                        <section class="mb-3" data-testid="previewMessage">
                            <h3 class="h4 mb-1">{{ BroadcastWords::channel($message['channel']) }}</h3>
                            <p class="text-secondary mb-2" data-testid="previewGoesTo">Goes to {{ \App\Support\Admin\SystemWords::number($message['recipients']) }} now</p>
                            @if ($message['subject'] !== null)
                                <p class="mb-1"><strong>{{ $message['subject'] }}</strong></p>
                            @endif
                            @if ($message['body'] !== null)
                                <pre class="mb-0" tabindex="0">{{ $message['body'] }}</pre>
                            @else
                                <p class="text-secondary mb-0">Its text is not written yet.</p>
                            @endif
                        </section>
                    @empty
                        <p class="mb-0">It goes by no channel yet.</p>
                    @endforelse
                </x-record-section>
            @endif
        </div>

        <div id="broadcastResults" data-mh-part data-testid="resultsPart">
            @if ($started)
                <x-record-section id="broadcastResultsSection" title="Results" card testid="results">
                    @if ($waiting > 0)
                        <p data-testid="waiting">Waiting: {{ \App\Support\Admin\SystemWords::number($waiting) }}</p>
                    @endif
                    <x-table label="Results" :headings="['Channel', 'Recipients', 'Sent', 'Delivered', 'Bounced', 'Complaints', 'Unsubscribed', 'Failed']">
                        @foreach ($broadcast->results as $row)
                            <tr data-testid="resultRow">
                                <td>{{ BroadcastWords::channel($row->channel) }}</td>
                                <td>{{ $count($row->recipients) }}</td>
                                <td>{{ $count($row->sent) }}</td>
                                <td>{{ $count($row->delivered) }}</td>
                                <td>{{ $count($row->bounced) }}</td>
                                <td>{{ $count($row->complained) }}</td>
                                <td>{{ $count($row->unsubscribed) }}</td>
                                <td>{{ $count($row->failed) }}</td>
                            </tr>
                        @endforeach
                    </x-table>
                    @if (($broadcast->destinations ?? []) !== [])
                        <h3 class="h4 mt-3">Chat channels</h3>
                        <ul class="list-unstyled mb-0" data-testid="resultPlaces">
                            @foreach ($broadcast->destinations ?? [] as $destination)
                                <li data-testid="resultPlace">{{ $destination->name ?? $destination->destination }} <x-status :tone="BroadcastWords::destinationTone($destination->state)">{{ BroadcastWords::destinationState($destination->state) }}</x-status></li>
                            @endforeach
                        </ul>
                    @endif
                </x-record-section>
            @endif
        </div>
    </div>
</x-layouts.admin>
