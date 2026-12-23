{{--
    The admin's Feedback page (ADM-19, ADM-1): a page of the feedback reports ($reports), the newest first,
    under the list's bar ($bar), each row leading to the report's page with the list's address so that page
    steps through the list. Every text of a report is the sender's page's and is drawn as text. $filtered
    says whether a filter is on, and $kept carries the filters for the pager.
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
                                    <x-person-link :person="$report->sender" />
                                @endif
                            </td>
                            <td><x-moment :at="$report->receivedAt" /></td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-pager :list="$reports" :cursor="$reports->nextCursor" :filters="array_keys($kept)" :target="\App\Support\Admin\Lists\ListBar::TARGET" label="Pages of the feedback reports" footer />
        </section>
    </x-list-bar.results>
</x-layouts.admin>
