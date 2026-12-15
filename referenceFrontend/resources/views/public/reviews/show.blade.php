{{--
    The page a session review's link opens (App\Http\Controllers\Public\Reviews\ShowSessionReviewLink,
    EVT-47, SEC-32), phone first, at reading width: "Review: <class>" ($title) with the class's day ($day),
    the words that say the review is confidential, then the form: each question of $review and the fixed
    question whether the words may be quoted (sessionReviews.questions), with the review's version tag
    ($etag), and Send review. A refusal is shown above the form in the server's words, and beside the
    question it names, with what was typed. A review sent, answered already or closed says so alone
    ($ended). A refusal of the link's exchange or read that does not end the link ($readRefusal: a server
    that is down, too many requests) is drawn alone in the server's words. The page is the link's one
    record, so its form is a page of its own (`data-mh-page`). Under it, while the review is open and unsent,
    the card Pictures from the class (sessionReviews.pictures): Add picture, which opens its form
    ($newPicture) in the modal, and Remove ($removePicture), acting in place, each with the link's token, each
    thumbnail read with that token at $pictureSrc; Send spends the link, so the card goes with it.
--}}
@use('App\Support\Portal\SessionReviewForm')
<x-layouts.public :title="$title" width="reading">
    <x-page-header :title="$title" />
    @if ($day !== null)
        <p class="text-secondary mb-2" data-testid="sessionReviewLinkDay">{{ $day }}</p>
    @endif
    @if ($review !== null && $ended === null && $readRefusal === null)
        <p data-testid="sessionReviewConfidential">{{ $confidential }}</p>
    @endif
    <x-card title="Your review" id="sessionReviewLinkTitle" testid="sessionReviewLink">
        @if ($readRefusal !== null)
            <div data-testid="sessionReviewLinkReadRefused"><x-refusal :refusal="$readRefusal" /></div>
        @elseif ($ended !== null)
            <p class="mb-0" data-testid="sessionReviewLinkEnded">{{ $ended }}</p>
        @elseif ($review !== null)
            @if ($faults->refusalFor(SessionReviewForm::FORM) !== null)
                <div data-testid="sessionReviewLinkRefused"><x-refusal :refusal="$faults->refusalFor(SessionReviewForm::FORM)" /></div>
            @endif
            <form method="post" action="{{ $action }}" autocomplete="off" data-testid="sessionReviewLinkForm" data-mh-page>
                @csrf
                <x-record-tag :etag="$etag" />
                @include('reviews.questions', ['review' => $review, 'faults' => $faults, 'prefix' => 'sessionReviewLink'])
                <x-button variant="primary" testid="sessionReviewLinkSend">{{ SessionReviewForm::SEND }}</x-button>
            </form>
        @endif
    </x-card>
    @if ($review !== null && $ended === null && $readRefusal === null)
        <div class="mt-3">
            @include('reviews.pictures', ['review' => $review, 'organization' => $organization, 'open' => true, 'new' => $newPicture,
                'refusal' => $pictureRefusal, 'remove' => $removePicture, 'src' => $pictureSrc])
        </div>
    @endif
</x-layouts.public>
