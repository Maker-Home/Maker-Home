{{--
    One class review as an admin reads it (App\Http\Controllers\Admin\ClassReviews\ShowClassReview, EVT-47),
    a record to read (<x-modal-page readOnly>) that the list of reviews opens in the modal and that stands as
    a page of its own by its address, Close leading back to the list ($back): who wrote it, with their
    picture and a link to their page; the class with its day ($day); the course; where it stands; when it
    was asked, answered and closes; then every question with its answer and whether the words may be quoted
    (classReviews.answers), or, where it was not answered, that it was not.
--}}
@use('App\ApiClient\ClassReviewState')
@use('App\Support\Admin\ClassReviewWords')
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" :back="$back" read-only testid="adminClassReview" id="adminClassReview">
        <dl class="mb-3" data-testid="adminClassReviewFacts">
            <dt>Written by</dt>
            <dd>@if ($review->person !== null)<x-person-link :person="$review->person" />@else{{ '—' }}@endif</dd>
            <dt>Class</dt>
            <dd>{{ $day === null ? $review->event->title : $review->event->title.', '.$day }}</dd>
            <dt>Course</dt>
            <dd>{{ $review->course->name }}</dd>
            <dt>Status</dt>
            <dd><x-status :tone="ClassReviewWords::tone($review->state)">{{ ClassReviewWords::state($review->state) }}</x-status></dd>
            <dt>Asked</dt>
            <dd><x-moment :at="$review->askedAt" /></dd>
            @if ($review->answeredAt !== null)
                <dt>Answered</dt>
                <dd><x-moment :at="$review->answeredAt" /></dd>
            @else
                <dt>Closes</dt>
                <dd class="mb-0"><x-moment :at="$review->closesAt" /></dd>
            @endif
        </dl>
        @if ($review->state === ClassReviewState::Answered)
            @include('classReviews.answers', ['review' => $review])
        @else
            <x-empty testid="adminClassReviewUnanswered">Not answered</x-empty>
        @endif
    </x-modal-page>
</x-layouts.admin>
