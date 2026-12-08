{{--
    The page a class review's link opens (App\Http\Controllers\Public\ClassReviews\ShowClassReviewLink,
    EVT-47, SEC-32), phone first, at reading width: "Review: <class>" ($title) with the class's day ($day),
    the words that say the review is confidential, then the form: each question of $review and the fixed
    question whether the words may be quoted (classReviews.questions), with the review's version tag
    ($etag), and Send review. A refusal is shown above the form in the server's words, and beside the
    question it names, with what was typed. A review sent, answered already or closed says so alone
    ($ended). A refusal of the link's exchange or read that does not end the link ($readRefusal: a server
    that is down, too many requests) is drawn alone in the server's words. The page is the link's one
    record, so its form is a page of its own (`data-mh-page`). Under it, while the review is open and unsent,
    the card Pictures from the class (classReviews.pictures): Add picture ($addPicture, $pictureKey, or
    $newPicture with script off) and Remove ($removePicture), acting in place with the link's token, each
    thumbnail read with that token at $pictureSrc; Send spends the link, so the card goes with it.
--}}
@use('App\Support\Portal\ClassReviewForm')
<x-layouts.public :title="$title" width="reading">
    <x-slot:scripts>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
        <script src="/assets/chooseFile.js?v={{ (int) filemtime(public_path('assets/chooseFile.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="$title" />
    @if ($day !== null)
        <p class="text-secondary mb-2" data-testid="classReviewLinkDay">{{ $day }}</p>
    @endif
    @if ($review !== null && $ended === null && $readRefusal === null)
        <p data-testid="classReviewConfidential">{{ $confidential }}</p>
    @endif
    <x-card title="Your review" id="classReviewLinkTitle" testid="classReviewLink">
        @if ($readRefusal !== null)
            <div data-testid="classReviewLinkReadRefused"><x-refusal :refusal="$readRefusal" /></div>
        @elseif ($ended !== null)
            <p class="mb-0" data-testid="classReviewLinkEnded">{{ $ended }}</p>
        @elseif ($review !== null)
            @if ($faults->refusalFor(ClassReviewForm::FORM) !== null)
                <div data-testid="classReviewLinkRefused"><x-refusal :refusal="$faults->refusalFor(ClassReviewForm::FORM)" /></div>
            @endif
            <form method="post" action="{{ $action }}" autocomplete="off" data-testid="classReviewLinkForm" data-mh-page>
                @csrf
                <x-record-tag :etag="$etag" />
                @include('classReviews.questions', ['review' => $review, 'faults' => $faults, 'prefix' => 'classReviewLink'])
                <x-button variant="primary" testid="classReviewLinkSend">{{ ClassReviewForm::SEND }}</x-button>
            </form>
        @endif
    </x-card>
    @if ($review !== null && $ended === null && $readRefusal === null)
        <div class="mt-3">
            @include('classReviews.pictures', ['review' => $review, 'organization' => $organization, 'open' => true, 'add' => $addPicture, 'new' => $newPicture, 'key' => $pictureKey,
                'refusal' => $pictureRefusal, 'remove' => $removePicture, 'src' => $pictureSrc])
        </div>
    @endif
</x-layouts.public>
