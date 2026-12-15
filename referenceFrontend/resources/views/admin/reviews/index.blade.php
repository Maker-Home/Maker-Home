{{--
    The Reviews page (App\Http\Controllers\Admin\Reviews\ListSessionReviews, EVT-47, ADM-1): $reviews
    is a page of the API's list of reviews, the newest first, and $cursor the page's cursor. Over it stands
    the list's bar (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\Reviews\SessionReviewList): Views, with Answered, May be quoted and Pictures to approve,
    the filters Program, Status, May be quoted, Pictures and Answered, and Clear all. Each row says when it was answered,
    which opens the review in the modal (admin.sessionReviews.show), "Not answered" where it was not; the
    class with its day; the program; who wrote it, with their picture and a link to their page; its status;
    whether its words may be quoted; and how many pictures it has and how many wait for approval. On a phone the table is a stack of reviews.
--}}
@use('App\Support\Admin\SessionReviewWords')
@use('App\Support\Portal\SessionReviewForm')
<x-layouts.admin title="Reviews">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Reviews" />

    <x-list-bar :bar="$bar" label="Reviews" class="mb-3" />

    <x-list-bar.results>
        <x-card title="Reviews" id="sessionReviewsTitle" flush testid="sessionReviews">
            @if ($reviews->items === [])
                <x-empty testid="noSessionReviews">No reviews</x-empty>
            @else
                <x-table label="Reviews" :headings="['Answered', 'Class', 'Program', 'Written by', 'Status', 'May be quoted', 'Pictures']">
                    @foreach ($reviews->items as $review)
                        <tr data-testid="sessionReviewRow">
                            <td><a href="{{ route('admin.reviews.show', ['sessionReviewId' => $review->id]) }}" data-mh-modal data-mh-page data-testid="sessionReviewLink">@if ($review->answeredAt !== null)<x-moment :at="$review->answeredAt" />@else{{ 'Not answered' }}@endif</a></td>
                            <td>{{ $review->session->title }}@if ($review->session->startsAt !== null)<span class="d-block text-secondary"><x-moment :at="$review->session->startsAt" day /></span>@endif</td>
                            <td>{{ $review->program->name }}</td>
                            <td>@if ($review->person !== null)<x-person-link :person="$review->person" />@else{{ '—' }}@endif</td>
                            <td><x-status :tone="SessionReviewWords::tone($review->state)">{{ SessionReviewWords::state($review->state) }}</x-status></td>
                            <td>{{ $review->answeredAt === null ? '—' : SessionReviewForm::quotableWords($review->quotable) }}</td>
                            <td data-testid="sessionReviewPictures">{{ SessionReviewWords::pictures($review->pictures) }}</td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-pager :list="$reviews" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.reviews.index', $kept) : null"
                           :previous="$reviews->previousCursor !== null ? route('admin.reviews.index', [...$kept, 'cursor' => $reviews->previousCursor]) : null"
                           :next="$reviews->nextCursor !== null ? route('admin.reviews.index', [...$kept, 'cursor' => $reviews->nextCursor]) : null" label="Pages of the reviews" />
        </x-card>
    </x-list-bar.results>
</x-layouts.admin>
