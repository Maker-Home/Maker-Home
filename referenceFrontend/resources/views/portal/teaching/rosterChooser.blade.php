{{--
    Which roster to open (App\Http\Controllers\Portal\Teaching\ShowRosterChooser, POR-22, POR-12). Roster in
    the Utilities card opens it in a modal, by the element marked data-mh-modal-body; with script off it is a
    page of its own, with a way back ($back). $classes are the classes the person teaches, as the page of
    classes lists them, each a link to its roster with its title, when and where, and its counts; a class
    closed to its instructors says so and is not a link. For none, "No classes to teach"; $refusal is the
    list refused, in the server's words.
--}}
<x-layouts.portal :title="$title" width="reading">
    <section class="mh-modal-page" data-mh-modal-body data-mh-modal-title="{{ $title }}" data-mh-modal-title-id="rosterChooserTitle" aria-labelledby="rosterChooserTitle" data-testid="rosterChooser">
        <header class="mh-modal__header">
            <h1 class="mh-modal__title" id="rosterChooserTitle">{{ $title }}</h1>
        </header>
        <div class="mh-modal__answer">
            @if ($refusal !== null)
                <x-refusal :refusal="$refusal" />
            @elseif ($classes === [])
                <x-empty icon="calendar-event" testid="nothingToTeach">No classes to teach</x-empty>
            @else
                <div class="list-group">
                    @foreach ($classes as $class)
                        @if ($class->closed !== null)
                            <div class="list-group-item" data-testid="rosterChoiceClosed">
                                <span class="d-block fw-bold">{{ $class->title }}</span>
                                <span class="d-block text-secondary">{{ $class->whenAndWhere() }}</span>
                                <span class="d-block">{{ $class->closed }}</span>
                            </div>
                        @else
                            <a class="list-group-item list-group-item-action" href="{{ $class->href }}" data-testid="rosterChoice">
                                <span class="d-block fw-bold">{{ $class->title }}</span>
                                <span class="d-block text-secondary">{{ $class->whenAndWhere() }}</span>
                                @if ($class->counts !== null)
                                    <span class="d-block">{{ $class->counts }}</span>
                                @endif
                            </a>
                        @endif
                    @endforeach
                </div>
            @endif
        </div>
        <footer class="mh-modal__actions">
            <a class="btn btn-outline-secondary" href="{{ $back }}" data-mh-modal-close>Close</a>
        </footer>
    </section>
</x-layouts.portal>
