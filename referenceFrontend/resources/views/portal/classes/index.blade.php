{{--
    The page of classes (App\Http\Controllers\Portal\Classes\ShowClasses, EVT-17, POR-8): the catalog of the
    classes a person can come to, as the visitor's Classes page draws it without the search by name, the whole
    width.

    The head has two buttons: Interested in teaching, a plain link to the Teaching page (POR-12), and Suggest a
    class, the soft button that opens its form ($suggest) in the modal.

    The catalog is one part (ShowClasses::CATALOG), which a view and a chip each redraw in place: the bar
    (public.classes.bar, without its search), Views, All classes or Coming up; then, where the programs could
    be read, the chips and the groups (public.classes.groups), A to Z and "Other classes" last, each program a
    card (portal.classes.card) in the kit's grid. Where none is listed, "No classes to show", and where the
    address narrows them to none, "No results." with Show all classes. A refusal of the programs
    ($programsRefused) is drawn in place of the groups, in the server's words.

    Every press acts in place (public/assets/parts.js). A program's page and Suggest a class, each opened in
    the modal, redraw the catalog, whose cards say whether the person is interested.
--}}
@use('App\Http\Controllers\Portal\Classes\ShowClasses')
<x-layouts.portal :title="ShowClasses::TITLE">
    <x-page-header :title="ShowClasses::TITLE">
        <x-slot:actions>
            <x-button :href="route('portal.teaching')" testid="interestedInTeaching">Interested in teaching</x-button>
            <x-button variant="soft" :href="$suggest" modal :target="\App\Http\Controllers\Portal\Classes\ShowClasses::CATALOG" testid="suggestClassOpen">Suggest a class</x-button>
        </x-slot:actions>
    </x-page-header>

    <div id="classPrograms" class="mh-classes" data-mh-part>
        @include('public.classes.bar', ['part' => ShowClasses::CATALOG, 'search' => false])
        @if ($programsRefused !== null)
            <x-refusal :refusal="$programsRefused" />
        @else
            @include('public.classes.groups', ['part' => ShowClasses::CATALOG, 'cardView' => 'portal.classes.card', 'more' => false])
        @endif
    </div>
</x-layouts.portal>
