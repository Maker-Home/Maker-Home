{{--
    A document to sign at a check-in tablet, for the person at it: the frontend's one signing page in the
    tablet's frame, a link in the document's text drawn as its text alone ($textLinks), Cancel ($cancel),
    which the page sends by itself after $idleSeconds untouched, not counted while the page is hidden, or
    after $hiddenSeconds hidden in one stretch, the mark $hiddenMark the script sends when the page becomes
    hidden, and the line ($goesBack) that reads the page again every $readAgain seconds and says where the
    page goes by itself (HW-11, AGR-6, AGR-8).
--}}
@use('App\Support\Hardware\TabletWords')
<x-layouts.page :title="$heading['title']" :site-name="$siteName" :organization-logo="$organizationLogo" width="reading" kiosk>
    @include('public.signing.body')
    <form method="post" action="{{ $cancel }}" class="mt-3" data-mh-page data-mh-idle-send="{{ $idleSeconds }}" data-mh-idle-hidden="{{ $hiddenSeconds }}" data-mh-idle-hidden-mark="{{ $hiddenMark }}" data-testid="tabletSigningCancel">
        @csrf
        @method('DELETE')
        <x-button class="btn-lg w-100">{{ TabletWords::CANCEL }}</x-button>
    </form>
    <p id="tabletSigningWait" class="text-secondary mt-3 mb-0" data-mh-part data-mh-read-again="{{ $readAgain }}" data-testid="tabletSigningWait">{{ $goesBack }}</p>
</x-layouts.page>
