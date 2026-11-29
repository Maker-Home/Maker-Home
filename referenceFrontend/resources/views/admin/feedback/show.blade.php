{{--
    One feedback report (App\Http\Controllers\Admin\Feedback\ShowFeedbackReport, ADM-19, ADM-1), a record's page
    with no field of its own under its head (<x-record-head>, the part #reportHead), which stays in view: the way
    back and stepping ($steps), the title "Feedback: " and its type, and in the head's line its status, in its
    tone. It has no Save. Where Save would stand, a new report offers Declined and Done, a closed one Reopen,
    each acting at the first press with its idempotency key and the report's version tag; More holds Delete,
    behind "are you sure", which goes on to where the page was opened from. Each is drawn disabled for a person
    who may not make its call. Every press keeps the place the page was opened from ($kept). A refusal of a
    press stands under the head as a notice, so a press that acts in place says it in the shell's place for
    notices: it stands in neither part a press redraws.

    Every text of the report was written by the sender's page and is drawn as text, never as markup; the page
    it was sent from is a link only where it is a page of this frontend's admin area or portal, by its path
    alone (App\Support\Admin\FeedbackWords::ownPage()), and every other address is drawn as text.

    It is one section, Report, so the head draws no links. Its side is the summary: the sender, when it
    arrived, when it was closed where it was, the server's release, and what the page said of itself: the
    page, its title, the page before, the browser, its language and time zone, the window and the screen, the
    widget's version and the page's release. Its main column holds the message, the screenshot to look at and
    the recording to play, each read through this frontend and saying what it shows, the errors with their
    stacks under a disclosure, the requests and the pages a recording went through.

    The page's parts a press redraws, each drawn always: the head (#reportHead) and the summary
    (#reportSummary), named together by ShowFeedbackReport::PARTS.
--}}
@use('App\ApiClient\FeedbackStatus')
@use('App\Http\Controllers\Admin\Feedback\ShowFeedbackReport')
@use('App\Support\Admin\FeedbackWords')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\RecordTags')
@php
    $title = 'Feedback: '.FeedbackWords::type($report->type);
    $own = static fn (string $address): ?string => FeedbackWords::ownPage($address, request(), $router);
    $pageLink = $own($report->url);
    $isNew = $report->status === FeedbackStatus::New;
    $tone = FeedbackWords::statusTone($report->status);
@endphp
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$title" :steps="$steps" part="reportHead" :tone="$tone">
        <x-slot:line>
            <x-status :tone="$tone" data-testid="reportStatus">{{ FeedbackWords::status($report->status) }}</x-status>
        </x-slot:line>
        <x-slot:act>
            @if ($isNew)
                <form method="post" action="{{ route('admin.feedback.close', ['feedbackReportId' => $report->id, ...$kept]) }}" class="d-inline-flex gap-2" data-testid="closeForm" data-mh-target="{{ \App\Http\Controllers\Admin\Feedback\ShowFeedbackReport::PARTS }}">
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $closeKey }}">
                    <x-record-tag :etag="RecordTags::forForm(request(), ShowFeedbackReport::CLOSE_FORM, $report->etag)" />
                    <x-button small name="status" value="declined" testid="declineReport" operation="closeFeedbackReport">Declined</x-button>
                    <x-button small variant="primary" name="status" value="done" testid="doneReport" operation="closeFeedbackReport">Done</x-button>
                </form>
            @else
                <form method="post" action="{{ route('admin.feedback.reopen', ['feedbackReportId' => $report->id, ...$kept]) }}" class="d-inline" data-testid="reopenForm" data-mh-target="{{ \App\Http\Controllers\Admin\Feedback\ShowFeedbackReport::PARTS }}">
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $reopenKey }}">
                    <x-record-tag :etag="RecordTags::forForm(request(), ShowFeedbackReport::REOPEN_FORM, $report->etag)" />
                    <x-button small testid="reopenReport" operation="reopenFeedbackReport">Reopen</x-button>
                </form>
            @endif
        </x-slot:act>
        <x-slot:actions>
            <x-permitted-action item operation="deleteFeedbackReport" label="Delete" testid="deleteReport">
                <x-confirm-action item id="deleteReport" testid="deleteReport" label="Delete" method="delete" page
                                  title="Delete this report?" confirm="Delete the report"
                                  :action="route('admin.feedback.delete', ['feedbackReportId' => $report->id, ...$kept])"
                                  :etag="RecordTags::forForm(request(), ShowFeedbackReport::DELETE_FORM, $report->etag)">
                    <p class="text-secondary">The report, its screenshot and its recording are deleted for good.</p>
                </x-confirm-action>
            </x-permitted-action>
        </x-slot:actions>
    </x-record-head>

    <div class="mh-record">
        @include('admin.shared.formRefusal', ['form' => ShowFeedbackReport::CLOSE_FORM, 'asNotice' => true])
        @include('admin.shared.formRefusal', ['form' => ShowFeedbackReport::REOPEN_FORM, 'asNotice' => true])
        @include('admin.shared.formRefusal', ['form' => ShowFeedbackReport::DELETE_FORM, 'asNotice' => true])
        <x-record-section id="reportSection" title="Report" testid="sectionReport">
            <x-card title="Message" id="reportMessageTitle" testid="reportMessage" :level="3">
                <p class="mh-feedback-message mb-0" data-testid="reportMessageText">{{ $report->message }}</p>
            </x-card>
            <x-card title="Screenshot" id="reportScreenshotTitle" testid="reportScreenshot" :level="3">
                @if ($report->screenshot !== null)
                    <img src="{{ route('admin.feedback.file', ['feedbackReportId' => $report->id, 'part' => 'screenshot']) }}" alt="The screenshot sent with the report" class="img-fluid border rounded" data-testid="reportScreenshotPicture">
                    <p class="text-secondary small mt-2 mb-0">{{ FeedbackWords::bytes($report->screenshot->sizeBytes) }}@if (FeedbackWords::surface($report->screenshot->surface) !== null). Shows: {{ FeedbackWords::surface($report->screenshot->surface) }}@endif.</p>
                @else
                    <p class="text-secondary mb-0" data-testid="noScreenshot">No screenshot was sent, or it was deleted some time after the report was closed.</p>
                @endif
            </x-card>
            <x-card title="Recording" id="reportVideoTitle" testid="reportVideo" :level="3">
                @if ($report->video !== null)
                    <video src="{{ route('admin.feedback.file', ['feedbackReportId' => $report->id, 'part' => 'video']) }}" controls preload="metadata" class="w-100 border rounded" data-testid="reportVideoPlayer">The recording can't be played in this browser.</video>
                    <p class="text-secondary small mt-2 mb-0">{{ FeedbackWords::bytes($report->video->sizeBytes) }}@if ($report->video->durationMs !== null), {{ number_format($report->video->durationMs / 1000, 1) }} seconds@endif@if (FeedbackWords::surface($report->video->surface) !== null). Shows: {{ FeedbackWords::surface($report->video->surface) }}@endif.</p>
                @else
                    <p class="text-secondary mb-0" data-testid="noVideo">No recording was sent, or it was deleted some time after the report was closed.</p>
                @endif
            </x-card>
            <x-card title="Errors" id="reportErrorsTitle" flush testid="reportErrors" :level="3">
                @if ($report->errors === [])
                    <x-empty testid="noErrors">The page had no error.</x-empty>
                @else
                    <x-table label="Errors" :headings="['When', 'Type', 'Error', 'Times']">
                        @foreach ($report->errors as $error)
                            <tr data-testid="reportError">
                                <td>@if ($error->at !== null)<x-moment :at="$error->at" />@else — @endif</td>
                                <td>{{ FeedbackWords::errorType($error->type) }}</td>
                                <td class="text-break">
                                    {{ $error->message }}
                                    @if ($error->source !== null)
                                        <div class="text-secondary small">{{ $error->source }}@if ($error->line !== null):{{ $error->line }}@if ($error->column !== null):{{ $error->column }}@endif @endif</div>
                                    @endif
                                    @if ($error->page !== null)
                                        <div class="text-secondary small">On {{ $error->page }}</div>
                                    @endif
                                    @if ($error->stack !== null)
                                        <details class="small"><summary>Stack</summary><pre class="mh-feedback-stack mb-0">{{ $error->stack }}</pre></details>
                                    @endif
                                </td>
                                <td>{{ $error->count }}</td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
            </x-card>
            <x-card title="Requests" id="reportRequestsTitle" flush testid="reportRequests" :level="3">
                @if ($report->requests === [])
                    <x-empty testid="noRequests">The page said nothing of its requests.</x-empty>
                @else
                    <x-table label="Requests" :headings="['When', 'Address', 'Status', 'Time']">
                        @foreach ($report->requests as $made)
                            <tr data-testid="reportRequest">
                                <td>@if ($made->at !== null)<x-moment :at="$made->at" />@else — @endif</td>
                                <td class="text-break">{{ $made->url }}@if ($made->page !== null)<div class="text-secondary small">On {{ $made->page }}</div>@endif</td>
                                <td>{{ $made->status ?? '—' }}</td>
                                <td>{{ $made->durationMs === null ? '—' : $made->durationMs.' ms' }}</td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
            </x-card>
            @if ($report->pages !== [])
                <x-card title="Pages recorded" id="reportPagesTitle" flush testid="reportPages" :level="3">
                    <x-table label="Pages recorded" :headings="['When', 'Page']">
                        @foreach ($report->pages as $visited)
                            <tr>
                                <td>@if ($visited->at !== null)<x-moment :at="$visited->at" />@else — @endif</td>
                                <td class="text-break">{{ $visited->title ?? $visited->url }}@if ($visited->title !== null)<div class="text-secondary small">{{ $visited->url }}</div>@endif</td>
                            </tr>
                        @endforeach
                    </x-table>
                </x-card>
            @endif
            <x-slot:side>
                <x-card title="Summary" id="reportSummaryTitle" part="reportSummary" testid="reportSummary" :level="3">
                    <dl class="mb-0">
                        <dt>Sender</dt>
                        <dd data-testid="reportSender">
                            @if ($report->sender !== null)
                                <x-person-link :id="$report->sender->id" :name="$report->sender->name" />
                            @else
                                —
                            @endif
                        </dd>
                        <dt>Received</dt><dd data-testid="reportReceived"><x-moment :at="$report->receivedAt" /></dd>
                        @if ($report->closedAt !== null)
                            <dt>Closed</dt><dd data-testid="reportClosed"><x-moment :at="$report->closedAt" /></dd>
                        @endif
                        <dt>Server version</dt><dd class="text-break">{{ $report->release ?? 'Not known' }}</dd>
                    </dl>
                    <h4 class="h4 mt-3">What the page said</h4>
                    <dl class="mb-0">
                        <dt>Page</dt>
                        <dd class="text-break" data-testid="reportPage">
                            @if ($pageLink !== null)
                                <a href="{{ $pageLink }}" data-testid="reportPageLink">{{ $report->title ?? $report->url }}</a>
                            @else
                                {{ $report->url }}
                            @endif
                        </dd>
                        @if ($report->title !== null)
                            <dt>Title</dt><dd class="text-break">{{ $report->title }}</dd>
                        @endif
                        @if ($pageLink !== null)
                            <dt>Address</dt><dd class="text-break">{{ $report->url }}</dd>
                        @endif
                        @if ($report->referrer !== null)
                            <dt>Page before</dt><dd class="text-break">{{ $report->referrer }}</dd>
                        @endif
                        @if ($report->client !== null)
                            <dt>Browser</dt><dd class="text-break" data-testid="reportBrowser">{{ $report->client->userAgent ?? '—' }}</dd>
                            <dt>Language</dt><dd>{{ $report->client->language ?? '—' }}</dd>
                            <dt>Time zone</dt><dd>{{ $report->client->timeZone ?? '—' }}</dd>
                            <dt>Window</dt><dd>{{ $report->client->viewport === null ? '—' : $report->client->viewport->width.' × '.$report->client->viewport->height }}</dd>
                            <dt>Screen</dt><dd>{{ $report->client->screen === null ? '—' : $report->client->screen->width.' × '.$report->client->screen->height }}@if ($report->client->pixelRatio !== null), {{ $report->client->pixelRatio }}×@endif</dd>
                        @endif
                        <dt>Sent</dt><dd><x-moment :at="$report->sentAt" /></dd>
                        <dt>Widget version</dt><dd>{{ $report->widgetVersion }}</dd>
                        <dt>Page version</dt><dd class="mb-0 text-break">{{ $report->pageRelease ?? '—' }}</dd>
                    </dl>
                </x-card>
            </x-slot:side>
        </x-record-section>
    </div>
</x-layouts.admin>
