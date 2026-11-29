{{--
    The admin's Feedback page (App\Http\Controllers\Admin\Feedback\ListFeedback, ADM-19): $reports a page of the
    API's list, the newest first. Over it stands the list's bar (<x-list-bar>, $bar), drawn from what the list
    declares (App\Http\Controllers\Admin\Feedback\FeedbackList): Type, Status, Page and Sender, sent by its
    Apply, then Clear all, and the view New, which the menu opens. Each row: the start of the message, leading
    to the report's page with the list's address ($bar->from), so that page steps through the list, as every
    list leads with its record's link; the type, the status, the page it was sent from, who sent it, leading to
    their page, and when it arrived. Every text of a report is the sender's page's and is drawn as text. The bar
    and the list redraw in place, and the address follows. On a phone the table is a stack of blocks.
--}}
@use('App\Http\Controllers\Admin\Feedback\ListFeedback')
@use('App\Support\Admin\FeedbackWords')
<x-layouts.admin :title="ListFeedback::TITLE">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="ListFeedback::TITLE">The reports people sent with the Feedback button: bugs, feature requests and messages.</x-page-header>

    <x-list-bar :bar="$bar" label="Feedback reports" class="mb-3" />

    <x-list-bar.results>
        <section class="card" aria-labelledby="feedbackTitle" data-testid="feedbackReports">
            <div class="card-header"><h2 class="card-title" id="feedbackTitle">Reports</h2></div>
            @if ($reports->items === [])
                <x-empty testid="noFeedback">{{ $filtered ? 'No report is in this list.' : 'No report yet.' }}</x-empty>
            @else
                <x-table label="Feedback reports" :headings="['Message', 'Type', 'Status', 'Page', 'Sender', 'Received']">
                    @foreach ($reports->items as $report)
                        <tr data-testid="feedbackRow">
                            <td><a href="{{ route('admin.feedback.show', ['feedbackReportId' => $report->id, ...$bar->from]) }}" data-testid="feedbackMessage">{{ FeedbackWords::excerpt($report->message) }}</a></td>
                            <td data-testid="feedbackType">{{ FeedbackWords::type($report->type) }}</td>
                            <td><x-status :tone="FeedbackWords::statusTone($report->status)" data-testid="feedbackStatus">{{ FeedbackWords::status($report->status) }}</x-status></td>
                            <td class="text-break" data-testid="feedbackPage">{{ $report->title ?? $report->url }}</td>
                            <td data-testid="feedbackSender">
                                @if ($report->sender !== null)
                                    <x-person-link :id="$report->sender->id" :name="$report->sender->name" />
                                @else
                                    —
                                @endif
                            </td>
                            <td><x-moment :at="$report->receivedAt" /></td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager :list="$reports" :cursor="$reports->nextCursor" :filters="array_keys($kept)" :target="\App\Support\Admin\Lists\ListBar::TARGET" label="Pages of the feedback reports" footer />
        </section>
    </x-list-bar.results>
</x-layouts.admin>
