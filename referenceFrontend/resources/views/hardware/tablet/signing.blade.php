{{--
    A document to sign at a check-in tablet (App\Http\Controllers\Hardware\Tablet\ShowTabletSigning,
    docs/design.md HW-11, AGR-6, AGR-8): the frontend's one signing page (public.signing.body), its forms
    and a person under 18's two parts as they are, in the tablet's own frame: on the page shell as a kiosk,
    with no menu and nothing a touch could follow, a link in the document's text drawn as its text alone
    ($textLinks). Under it Cancel ($cancel), a page of its own that forgets the code and goes back to
    check-in, which public/assets/parts.js sends by itself once the page has had nothing typed or
    pressed for $idleSeconds (data-mh-idle-send), a wait that does not run while the page is hidden (the
    agreement's PDF open in the device's viewer) and starts again when it is shown, or once the page has
    been hidden for $hiddenSeconds in one stretch (data-mh-idle-hidden). Each time the page becomes hidden
    the script sends $hiddenMark once (data-mh-idle-hidden-mark), which keeps the code $hiddenSeconds from
    the first mark of that stretch. Last the line that the page goes back by itself, which reads the page
    again every $readAgain seconds (TabletSigningPlace::WAIT): each read keeps the code, and once the code
    is forgotten the read is answered with check-in's address, which the browser then loads whole. The
    line's words ($goesBack) say where the page goes: back to check-in, or, for a scan to sign, that it
    closes.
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
