{{--
    The card Reviews on a course's page in the portal (App\Http\Controllers\Portal\Classes\ShowCourse,
    EVT-47), drawn only for a person the summary of the course's reviews is given to: $summary. First the
    course's figures, counting only the classes at the minimum: each scale question's mean out of 5 and each
    Yes or No question's share of Yes, with how many answered (App\Support\Portal\ClassReviewSummaryWords).
    Then each class, newest first, with how many were asked and answered: a class under the minimum says so
    in place of its answers, and one at it lists its figures and the words written to each question of
    words. Under each class's counts and before its answers stand its pictures, approved or not, whatever its
    count of answers, each marked Waiting for approval or On the website, apart from the words. It names nobody.
--}}
@use('App\Support\Portal\ClassReviewForm')
@use('App\Support\Portal\ClassReviewSummaryWords')
@inject('reviewsTime', 'App\Services\Admin\OrganizationTime')
<x-card title="Reviews" id="courseReviewsTitle" testid="courseReviews" class="mb-3">
    @if (ClassReviewSummaryWords::shown($summary->figures) === [] && $summary->classes === [])
        <x-empty testid="noCourseReviews">No reviews yet.</x-empty>
    @else
        @if (ClassReviewSummaryWords::shown($summary->figures) !== [])
            <dl class="mb-3" data-testid="courseReviewFigures">
                @foreach (ClassReviewSummaryWords::shown($summary->figures) as $figure)
                    <dt>{{ $figure->text }}</dt>
                    <dd>{{ ClassReviewSummaryWords::value($figure) }} <span class="text-secondary">· {{ ClassReviewSummaryWords::answered($figure) }}</span></dd>
                @endforeach
            </dl>
        @endif
        @foreach (ClassReviewSummaryWords::classes($summary) as $reviewedClass)
            <section @class(['border-top', 'pt-3', 'mb-3' => ! $loop->last]) data-testid="courseReviewClass">
                <h3 class="h4 mb-1">{{ $reviewedClass->event->title }}@if ($reviewedClass->event->startsAt !== null), {{ ClassReviewForm::day($reviewedClass->event->startsAt, $reviewsTime->zone()) }}@endif</h3>
                <p class="text-secondary mb-2" data-testid="courseReviewCounts">{{ ClassReviewSummaryWords::counts($reviewedClass) }}</p>
                @if ($reviewedClass->pictures !== [])
                    <x-gallery class="mb-2" label="Pictures from this class" testid="courseReviewPictures">
                        @foreach ($reviewedClass->pictures as $picture)
                            <x-gallery.picture :picture="$picture" :alt="'Picture '.$loop->iteration" testid="courseReviewPicture">
                                <span class="small text-secondary" data-testid="courseReviewPictureMark">{{ ClassReviewSummaryWords::pictureMark($picture) }}</span>
                            </x-gallery.picture>
                        @endforeach
                    </x-gallery>
                @endif
                @if (! $reviewedClass->shown)
                    <p class="mb-0" data-testid="courseReviewUnderMinimum">{{ ClassReviewSummaryWords::underMinimum($summary) }}</p>
                @else
                    @if (ClassReviewSummaryWords::shown($reviewedClass->figures) !== [])
                        <dl class="mb-2" data-testid="courseReviewClassFigures">
                            @foreach (ClassReviewSummaryWords::shown($reviewedClass->figures) as $figure)
                                <dt>{{ $figure->text }}</dt>
                                <dd>{{ ClassReviewSummaryWords::value($figure) }} <span class="text-secondary">· {{ ClassReviewSummaryWords::answered($figure) }}</span></dd>
                            @endforeach
                        </dl>
                    @endif
                    @foreach ($reviewedClass->comments as $comment)
                        @if ($comment->words !== [])
                            <p class="fw-medium mb-1">{{ $comment->text }}</p>
                            <ul class="mb-2" data-testid="courseReviewComments">
                                @foreach ($comment->words as $words)
                                    <li class="mh-message-text">{{ $words }}</li>
                                @endforeach
                            </ul>
                        @endif
                    @endforeach
                @endif
            </section>
        @endforeach
    @endif
</x-card>
