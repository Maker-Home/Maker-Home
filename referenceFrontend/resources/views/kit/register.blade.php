{{--
    The registration panel with sample words (App\Http\Controllers\Kit\ShowRegisterParts), in the layout of
    the face $face names (App\Support\Admin\Face): the samples of kit/registerParts.blade.php, whose
    member's side signs in and comes back here. $components is the component page in the same face.
--}}
<x-layouts.face :face="$face" title="Registration panel parts">
    <x-page-header title="Registration panel parts" :back="$components" back-label="Frontend components">
        The registration panel, with sample words.
    </x-page-header>

    <section class="mh-kit-part" aria-labelledby="registerPartsTitle" data-testid="registerPanel">
        <h2 class="mh-kit-part__title" id="registerPartsTitle">The registration panel</h2>
        @include('kit.registerParts')
    </section>
</x-layouts.face>
