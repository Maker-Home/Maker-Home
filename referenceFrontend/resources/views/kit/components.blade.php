{{--
    The overview of Frontend components (App\Http\Controllers\Kit\ShowComponents), in the reference's own
    layout (<x-layouts.reference>): the page head, then the two indexes, the kit's components and the
    theme's elements (kit/overview.blade.php), which the same page in the kit's own shell draws too. Each
    group's entries stand on the group's page, which the browser tests hold to the project's needs
    (docs/design.md D168).
--}}
<x-layouts.reference title="Frontend components">
    <x-page-header title="Frontend components">
        Every part a page is built from: the kit's components, then the theme's elements under them.
    </x-page-header>
    @include('kit.overview')
</x-layouts.reference>
