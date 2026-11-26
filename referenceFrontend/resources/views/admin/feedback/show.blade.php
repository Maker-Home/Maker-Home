{{--
    One feedback report (App\Http\Controllers\Admin\Feedback\ShowFeedbackReport, ADM-19): $report as read.
    Every text of it was written by the sender's page and is drawn as text, never as markup; the page it was
    sent from is a link only where it is a page of this frontend's admin area or portal, by its path alone
    (App\Support\Admin\FeedbackWords::ownPage()), and every other address is drawn as text.

    The head names the type with the status; a new report offers Done and Declined, each acting at the first
    press, a closed one Reopen, and every report Delete, behind "are you sure"; each is drawn disabled for a
    person who may not make its call, and its refusal is drawn under it. The summary gives the sender, when it
    arrived, the status and when it was closed, the server's release, and what the page said of itself: the
    page, its title, the page before, the browser, its language and time zone, the window and the screen, the
    widget's version and the page's release. The main column holds the message, the screenshot to look at and
    the recording to play, each read through this frontend and saying what it shows, the errors with their
    stacks under a disclosure, the requests and the pages a recording went through.

    The page's parts a press redraws, each drawn always: the head with the refusals under it (#reportHead) and
    the summary (#reportSummary), named together by ShowFeedbackReport::PARTS.
--}}
@use('App\ApiClient\FeedbackStatus')
@use('App\Http\Controllers\Admin\Feedback\FeedbackList')
@use('App\Http\Controllers\Admin\Feedback\ShowFeedbackReport')
@use('App\Support\Admin\FeedbackWords')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\RecordTags')
@php
    $title = 'Feedback: '.FeedbackWords::type($report->type);
    $own = static fn (string $address): ?string => FeedbackWords::ownPage($address, request(), $router);
    $pageLink = $own($report->url);
    $isNew = $report->status === FeedbackStatus::New;
@endphp
<x-layouts.admin :title="$title">
    <div id="reportHead" data-mh-part>
        <x-page-header :title="$title" :back="route(FeedbackList::ROUTE)" back-label="Feedback">
            <span class="{{ FeedbackWords::statusBadge($report->status) }}" data-testid="reportStatus">{{ FeedbackWords::status($report->status) }}</span>
            <x-slot:actions>
                @if ($isNew)
                    <form method="post" action="{{ route('admin.feedback.close', ['feedbackReportId' => $report->id]) }}" class="d-inline-flex gap-2" data-testid="closeForm" data-mh-target="{{ \App\Http\Controllers\Admin\Feedback\ShowFeedbackReport::PARTS }}">
                        @csrf
                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $closeKey }}">
                        <x-record-tag :etag="RecordTags::forForm(request(), ShowFeedbackReport::CLOSE_FORM, $report->etag)" />
                        <x-permitted-action operation="closeFeedbackReport" label="Declined" testid="declineReport">
                            <button type="submit" class="btn btn-outline-secondary" name="status" value="declined" data-testid="declineReport">Declined</button>
                        </x-permitted-action>
                        <x-permitted-action operation="closeFeedbackReport" label="Done" testid="doneReport">
                            <button type="submit" class="btn btn-primary" name="status" value="done" data-testid="doneReport">Done</button>
                        </x-permitted-action>
                    </form>
                @else
                    <form method="post" action="{{ route('admin.feedback.reopen', ['feedbackReportId' => $report->id]) }}" class="d-inline" data-testid="reopenForm" data-mh-target="{{ \App\Http\Controllers\Admin\Feedback\ShowFeedbackReport::PARTS }}">
                        @csrf
                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $reopenKey }}">
                        <x-record-tag :etag="RecordTags::forForm(request(), ShowFeedbackReport::REOPEN_FORM, $report->etag)" />
                        <x-permitted-action operation="reopenFeedbackReport" label="Reopen" testid="reopenReport">
                            <button type="submit" class="btn btn-outline-primary" data-testid="reopenReport">Reopen</button>
                        </x-permitted-action>
                    </form>
                @endif
                <x-permitted-action operation="deleteFeedbackReport" label="Delete" testid="deleteReport">
                    <x-confirm-action id="deleteReport" testid="deleteReport" label="Delete" method="delete"
                                      title="Delete this report?" confirm="Delete the report"
                                      :action="route('admin.feedback.delete', ['feedbackReportId' => $report->id])" :page="true"
                                      :etag="RecordTags::forForm(request(), ShowFeedbackReport::DELETE_FORM, $report->etag)">
                        <p class="text-secondary">The report, its screenshot and its recording are deleted for good.</p>
                    </x-confirm-action>
                </x-permitted-action>
            </x-slot:actions>
        </x-page-header>
        @include('admin.shared.formRefusal', ['form' => ShowFeedbackReport::CLOSE_FORM])
        @include('admin.shared.formRefusal', ['form' => ShowFeedbackReport::REOPEN_FORM])
        @include('admin.shared.formRefusal', ['form' => ShowFeedbackReport::DELETE_FORM])
    </div>
    @include('admin.shared.done')
    <x-split>
        <x-slot:side>
            <x-card title="Summary" id="reportSummaryTitle" part="reportSummary" testid="reportSummary">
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
                    <dt>Status</dt><dd data-testid="reportStatusWords">{{ FeedbackWords::status($report->status) }}@if ($report->closedAt !== null), <x-moment :at="$report->closedAt" />@endif</dd>
                    <dt>Server version</dt><dd class="text-break">{{ $report->release ?? 'Not known' }}</dd>
                </dl>
                <h3 class="h4 mt-3">What the page said</h3>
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
        <x-card title="Message" id="reportMessageTitle" testid="reportMessage">
            <p class="mh-feedback-message mb-0" data-testid="reportMessageText">{{ $report->message }}</p>
        </x-card>
        <x-card title="Screenshot" id="reportScreenshotTitle" testid="reportScreenshot">
            @if ($report->screenshot !== null)
                <img src="{{ route('admin.feedback.file', ['feedbackReportId' => $report->id, 'part' => 'screenshot']) }}" alt="The screenshot sent with the report" class="img-fluid border rounded" data-testid="reportScreenshotPicture">
                <p class="text-secondary small mt-2 mb-0">{{ FeedbackWords::bytes($report->screenshot->sizeBytes) }}@if (FeedbackWords::surface($report->screenshot->surface) !== null). Shows: {{ FeedbackWords::surface($report->screenshot->surface) }}@endif.</p>
            @else
                <p class="text-secondary mb-0" data-testid="noScreenshot">No screenshot was sent, or it was deleted some time after the report was closed.</p>
            @endif
        </x-card>
        <x-card title="Recording" id="reportVideoTitle" testid="reportVideo">
            @if ($report->video !== null)
                <video src="{{ route('admin.feedback.file', ['feedbackReportId' => $report->id, 'part' => 'video']) }}" controls preload="metadata" class="w-100 border rounded" data-testid="reportVideoPlayer">The recording can't be played in this browser.</video>
                <p class="text-secondary small mt-2 mb-0">{{ FeedbackWords::bytes($report->video->sizeBytes) }}@if ($report->video->durationMs !== null), {{ number_format($report->video->durationMs / 1000, 1) }} seconds@endif@if (FeedbackWords::surface($report->video->surface) !== null). Shows: {{ FeedbackWords::surface($report->video->surface) }}@endif.</p>
            @else
                <p class="text-secondary mb-0" data-testid="noVideo">No recording was sent, or it was deleted some time after the report was closed.</p>
            @endif
        </x-card>
        <x-card title="Errors" id="reportErrorsTitle" flush testid="reportErrors">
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
        <x-card title="Requests" id="reportRequestsTitle" flush testid="reportRequests">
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
            <x-card title="Pages recorded" id="reportPagesTitle" flush testid="reportPages">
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
    </x-split>
</x-layouts.admin>
