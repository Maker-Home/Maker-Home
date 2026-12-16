{{--
    The card Reviews on a program's page in the portal (App\Http\Controllers\Public\Classes\ShowProgram,
    EVT-47), drawn only for a person the summary of the program's reviews is given to: $summary. First the
    program's figures, counting only the classes at the minimum: each scale question's mean out of 5 and each
    Yes or No question's share of Yes, with how many answered (App\Support\Portal\SessionReviewSummaryWords).
    Then each class, newest first, with how many were asked and answered: a class under the minimum says so
    in place of its answers, and one at it lists its figures and the words written to each question of
    words. Under each class's counts and before its answers stand its pictures, approved or not, whatever its
    count of answers, each marked Waiting for approval or On the website, apart from the words. It names nobody.
--}}
@use('App\Support\Portal\SessionReviewForm')
@use('App\Support\Portal\SessionReviewSummaryWords')
@inject('reviewsTime', 'App\Services\Admin\OrganizationTime')
<x-card title="Reviews" id="programReviewsTitle" testid="programReviews" class="mb-3">
    @if (SessionReviewSummaryWords::shown($summary->figures) === [] && $summary->sessions === [])
        <x-empty testid="noProgramReviews">No reviews yet.</x-empty>
    @else
        @if (SessionReviewSummaryWords::shown($summary->figures) !== [])
            <dl class="mb-3" data-testid="programReviewFigures">
                @foreach (SessionReviewSummaryWords::shown($summary->figures) as $figure)
                    <dt>{{ $figure->text }}</dt>
                    <dd>{{ SessionReviewSummaryWords::value($figure) }} <span class="text-secondary">· {{ SessionReviewSummaryWords::answered($figure) }}</span></dd>
                @endforeach
            </dl>
        @endif
        @foreach (SessionReviewSummaryWords::classes($summary) as $reviewedClass)
            <section @class(['border-top', 'pt-3', 'mb-3' => ! $loop->last]) data-testid="programReviewClass">
                <h3 class="h4 mb-1">{{ $reviewedClass->session->title }}, {{ SessionReviewForm::day($reviewedClass->session->startsAt, $reviewsTime->zone()) }}</h3>
                <p class="text-secondary mb-2" data-testid="programReviewCounts">{{ SessionReviewSummaryWords::counts($reviewedClass) }}</p>
                @if ($reviewedClass->pictures !== [])
                    <x-gallery class="mb-2" label="Pictures from this class" testid="programReviewPictures">
                        @foreach ($reviewedClass->pictures as $picture)
                            <x-gallery.picture :picture="$picture" :alt="'Picture '.$loop->iteration" testid="programReviewPicture">
                                <span class="small text-secondary" data-testid="programReviewPictureMark">{{ SessionReviewSummaryWords::pictureMark($picture) }}</span>
                            </x-gallery.picture>
                        @endforeach
                    </x-gallery>
                @endif
                @if (! $reviewedClass->shown)
                    <p class="mb-0" data-testid="programReviewUnderMinimum">{{ SessionReviewSummaryWords::underMinimum($summary) }}</p>
                @else
                    @if (SessionReviewSummaryWords::shown($reviewedClass->figures) !== [])
                        <dl class="mb-2" data-testid="programReviewClassFigures">
                            @foreach (SessionReviewSummaryWords::shown($reviewedClass->figures) as $figure)
                                <dt>{{ $figure->text }}</dt>
                                <dd>{{ SessionReviewSummaryWords::value($figure) }} <span class="text-secondary">· {{ SessionReviewSummaryWords::answered($figure) }}</span></dd>
                            @endforeach
                        </dl>
                    @endif
                    @foreach ($reviewedClass->comments as $comment)
                        @if ($comment->words !== [])
                            <p class="fw-medium mb-1">{{ $comment->text }}</p>
                            <ul class="mb-2" data-testid="programReviewComments">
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
