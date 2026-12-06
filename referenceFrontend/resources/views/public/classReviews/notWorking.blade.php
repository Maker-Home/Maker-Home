{{--
    The page a class review's link leads to when it no longer stands
    (App\Http\Controllers\Public\ClassReviews\ShowClassReviewLinkNotWorking, EVT-47, SEC-32): that the link
    can't be used any more, and the way to sign in to the person's registrations, where a review they sent
    is read back.
--}}
@use('App\Http\Controllers\Public\ClassReviews\ShowClassReviewLinkNotWorking')
<x-layouts.public title="Review" width="reading">
    <x-page-header title="Review" />
    <x-card title="What you can do" id="classReviewNotWorkingTitle" testid="classReviewLinkNotWorking">
        <p data-testid="classReviewLinkNotWorkingWords">{{ ShowClassReviewLinkNotWorking::WORDS }}</p>
        <x-button variant="primary" :href="route('signIn.start', ['returnTo' => '/portal/registrations'])" testid="classReviewLinkSignIn">Sign in</x-button>
    </x-card>
</x-layouts.public>
