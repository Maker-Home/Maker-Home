{{--
    One broadcast (App\Http\Controllers\Admin\Broadcasts\ShowBroadcast, MSG-4, MSG-5, MSG-7, MSG-8). The head names it
    with its status. The main column shows the message as written, each field as plain text; the preview
    under it once Preview was pressed (PreviewBroadcast::shown(), $preview), each channel's message as it will
    arrive with how many it goes to now; and the results once the send started, a row for each channel.
    The side column shows whom it is sent to (the lists, each a link to its page, the channels it goes by
    and the chat channels, each with where its post stands), then the actions of its status: a draft's Edit, Preview, a test of each version
    its channels carry (BroadcastWords::versions()), Send and Delete; a scheduled broadcast's time and Cancel send;
    a sending one's Cancel send. Each is drawn disabled where the person may not make the call it makes
    (changeBroadcast, previewBroadcast, sendBroadcastTest, sendBroadcast, removeBroadcast, cancelBroadcastSend). A broadcast
    an announcement holds ($held) draws Edit, Send, Cancel send and Delete disabled with the server's words
    for them (BroadcastWords::OF_ANNOUNCEMENT), and its actions open with a link to the announcement.

    Each press acts in place, naming the parts its answer redraws (ShowBroadcast's constants), and each refusal
    stands beside its press inside the actions. Send opens its window in a modal (admin.broadcasts.send); Edit
    its form (admin.broadcasts.form). Delete is a page of its own, since it goes on to the list. While the broadcast
    is sending, the results read themselves again every ShowBroadcast::READ_AGAIN_SECONDS seconds, with the
    head and the actions, and stop once they read sent or canceled.
--}}
@use('App\ApiClient\BroadcastStatus')
@use('App\ApiClient\WordingVersion')
@use('App\Http\Controllers\Admin\Broadcasts\BroadcastWords')
@use('App\Http\Controllers\Admin\Broadcasts\CancelBroadcastSend')
@use('App\Http\Controllers\Admin\Broadcasts\PreviewBroadcast')
@use('App\Http\Controllers\Admin\Broadcasts\RemoveBroadcast')
@use('App\Http\Controllers\Admin\Broadcasts\SendBroadcastTest')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Kit\NoPermission')
@php
    $held = $broadcast->announcementId !== null;
    $heldWords = $held ? BroadcastWords::OF_ANNOUNCEMENT : NoPermission::WORDS;
    $status = $broadcast->status instanceof BroadcastStatus ? $broadcast->status : BroadcastStatus::tryFrom($broadcast->status);
    $started = BroadcastWords::started($broadcast);
    $sending = $status === BroadcastStatus::Sending;
    $waiting = array_sum(array_map(static fn (\App\ApiClient\BroadcastChannelResults $row): int => $row->waiting, $broadcast->results));
    $count = static fn (?int $figure): string => $figure === null ? '—' : number_format($figure);
@endphp
<x-layouts.admin :title="$broadcast->name">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <div id="broadcastHead" data-mh-part>
        <x-page-header :title="$broadcast->name" :back="route('admin.broadcasts.index')" back-label="Broadcasts">
            <span class="{{ BroadcastWords::badge($broadcast->status) }}" data-testid="status">{{ BroadcastWords::status($broadcast->status) }}</span>
        </x-page-header>
    </div>
    @include('admin.shared.done')
    <x-split>
        <x-slot:side>
            <x-card title="Send to" id="sendToTitle" part="broadcastSendTo" testid="sendTo">
                <dl class="row mb-0">
                    <dt class="col-5">Mailing lists</dt>
                    <dd class="col-7" data-testid="sendToLists">
                        @forelse ($broadcast->lists ?? [] as $list)
                            <a href="{{ url('/admin/mailingLists/'.$list->id) }}" class="d-block" data-testid="sendToList">{{ $list->name }}</a>
                        @empty
                            <span class="text-secondary">None yet</span>
                        @endforelse
                    </dd>
                    <dt class="col-5">Send by</dt>
                    <dd class="col-7" data-testid="sendBy">{{ BroadcastWords::channels($broadcast->channels) }}</dd>
                    @if (($broadcast->sharedPlaces ?? []) !== [])
                        <dt class="col-5">Chat channels</dt>
                        <dd class="col-7" data-testid="sendToPlaces">
                            @foreach ($broadcast->sharedPlaces ?? [] as $place)
                                <span class="d-block" data-testid="sendToPlace">{{ $place->name ?? $place->place }} <span class="{{ BroadcastWords::placeBadge($place->state) }}">{{ BroadcastWords::placeState($place->state) }}</span></span>
                            @endforeach
                        </dd>
                    @endif
                </dl>
            </x-card>

            <section class="card mt-3" id="broadcastActions" data-mh-part aria-labelledby="broadcastActionsTitle" data-testid="actions">
                <div class="card-header"><h2 class="card-title" id="broadcastActionsTitle">{{ BroadcastWords::status($broadcast->status) }}</h2></div>
                <div class="card-body">
                    @if ($held)
                        <p data-testid="broadcastAnnouncement"><a href="{{ route('admin.announcements.show', ['announcementId' => $broadcast->announcementId]) }}">Open the announcement</a></p>
                    @endif
                    @if ($status === BroadcastStatus::Draft)
                        <p class="text-secondary">A draft. Nothing is sent until you press Send and confirm.</p>
                        <div class="btn-list mb-3">
                            <x-permitted-action operation="changeBroadcast" :when="! $held" label="Edit" testid="editBroadcast" :words="$heldWords">
                                <a class="btn btn-primary" href="{{ route('admin.broadcasts.edit', ['broadcastId' => $broadcast->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Broadcasts\ShowBroadcast::CHANGE }}" data-testid="editBroadcast">Edit</a>
                            </x-permitted-action>
                            <form method="post" action="{{ route('admin.broadcasts.preview', ['broadcastId' => $broadcast->id]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Broadcasts\ShowBroadcast::PREVIEW }}" data-testid="previewForm">
                                @csrf
                                <x-permitted-action operation="previewBroadcast" label="Preview" testid="previewBroadcast">
                                    <button type="submit" class="btn btn-outline-primary" data-testid="previewBroadcast">Preview</button>
                                </x-permitted-action>
                            </form>
                        </div>
                        @include('admin.shared.formRefusal', ['form' => PreviewBroadcast::FORM])

                        <h3 class="h4">Send yourself a test</h3>
                        @if (BroadcastWords::versions($broadcast->channels) === [])
                            <p class="text-secondary" data-testid="noTest">Choose how it is sent before you send yourself a test.</p>
                        @else
                            <p class="text-secondary">Only you get it. It uses the saved text and is marked as a test.</p>
                            @foreach (BroadcastWords::versions($broadcast->channels) as $version)
                                @php
                                    $label = $version === WordingVersion::Long ? 'Send a test email' : 'Send a test text';
                                @endphp
                                <form method="post" action="{{ route('admin.broadcasts.test', ['broadcastId' => $broadcast->id]) }}" class="mb-2" data-mh-target="{{ \App\Http\Controllers\Admin\Broadcasts\ShowBroadcast::TEST }}" data-testid="testForm">
                                    @csrf
                                    <input type="hidden" name="version" value="{{ $version->value }}">
                                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $testKeys[$version->value] }}">
                                    <x-permitted-action operation="sendBroadcastTest" :label="$label" :testid="'sendTest-'.$version->value">
                                        <button type="submit" class="btn btn-outline-secondary" data-testid="sendTest-{{ $version->value }}">{{ $label }}</button>
                                    </x-permitted-action>
                                </form>
                                @include('admin.shared.formRefusal', ['form' => SendBroadcastTest::formOf($version)])
                            @endforeach
                        @endif

                        <h3 class="h4 mt-3">Send</h3>
                        <p class="text-secondary">You see how many it goes to, and choose now or a set time, before anything is sent.</p>
                        <div class="btn-list">
                            <x-permitted-action operation="sendBroadcast" :when="! $held" label="Send" testid="sendBroadcast" :words="$heldWords">
                                <a class="btn btn-primary" href="{{ route('admin.broadcasts.send', ['broadcastId' => $broadcast->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Broadcasts\ShowBroadcast::SEND }}" data-testid="sendBroadcast">Send</a>
                            </x-permitted-action>
                            <x-permitted-action operation="removeBroadcast" :when="! $held" label="Delete" testid="removeBroadcast" :words="$heldWords">
                                <x-confirm-action id="removeBroadcast" testid="removeBroadcast" label="Delete" :title="'Delete '.$broadcast->name.'?'" confirm="Delete it" method="delete" page
                                                  :action="route('admin.broadcasts.remove', ['broadcastId' => $broadcast->id])" :etag="\App\Support\Admin\RecordTags::forForm(request(), RemoveBroadcast::FORM, $broadcast->etag)">
                                    <p class="mb-0">It is removed for good. A broadcast with a test on record is kept.</p>
                                </x-confirm-action>
                            </x-permitted-action>
                        </div>
                        @include('admin.shared.formRefusal', ['form' => RemoveBroadcast::FORM])
                    @elseif ($status === BroadcastStatus::Scheduled || $status === BroadcastStatus::Sending)
                        @if ($status === BroadcastStatus::Scheduled)
                            <p data-testid="scheduledFor">Scheduled for <x-moment :at="$broadcast->sendAt" />.</p>
                        @else
                            <p data-testid="sendingNow">Sending now. The results below follow it.</p>
                        @endif
                        <x-permitted-action operation="cancelBroadcastSend" :when="! $held" label="Cancel send" testid="cancelSend" :words="$heldWords">
                            @if ($status === BroadcastStatus::Scheduled)
                                <x-confirm-action id="cancelSend" testid="cancelSend" label="Cancel send" title="Cancel this send?" confirm="Cancel send" keep-label="Keep it" method="delete"
                                                  :target="\App\Http\Controllers\Admin\Broadcasts\ShowBroadcast::SEND" :action="route('admin.broadcasts.cancel', ['broadcastId' => $broadcast->id])" :etag="\App\Support\Admin\RecordTags::forForm(request(), CancelBroadcastSend::FORM, $broadcast->etag)">
                                    <p class="mb-0">The broadcast goes back to a draft.</p>
                                </x-confirm-action>
                            @else
                                <x-confirm-action id="cancelSend" testid="cancelSend" label="Cancel send" title="Stop this send?" confirm="Stop the send" keep-label="Keep sending" method="delete"
                                                  :target="\App\Http\Controllers\Admin\Broadcasts\ShowBroadcast::SEND" :action="route('admin.broadcasts.cancel', ['broadcastId' => $broadcast->id])" :etag="\App\Support\Admin\RecordTags::forForm(request(), CancelBroadcastSend::FORM, $broadcast->etag)">
                                    <p class="mb-0">Those not yet sent to are not sent to.</p>
                                </x-confirm-action>
                            @endif
                        </x-permitted-action>
                        @include('admin.shared.formRefusal', ['form' => CancelBroadcastSend::FORM])
                    @elseif ($status === BroadcastStatus::Sent)
                        <p class="mb-0" data-testid="sentAt">Sent. It finished <x-moment :at="$broadcast->finishedAt" />.</p>
                    @elseif ($status === BroadcastStatus::Canceled)
                        <p class="mb-0" data-testid="canceledAt">The send was stopped <x-moment :at="$broadcast->canceledAt" />. Those not yet sent to were not sent to.</p>
                    @else
                        <p class="mb-0">This page cannot show what can be done with it.</p>
                    @endif
                </div>
            </section>
        </x-slot:side>

        <x-card title="Message" id="broadcastMessageTitle" part="broadcastMessage" testid="message">
            <dl class="mb-0">
                <dt>Name</dt>
                <dd data-testid="messageName">{{ $broadcast->name }}</dd>
                <dt>Subject</dt>
                <dd data-testid="messageSubject">{{ $broadcast->longVersion?->subject ?? '—' }}</dd>
                <dt>Body</dt>
                <dd data-testid="messageBody">
                    @if ($broadcast->longVersion !== null)
                        <pre class="mb-0" tabindex="0">{{ $broadcast->longVersion->body }}</pre>
                    @else
                        <span class="text-secondary">Not written yet</span>
                    @endif
                </dd>
                <dt>Text version</dt>
                <dd class="mb-0" data-testid="messageText">
                    @if ($broadcast->shortVersion !== null)
                        <pre class="mb-0" tabindex="0">{{ $broadcast->shortVersion->body }}</pre>
                    @else
                        <span class="text-secondary">Not written yet</span>
                    @endif
                </dd>
            </dl>
        </x-card>

        <div id="broadcastPreview" data-mh-part>
            @if ($preview !== null)
                <section class="card mt-3" id="preview" aria-labelledby="broadcastPreviewTitle" data-mh-reveal data-testid="preview">
                    <div class="card-header"><h2 class="card-title" id="broadcastPreviewTitle">Preview</h2></div>
                    <div class="card-body">
                        <p class="text-secondary">As it will arrive. Nothing was sent.</p>
                        @forelse ($preview as $message)
                            <section class="mb-3" data-testid="previewMessage">
                                <h3 class="h4 mb-1">{{ BroadcastWords::channel($message['channel']) }}</h3>
                                <p class="text-secondary mb-2" data-testid="previewGoesTo">Goes to {{ number_format($message['recipients']) }} now</p>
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
                    </div>
                </section>
            @endif
        </div>

        <div id="broadcastResults" data-mh-part @if ($sending) data-mh-read-again="{{ \App\Http\Controllers\Admin\Broadcasts\ShowBroadcast::READ_AGAIN_SECONDS }}" data-mh-target="{{ \App\Http\Controllers\Admin\Broadcasts\ShowBroadcast::RESULTS_WITH }}" @endif data-testid="resultsPart">
            @if ($started)
                <section class="card mt-3" aria-labelledby="broadcastResultsTitle" data-testid="results">
                    <div class="card-header"><h2 class="card-title" id="broadcastResultsTitle">Results</h2></div>
                    @if ($waiting > 0)
                        <div class="card-body pb-0"><p data-testid="waiting">Waiting: {{ number_format($waiting) }}</p></div>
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
                </section>
            @endif
        </div>
    </x-split>
</x-layouts.admin>
