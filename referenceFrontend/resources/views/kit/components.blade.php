{{--
    The component page (App\Http\Controllers\Kit\ShowComponents): each part of the kit a MakerHome page
    uses, in the layout of the face $face names, with no style attribute and no script of its own. A
    part added here is one the browser tests then hold to the project's needs (docs/design.md D168). The
    parts are kit/parts.blade.php, which the same page in the kit's own shell draws too.
--}}
<x-dynamic-component :component="'layouts.'.$face" title="Components">
    <x-page-header title="Components" :back="route('public.home')" back-label="Home">
        The parts of the kit the pages are built from, in the {{ $face }} layout.
        <x-slot:actions>
            @include('kit.layouts', ['shown' => $face])
        </x-slot:actions>
    </x-page-header>
    @include('kit.parts')
</x-dynamic-component>
