{{--
    A program's one page (App\Http\Controllers\Public\Classes\ShowProgram, POR-8, EVT-17), a page of its own,
    never opened in the modal: in the member's layout for a person signed in ($signedIn), and in the public
    layout for a visitor, under the organization's name, with a sign-in that comes back here
    ($signInReturnTo). The page itself is public/classes/programPage.blade.php, the same in both. For a
    visitor its head carries the page's canonical address and a sentence of its description ($canonical,
    $description, POR-24) and its Open Graph tags (public/classes/openGraph.blade.php).
--}}
@if ($signedIn)
    <x-layouts.portal :title="$program->name">
        @include('public.classes.programPage')
    </x-layouts.portal>
@else
    <x-layouts.public :title="$program->name" :site-name="$organizationName" :sign-in-return-to="$signInReturnTo" :canonical="$canonical" :description="$description">
        <x-slot:head>@include('public.classes.openGraph')</x-slot:head>
        @include('public.classes.programPage')
    </x-layouts.public>
@endif
