{{--
    The person's page of their review (App\Http\Controllers\Portal\ClassReviews\ShowClassReview, EVT-47),
    at reading width: "Review: <class>" ($title) with the class's day ($day) and the words that say the
    review is confidential ($confidential), then one card, the part ShowClassReview::CARD. While the review is open ($open)
    it holds the form, the same as the page its link opens (classReviews.questions), with $etag and Send
    review, acting in place; a refusal stands above it in the server's words and beside the question it
    names, with what was typed. Once sent, each question with its answer (classReviews.answers) and, where
    the words may be quoted, Withdraw permission to quote behind an "are you sure" box that says it can't
    be undone, acting in place, its refusal drawn in the card. Once it closed unanswered, the day it
    closed ($closedWords). Under it the card Pictures from the class (classReviews.pictures): Add picture while
    the review is open to pictures, answered or not ($picturesOpen), sending to $addPicture with $pictureKey, or
    opening $newPicture with script off, and Remove on each picture at any time ($removePicture), each acting in
    place, a refusal drawn in the card ($pictureRefusal). camera.js and chooseFile.js are loaded for Add.
--}}
@use('App\ApiClient\ClassReviewState')
@use('App\Http\Controllers\Portal\ClassReviews\ShowClassReview')
@use('App\Support\Portal\ClassReviewForm')
<x-layouts.portal :title="$title" width="reading">
    <x-slot:scripts>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
        <script src="/assets/chooseFile.js?v={{ (int) filemtime(public_path('assets/chooseFile.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="$title" />
    @if ($day !== null)
        <p class="text-secondary mb-2" data-testid="classReviewDay">{{ $day }}</p>
    @endif
    <p data-testid="classReviewConfidential">{{ $confidential }}</p>
    <x-card title="Your review" id="classReviewTitle" part="classReviewCard" testid="classReview">
        @if ($faults->refusalFor(ClassReviewForm::FORM) !== null)
            <div data-testid="classReviewRefused"><x-refusal :refusal="$faults->refusalFor(ClassReviewForm::FORM)" /></div>
        @endif
        @if ($faults->refusalFor(ShowClassReview::QUOTE_FORM) !== null)
            <div data-testid="classReviewQuoteRefused"><x-refusal :refusal="$faults->refusalFor(ShowClassReview::QUOTE_FORM)" /></div>
        @endif
        @if ($open)
            <form method="post" action="{{ $send }}" autocomplete="off" data-testid="classReviewForm" data-mh-target="{{ \App\Http\Controllers\Portal\ClassReviews\ShowClassReview::CARD }}">
                @csrf
                <x-record-tag :etag="$etag" />
                @include('classReviews.questions', ['review' => $review, 'faults' => $faults, 'prefix' => 'classReview'])
                <x-button variant="primary" testid="classReviewSend">{{ ClassReviewForm::SEND }}</x-button>
            </form>
        @elseif ($review->state === ClassReviewState::Answered)
            <p data-testid="classReviewSent">{{ ClassReviewForm::SENT_WORDS }}</p>
            @include('classReviews.answers', ['review' => $review])
            @if ($review->quotable === true)
                <div class="mt-3">
                    <x-confirm-action id="withdrawQuote" testid="withdrawQuote" label="Withdraw permission to quote" title="Withdraw permission to quote?" confirm="Withdraw"
                                      method="patch" :action="$withdraw" small :target="\App\Http\Controllers\Portal\ClassReviews\ShowClassReview::CARD"
                                      :etag="\App\Support\Admin\RecordTags::forForm(request(), ShowClassReview::QUOTE_FORM, $review->etag)">
                        <p class="mb-0">{{ ShowClassReview::WITHDRAW_WORDS }}</p>
                    </x-confirm-action>
                </div>
            @endif
        @else
            <p class="mb-0" data-testid="classReviewClosed">{{ $closedWords }}</p>
        @endif
    </x-card>
    <div class="mt-3">
        @include('classReviews.pictures', ['review' => $review, 'organization' => $organization, 'open' => $picturesOpen, 'add' => $addPicture, 'new' => $newPicture, 'key' => $pictureKey,
            'refusal' => $pictureRefusal, 'remove' => $removePicture, 'src' => null])
    </div>
</x-layouts.portal>
