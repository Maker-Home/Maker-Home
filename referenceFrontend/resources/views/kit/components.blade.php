{{--
    The component pages' overview (App\Http\Controllers\Kit\ShowComponents), in the layout of the face
    $face names (App\Support\Admin\Face): the page head with the links to the other layouts and shells,
    then the two indexes, the kit's components and the theme's elements (kit/overview.blade.php), which the
    same page in the kit's own shell draws too. Each group's entries stand on the group's page, which the
    browser tests hold to the project's needs (docs/design.md D168).
--}}
<x-layouts.face :face="$face" title="Frontend components">
    <x-page-header title="Frontend components" :back="route('public.home')" back-label="Home">
        Every part a page is built from: the kit's components, then the theme's elements under them.
        <x-slot:actions>
            @include('kit.layouts', ['shown' => $face->value])
        </x-slot:actions>
    </x-page-header>
    @include('kit.overview', ['linkFace' => $face === \App\Support\Admin\Face::Public ? null : $face->value])
</x-layouts.face>
