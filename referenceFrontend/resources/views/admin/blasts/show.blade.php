{{--
    One blast (App\Http\Controllers\Admin\Blasts\ShowBlast, MSG-4, MSG-5, MSG-7, MSG-8). The head names it
    with its status. The main column shows the message as written, each field as plain text; the preview
    under it once Preview was pressed (PreviewBlast::shown(), $preview), each channel's message as it will
    arrive with how many it goes to now; and the results once the send started, a row for each channel.
    The side column shows whom it is sent to (the lists, each a link to its page, the channels it goes by
    and the chat channels, each with where its post stands), then the actions of its status: a draft's Edit, Preview, a test of each version
    its channels carry (BlastWords::versions()), Send and Delete; a scheduled blast's time and Cancel send;
    a sending one's Cancel send. Edit, Preview, the tests and Delete are drawn disabled where the person
    may not write blasts ($mayWrite), Send and Cancel send where they may not send them ($maySend). A blast
    an announcement holds ($held) draws Edit, Send, Cancel send and Delete disabled with the server's words
    for them (BlastWords::OF_ANNOUNCEMENT), and its actions open with a link to the announcement.

    Each press acts in place, naming the parts its answer redraws (ShowBlast's constants), and each refusal
    stands beside its press inside the actions. Send opens its window in a modal (admin.blasts.send); Edit
    its form (admin.blasts.form). Delete is a page of its own, since it goes on to the list. While the blast
    is sending, the results read themselves again every ShowBlast::READ_AGAIN_SECONDS seconds, with the
    head and the actions, and stop once they read sent or canceled.
--}}
@use('App\ApiClient\BlastStatus')
@use('App\ApiClient\WordingVersion')
@use('App\Http\Controllers\Admin\Blasts\BlastWords')
@use('App\Http\Controllers\Admin\Blasts\CancelBlastSend')
@use('App\Http\Controllers\Admin\Blasts\PreviewBlast')
@use('App\Http\Controllers\Admin\Blasts\RemoveBlast')
@use('App\Http\Controllers\Admin\Blasts\SendBlastTest')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Kit\NoPermission')
@php
    $held = $blast->announcementId !== null;
    $heldWords = $held ? BlastWords::OF_ANNOUNCEMENT : NoPermission::WORDS;
    $status = $blast->status instanceof BlastStatus ? $blast->status : BlastStatus::tryFrom($blast->status);
    $started = BlastWords::started($blast);
    $sending = $status === BlastStatus::Sending;
    $waiting = array_sum(array_map(static fn (\App\ApiClient\BlastChannelResults $row): int => $row->waiting, $blast->results));
    $count = static fn (?int $figure): string => $figure === null ? '—' : number_format($figure);
@endphp
<x-layouts.admin :title="$blast->name">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <div id="blastHead" data-mh-part>
        <x-page-header :title="$blast->name" :back="route('admin.blasts.index')" back-label="Blasts">
            <span class="{{ BlastWords::badge($blast->status) }}" data-testid="status">{{ BlastWords::status($blast->status) }}</span>
        </x-page-header>
    </div>
    @include('admin.shared.done')
    <x-split>
        <x-slot:side>
            <x-card title="Send to" id="sendToTitle" part="blastSendTo" testid="sendTo">
                <dl class="row mb-0">
                    <dt class="col-5">Mailing lists</dt>
                    <dd class="col-7" data-testid="sendToLists">
                        @forelse ($blast->lists ?? [] as $list)
                            <a href="{{ url('/admin/mailingLists/'.$list->id) }}" class="d-block" data-testid="sendToList">{{ $list->name }}</a>
                        @empty
                            <span class="text-secondary">None yet</span>
                        @endforelse
                    </dd>
                    <dt class="col-5">Send by</dt>
                    <dd class="col-7" data-testid="sendBy">{{ BlastWords::channels($blast->channels) }}</dd>
                    @if (($blast->sharedPlaces ?? []) !== [])
                        <dt class="col-5">Chat channels</dt>
                        <dd class="col-7" data-testid="sendToPlaces">
                            @foreach ($blast->sharedPlaces ?? [] as $place)
                                <span class="d-block" data-testid="sendToPlace">{{ $place->name ?? $place->place }} <span class="{{ BlastWords::placeBadge($place->state) }}">{{ BlastWords::placeState($place->state) }}</span></span>
                            @endforeach
                        </dd>
                    @endif
                </dl>
            </x-card>

            <section class="card mt-3" id="blastActions" data-mh-part aria-labelledby="blastActionsTitle" data-testid="actions">
                <div class="card-header"><h2 class="card-title" id="blastActionsTitle">{{ BlastWords::status($blast->status) }}</h2></div>
                <div class="card-body">
                    @if ($held)
                        <p data-testid="blastAnnouncement"><a href="{{ route('admin.announcements.show', ['announcementId' => $blast->announcementId]) }}">Open the announcement</a></p>
                    @endif
                    @if ($status === BlastStatus::Draft)
                        <p class="text-secondary">A draft. Nothing is sent until you press Send and confirm.</p>
                        <div class="btn-list mb-3">
                            <x-permitted-action :when="$mayWrite && ! $held" label="Edit" testid="editBlast" :words="$heldWords">
                                <a class="btn btn-primary" href="{{ route('admin.blasts.edit', ['blastId' => $blast->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Blasts\ShowBlast::CHANGE }}" data-testid="editBlast">Edit</a>
                            </x-permitted-action>
                            <form method="post" action="{{ route('admin.blasts.preview', ['blastId' => $blast->id]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Blasts\ShowBlast::PREVIEW }}" data-testid="previewForm">
                                @csrf
                                <x-permitted-action :when="$mayWrite" label="Preview" testid="previewBlast">
                                    <button type="submit" class="btn btn-outline-primary" data-testid="previewBlast">Preview</button>
                                </x-permitted-action>
                            </form>
                        </div>
                        @include('admin.shared.formRefusal', ['form' => PreviewBlast::FORM])

                        <h3 class="h4">Send yourself a test</h3>
                        @if (BlastWords::versions($blast->channels) === [])
                            <p class="text-secondary" data-testid="noTest">Choose how it is sent before you send yourself a test.</p>
                        @else
                            <p class="text-secondary">Only you get it. It uses the saved text and is marked as a test.</p>
                            @foreach (BlastWords::versions($blast->channels) as $version)
                                @php
                                    $label = $version === WordingVersion::Long ? 'Send a test email' : 'Send a test text';
                                @endphp
                                <form method="post" action="{{ route('admin.blasts.test', ['blastId' => $blast->id]) }}" class="mb-2" data-mh-target="{{ \App\Http\Controllers\Admin\Blasts\ShowBlast::TEST }}" data-testid="testForm">
                                    @csrf
                                    <input type="hidden" name="version" value="{{ $version->value }}">
                                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $testKeys[$version->value] }}">
                                    <x-permitted-action :when="$mayWrite" :label="$label" :testid="'sendTest-'.$version->value">
                                        <button type="submit" class="btn btn-outline-secondary" data-testid="sendTest-{{ $version->value }}">{{ $label }}</button>
                                    </x-permitted-action>
                                </form>
                                @include('admin.shared.formRefusal', ['form' => SendBlastTest::formOf($version)])
                            @endforeach
                        @endif

                        <h3 class="h4 mt-3">Send</h3>
                        <p class="text-secondary">You see how many it goes to, and choose now or a set time, before anything is sent.</p>
                        <div class="btn-list">
                            <x-permitted-action :when="$maySend && ! $held" label="Send" testid="sendBlast" :words="$heldWords">
                                <a class="btn btn-primary" href="{{ route('admin.blasts.send', ['blastId' => $blast->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Blasts\ShowBlast::SEND }}" data-testid="sendBlast">Send</a>
                            </x-permitted-action>
                            <x-permitted-action :when="$mayWrite && ! $held" label="Delete" testid="removeBlast" :words="$heldWords">
                                <x-confirm-action id="removeBlast" testid="removeBlast" label="Delete" :title="'Delete '.$blast->name.'?'" confirm="Delete it" method="delete" page
                                                  :action="route('admin.blasts.remove', ['blastId' => $blast->id])" :etag="\App\Support\Admin\RecordTags::forForm(request(), RemoveBlast::FORM, $blast->etag)">
                                    <p class="mb-0">It is removed for good. A blast with a test on record is kept.</p>
                                </x-confirm-action>
                            </x-permitted-action>
                        </div>
                        @include('admin.shared.formRefusal', ['form' => RemoveBlast::FORM])
                    @elseif ($status === BlastStatus::Scheduled || $status === BlastStatus::Sending)
                        @if ($status === BlastStatus::Scheduled)
                            <p data-testid="scheduledFor">Scheduled for <x-moment :at="$blast->sendAt" />.</p>
                        @else
                            <p data-testid="sendingNow">Sending now. The results below follow it.</p>
                        @endif
                        <x-permitted-action :when="$maySend && ! $held" label="Cancel send" testid="cancelSend" :words="$heldWords">
                            @if ($status === BlastStatus::Scheduled)
                                <x-confirm-action id="cancelSend" testid="cancelSend" label="Cancel send" title="Cancel this send?" confirm="Cancel send" keep-label="Keep it" method="delete"
                                                  :target="\App\Http\Controllers\Admin\Blasts\ShowBlast::SEND" :action="route('admin.blasts.cancel', ['blastId' => $blast->id])" :etag="\App\Support\Admin\RecordTags::forForm(request(), CancelBlastSend::FORM, $blast->etag)">
                                    <p class="mb-0">The blast goes back to a draft.</p>
                                </x-confirm-action>
                            @else
                                <x-confirm-action id="cancelSend" testid="cancelSend" label="Cancel send" title="Stop this send?" confirm="Stop the send" keep-label="Keep sending" method="delete"
                                                  :target="\App\Http\Controllers\Admin\Blasts\ShowBlast::SEND" :action="route('admin.blasts.cancel', ['blastId' => $blast->id])" :etag="\App\Support\Admin\RecordTags::forForm(request(), CancelBlastSend::FORM, $blast->etag)">
                                    <p class="mb-0">Those not yet sent to are not sent to.</p>
                                </x-confirm-action>
                            @endif
                        </x-permitted-action>
                        @include('admin.shared.formRefusal', ['form' => CancelBlastSend::FORM])
                    @elseif ($status === BlastStatus::Sent)
                        <p class="mb-0" data-testid="sentAt">Sent. It finished <x-moment :at="$blast->finishedAt" />.</p>
                    @elseif ($status === BlastStatus::Canceled)
                        <p class="mb-0" data-testid="canceledAt">The send was stopped <x-moment :at="$blast->canceledAt" />. Those not yet sent to were not sent to.</p>
                    @else
                        <p class="mb-0">This page cannot show what can be done with it.</p>
                    @endif
                </div>
            </section>
        </x-slot:side>

        <x-card title="Message" id="blastMessageTitle" part="blastMessage" testid="message">
            <dl class="mb-0">
                <dt>Name</dt>
                <dd data-testid="messageName">{{ $blast->name }}</dd>
                <dt>Subject</dt>
                <dd data-testid="messageSubject">{{ $blast->longVersion?->subject ?? '—' }}</dd>
                <dt>Body</dt>
                <dd data-testid="messageBody">
                    @if ($blast->longVersion !== null)
                        <pre class="mb-0" tabindex="0">{{ $blast->longVersion->body }}</pre>
                    @else
                        <span class="text-secondary">Not written yet</span>
                    @endif
                </dd>
                <dt>Text version</dt>
                <dd class="mb-0" data-testid="messageText">
                    @if ($blast->shortVersion !== null)
                        <pre class="mb-0" tabindex="0">{{ $blast->shortVersion->body }}</pre>
                    @else
                        <span class="text-secondary">Not written yet</span>
                    @endif
                </dd>
            </dl>
        </x-card>

        <div id="blastPreview" data-mh-part>
            @if ($preview !== null)
                <section class="card mt-3" id="preview" aria-labelledby="blastPreviewTitle" data-mh-reveal data-testid="preview">
                    <div class="card-header"><h2 class="card-title" id="blastPreviewTitle">Preview</h2></div>
                    <div class="card-body">
                        <p class="text-secondary">As it will arrive. Nothing was sent.</p>
                        @forelse ($preview as $message)
                            <section class="mb-3" data-testid="previewMessage">
                                <h3 class="h4 mb-1">{{ BlastWords::channel($message['channel']) }}</h3>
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

        <div id="blastResults" data-mh-part @if ($sending) data-mh-read-again="{{ \App\Http\Controllers\Admin\Blasts\ShowBlast::READ_AGAIN_SECONDS }}" data-mh-target="{{ \App\Http\Controllers\Admin\Blasts\ShowBlast::RESULTS_WITH }}" @endif data-testid="resultsPart">
            @if ($started)
                <section class="card mt-3" aria-labelledby="blastResultsTitle" data-testid="results">
                    <div class="card-header"><h2 class="card-title" id="blastResultsTitle">Results</h2></div>
                    @if ($waiting > 0)
                        <div class="card-body pb-0"><p data-testid="waiting">Waiting: {{ number_format($waiting) }}</p></div>
                    @endif
                    <x-table label="Results" :headings="['Channel', 'Recipients', 'Sent', 'Delivered', 'Bounced', 'Complaints', 'Unsubscribed', 'Failed']">
                        @foreach ($blast->results as $row)
                            <tr data-testid="resultRow">
                                <td>{{ BlastWords::channel($row->channel) }}</td>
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
