{{--
    The person's page of their review (App\Http\Controllers\Portal\Reviews\ShowSessionReview, EVT-47),
    at reading width: "Review: <class>" ($title) with the class's day ($day) and the words that say the
    review is confidential ($confidential), then one card, the part ShowSessionReview::CARD. While the review is open ($open)
    it holds the form, the same as the page its link opens (sessionReviews.questions), with $etag and Send
    review, acting in place; a refusal stands above it in the server's words and beside the question it
    names, with what was typed. Once sent, each question with its answer (sessionReviews.answers) and, where
    the words may be quoted, Withdraw permission to quote behind an "are you sure" box that says it can't
    be undone, acting in place, its refusal drawn in the card. Once it closed unanswered, the day it
    closed ($closedWords). Under it the card Pictures from the class (sessionReviews.pictures): Add picture while
    the review is open to pictures, answered or not ($picturesOpen), opening its form ($newPicture) in the modal,
    and Remove on each picture at any time ($removePicture), acting in place, its refusal drawn in the card
    ($pictureRefusal).
--}}
@use('App\ApiClient\SessionReviewState')
@use('App\Http\Controllers\Portal\Reviews\ShowSessionReview')
@use('App\Support\Portal\SessionReviewForm')
<x-layouts.portal :title="$title" width="reading">
    <x-page-header :title="$title" />
    @if ($day !== null)
        <p class="text-secondary mb-2" data-testid="sessionReviewDay">{{ $day }}</p>
    @endif
    <p data-testid="sessionReviewConfidential">{{ $confidential }}</p>
    <x-card title="Your review" id="sessionReviewTitle" part="sessionReviewCard" testid="sessionReview">
        @if ($faults->refusalFor(SessionReviewForm::FORM) !== null)
            <div data-testid="sessionReviewRefused"><x-refusal :refusal="$faults->refusalFor(SessionReviewForm::FORM)" /></div>
        @endif
        @if ($faults->refusalFor(ShowSessionReview::QUOTE_FORM) !== null)
            <div data-testid="sessionReviewQuoteRefused"><x-refusal :refusal="$faults->refusalFor(ShowSessionReview::QUOTE_FORM)" /></div>
        @endif
        @if ($open)
            <form method="post" action="{{ $send }}" autocomplete="off" data-testid="sessionReviewForm" data-mh-target="{{ \App\Http\Controllers\Portal\Reviews\ShowSessionReview::CARD }}">
                @csrf
                <x-record-tag :etag="$etag" />
                @include('reviews.questions', ['review' => $review, 'faults' => $faults, 'prefix' => 'sessionReview'])
                <x-button variant="primary" testid="sessionReviewSend">{{ SessionReviewForm::SEND }}</x-button>
            </form>
        @elseif ($review->state === SessionReviewState::Answered)
            <p data-testid="sessionReviewSent">{{ SessionReviewForm::SENT_WORDS }}</p>
            @include('reviews.answers', ['review' => $review])
            @if ($review->quotable === true)
                <div class="mt-3">
                    <x-confirm-action id="withdrawQuote" testid="withdrawQuote" label="Withdraw permission to quote" title="Withdraw permission to quote?" confirm="Withdraw"
                                      method="patch" :action="$withdraw" small :target="\App\Http\Controllers\Portal\Reviews\ShowSessionReview::CARD"
                                      :etag="\App\Support\Admin\RecordTags::forForm(request(), ShowSessionReview::QUOTE_FORM, $review->etag)">
                        <p class="mb-0">{{ ShowSessionReview::WITHDRAW_WORDS }}</p>
                    </x-confirm-action>
                </div>
            @endif
        @else
            <p class="mb-0" data-testid="sessionReviewClosed">{{ $closedWords }}</p>
        @endif
    </x-card>
    <div class="mt-3">
        @include('reviews.pictures', ['review' => $review, 'organization' => $organization, 'open' => $picturesOpen, 'new' => $newPicture,
            'refusal' => $pictureRefusal, 'remove' => $removePicture, 'src' => null])
    </div>
</x-layouts.portal>
