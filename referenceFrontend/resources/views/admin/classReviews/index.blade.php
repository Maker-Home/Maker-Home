{{--
    The Class reviews page (App\Http\Controllers\Admin\ClassReviews\ListClassReviews, EVT-47, ADM-1): $reviews
    is a page of the API's list of reviews, the newest first, and $cursor the page's cursor. Over it stands
    the list's bar (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\ClassReviews\ClassReviewList): Views, with Answered, May be quoted and Pictures to approve,
    the filters Course, Status, May be quoted, Pictures and Answered, and Clear all. Each row says when it was answered,
    which opens the review in the modal (admin.classReviews.show), "Not answered" where it was not; the
    class with its day; the course; who wrote it, with their picture and a link to their page; its status;
    whether its words may be quoted; and how many pictures it has and how many wait for approval. On a phone the table is a stack of reviews.
--}}
@use('App\Support\Admin\ClassReviewWords')
@use('App\Support\Portal\ClassReviewForm')
<x-layouts.admin title="Class reviews">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Class reviews" />

    <x-list-bar :bar="$bar" label="Class reviews" class="mb-3" />

    <x-list-bar.results>
        <x-card title="Reviews" id="classReviewsTitle" flush testid="classReviews">
            @if ($reviews->items === [])
                <x-empty testid="noClassReviews">No reviews</x-empty>
            @else
                <x-table label="Class reviews" :headings="['Answered', 'Class', 'Course', 'Written by', 'Status', 'May be quoted', 'Pictures']">
                    @foreach ($reviews->items as $review)
                        <tr data-testid="classReviewRow">
                            <td><a href="{{ route('admin.classReviews.show', ['classReviewId' => $review->id]) }}" data-mh-modal data-mh-page data-testid="classReviewLink">@if ($review->answeredAt !== null)<x-moment :at="$review->answeredAt" />@else{{ 'Not answered' }}@endif</a></td>
                            <td>{{ $review->event->title }}@if ($review->event->startsAt !== null)<span class="d-block text-secondary"><x-moment :at="$review->event->startsAt" day /></span>@endif</td>
                            <td>{{ $review->course->name }}</td>
                            <td>@if ($review->person !== null)<x-person-link :person="$review->person" />@else{{ '—' }}@endif</td>
                            <td><x-status :tone="ClassReviewWords::tone($review->state)">{{ ClassReviewWords::state($review->state) }}</x-status></td>
                            <td>{{ $review->answeredAt === null ? '—' : ClassReviewForm::quotableWords($review->quotable) }}</td>
                            <td data-testid="classReviewPictures">{{ ClassReviewWords::pictures($review->pictures) }}</td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager :list="$reviews" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.classReviews.index', $kept) : null"
                           :previous="$reviews->previousCursor !== null ? route('admin.classReviews.index', [...$kept, 'cursor' => $reviews->previousCursor]) : null"
                           :next="$reviews->nextCursor !== null ? route('admin.classReviews.index', [...$kept, 'cursor' => $reviews->nextCursor]) : null" label="Pages of the reviews" />
        </x-card>
    </x-list-bar.results>
</x-layouts.admin>
