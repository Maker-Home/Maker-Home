{{--
    The documents for the person (App\Http\Controllers\Portal\Documents\ShowDocuments), in one part,
    #documentsList, that every press of the page redraws in place, each of its parts drawn only where it has rows:

    - The search by title, where the page holds more than ShowDocuments::SEARCH_FROM documents and links: a
      GET form that reloads the page with the term, and Clear search while a term is set.
    - Documents for you: the documents in the menu, a table that stacks on a phone, each title a link to its
      document, for a document that is a link its address opening in a new tab with its host, and for one
      given as a PDF its file, downloaded (<x-document-link>), with when it last changed; the pager (<x-pager>) under them.
    - A card for each program the person took ($programs, App\Http\Controllers\Portal\Documents\DocumentsForYou),
      each a <details> with the program's name, the first ShowDocuments::OPEN open, every one while a term is
      set: the program's documents, with Sign it beside one still to sign, then the program's own links
      (portal.documents.carried), then each class's links under "From your class, {day}".
    - From your sessions: the links of the sessions the person took, each under its name and day.
    - The pager of the classes (<x-pager>), where the person's registrations have a next page.

    With nothing at all it says so; with nothing for a term it says that. A refusal is drawn in the API's words.
    Each link of a pager carries the term and the other list's cursor.
--}}
@use('App\Http\Controllers\Portal\Documents\ShowDocuments')
@php
    $carried = array_filter([ShowDocuments::SEARCH_FIELD => $term, ShowDocuments::CURSOR_FIELD => $cursor, ShowDocuments::CLASSES_FIELD => $classesCursor], static fn (?string $value): bool => $value !== null && $value !== '');
    $nothing = $documents === [] && $programs === [] && $sessions === [] && $refused === null && $classesRefused === null;
@endphp
<x-layouts.portal :title="ShowDocuments::TITLE">
    <x-page-header :title="ShowDocuments::TITLE">What the organization has written for its members, and what your classes gave you.</x-page-header>
    <div id="{{ ShowDocuments::LIST }}" data-mh-part>
        @if ($searchable)
            <form method="get" action="{{ route('portal.documents') }}" role="search" aria-label="Search documents" class="mb-3" data-mh-target="{{ ShowDocuments::LIST }}" data-testid="documentsSearch">
                <x-field field="find" :name="ShowDocuments::SEARCH_FIELD" id="documentsSearchTerm" label="Search by title" type="search" width="long" :value="$term" autocomplete="off" data-testid="documentsSearchTerm">
                    <x-slot:suffix><x-button variant="primary" testid="documentsSearchButton">Search</x-button></x-slot:suffix>
                </x-field>
                @if ($term !== '')
                    <a class="d-inline-block mt-2" href="{{ route('portal.documents') }}" data-mh-target="{{ ShowDocuments::LIST }}" data-testid="documentsSearchClear">Clear search</a>
                @endif
            </form>
        @endif

        @if ($nothing && $term !== '')
            <x-empty icon="search" testid="noMatch">Nothing matches “{{ $term }}”.</x-empty>
        @elseif ($nothing || $documents !== [] || $refused !== null)
            <x-card title="Documents for you" id="pagesTitle" testid="pages" class="mb-3" flush>
                @if ($refused !== null)
                    <div class="card-body"><x-refusal :refusal="$refused" /></div>
                @elseif ($documents === [])
                    <div class="card-body"><x-empty icon="inbox" testid="noPages">No document yet.</x-empty></div>
                @else
                    <x-table :headings="['Document', 'Last updated']" label="Documents for you">
                        @foreach ($documents as $heading)
                            <tr data-testid="pageLine">
                                <td><x-document-link :title="$heading->title" :address="$heading->linkUrl" :pdf="\App\Support\Portal\VersionPdf::ofCurrent($heading)" testid="pageLink"><a href="{{ route('portal.documents.show', ['documentId' => $heading->id]) }}">{{ $heading->title }}</a></x-document-link></td>
                                <td><x-moment :at="$heading->changedAt" day /></td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <x-pager :cursor="$nextCursor" :name="ShowDocuments::CURSOR_FIELD" :filters="array_keys($carried)" :target="ShowDocuments::LIST" label="Pages of the documents" footer />
            </x-card>
        @endif

        @foreach ($programs as $program)
            <details class="card mb-3 mh-program-card" data-testid="programCard" @if ($term !== '' || $loop->index < ShowDocuments::OPEN) open @endif>
                <summary class="card-header">
                    <h2 class="card-title">{{ $program['name'] }}</h2>
                    <x-icon name="chevron-down" />
                </summary>
                <div class="card-body">
                    @include('portal.documents.carried', ['documents' => $program['documents'], 'programLinks' => $program['programLinks'], 'links' => [], 'heading' => null, 'toSign' => $program['toSign'], 'started' => true, 'testid' => 'programDocuments'])
                    @foreach ($program['classes'] as $class)
                        @include('portal.documents.carried', ['documents' => [], 'links' => $class['links'], 'heading' => $class['heading'], 'toSign' => [], 'testid' => 'classLinks'])
                    @endforeach
                </div>
            </details>
        @endforeach

        @if ($sessions !== [])
            <x-card title="From your sessions" id="eventsTitle" testid="eventLinks" class="mb-3">
                @foreach ($sessions as $session)
                    @include('portal.documents.carried', ['documents' => [], 'links' => $session['links'], 'heading' => $session['heading'], 'toSign' => [], 'testid' => 'eventLinksOf'])
                @endforeach
            </x-card>
        @endif

        @if ($classesRefused !== null)
            <div class="mb-3" data-testid="classesRefused"><x-refusal :refusal="$classesRefused" /></div>
        @endif
        <x-pager :cursor="$olderCursor" :name="ShowDocuments::CLASSES_FIELD" :filters="array_keys($carried)" :target="ShowDocuments::LIST" label="Pages of your classes" />
    </div>
</x-layouts.portal>
