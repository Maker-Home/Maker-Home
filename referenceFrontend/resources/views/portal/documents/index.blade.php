{{--
    The documents for the person (App\Http\Controllers\Portal\Documents\ShowDocuments), in one part,
    #documentsList, that every press of the page redraws in place, each of its parts drawn only where it has rows:

    - The search by title, where the page holds more than ShowDocuments::SEARCH_FROM documents and links: a
      GET form that reloads the page with the term, and Clear search while a term is set.
    - Documents for you: the documents in the menu, a table that stacks on a phone, each title a link to its
      document, or for a document that is a link its address opening in a new tab with its host
      (<x-external-link>), with when it last changed; Show more documents where the list has a next page.
    - A card for each course the person took ($courses, App\Http\Controllers\Portal\Documents\DocumentsForYou),
      each a <details> with the course's name, the first ShowDocuments::OPEN open, every one while a term is
      set: the course's documents, with Sign it beside one still to sign (portal.documents.carried), then
      each class's links under "From your class, {day}".
    - From your events: the links of the general events the person took, each under its name and day.
    - Show older classes, where the person's registrations have a next page.

    With nothing at all it says so; with nothing for a term it says that. A refusal is drawn in the API's words.
    Each link of a pager carries the term and the other list's cursor.
--}}
@use('App\Http\Controllers\Portal\Documents\ShowDocuments')
@use('App\Support\Admin\MembershipWords')
@php
    $carried = array_filter([ShowDocuments::SEARCH_FIELD => $term, ShowDocuments::CURSOR_FIELD => $cursor, ShowDocuments::CLASSES_FIELD => $classesCursor], static fn (?string $value): bool => $value !== null && $value !== '');
    $nothing = $documents === [] && $courses === [] && $events === [] && $refused === null && $classesRefused === null;
@endphp
<x-layouts.portal :title="ShowDocuments::TITLE">
    <x-page-header :title="ShowDocuments::TITLE">What the organization has written for its members, and what your classes gave you.</x-page-header>
    <div id="{{ ShowDocuments::LIST }}" data-mh-part>
        @if ($searchable)
            <form method="get" action="{{ route('portal.documents') }}" role="search" aria-label="Search documents" class="mb-3" data-mh-target="{{ ShowDocuments::LIST }}" data-testid="documentsSearch">
                <label class="form-label" for="documentsSearchTerm">Search by title</label>
                <div class="input-group">
                    <input type="search" class="form-control" id="documentsSearchTerm" name="{{ ShowDocuments::SEARCH_FIELD }}" value="{{ $term }}" autocomplete="off" data-testid="documentsSearchTerm">
                    <button type="submit" class="btn btn-primary" data-testid="documentsSearchButton">Search</button>
                </div>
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
                                <td><x-external-link :title="$heading->title" :address="$heading->linkAddress" testid="pageLink"><a href="{{ route('portal.documents.show', ['documentId' => $heading->id]) }}">{{ $heading->title }}</a></x-external-link></td>
                                <td>{{ MembershipWords::day($heading->changedAt->format('Y-m-d')) }}</td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                @if ($nextCursor !== null)
                    <div class="card-footer">
                        <a href="{{ route('portal.documents', [...$carried, ShowDocuments::CURSOR_FIELD => $nextCursor]) }}" data-mh-target="{{ ShowDocuments::LIST }}" data-testid="morePages">Show more documents</a>
                    </div>
                @endif
            </x-card>
        @endif

        @foreach ($courses as $course)
            <details class="card mb-3 mh-course-card" data-testid="courseCard" @if ($term !== '' || $loop->index < ShowDocuments::OPEN) open @endif>
                <summary class="card-header">
                    <h2 class="card-title">{{ $course['name'] }}</h2>
                    <x-icon name="chevron-down" />
                </summary>
                <div class="card-body">
                    @include('portal.documents.carried', ['documents' => $course['documents'], 'links' => [], 'heading' => null, 'toSign' => $course['toSign'], 'started' => true, 'testid' => 'courseDocuments'])
                    @foreach ($course['classes'] as $class)
                        @include('portal.documents.carried', ['documents' => [], 'links' => $class['links'], 'heading' => $class['heading'], 'toSign' => [], 'testid' => 'classLinks'])
                    @endforeach
                </div>
            </details>
        @endforeach

        @if ($events !== [])
            <x-card title="From your events" id="eventsTitle" testid="eventLinks" class="mb-3">
                @foreach ($events as $event)
                    @include('portal.documents.carried', ['documents' => [], 'links' => $event['links'], 'heading' => $event['heading'], 'toSign' => [], 'testid' => 'eventLinksOf'])
                @endforeach
            </x-card>
        @endif

        @if ($classesRefused !== null)
            <div class="mb-3" data-testid="classesRefused"><x-refusal :refusal="$classesRefused" /></div>
        @endif
        @if ($olderCursor !== null)
            <p><a href="{{ route('portal.documents', [...$carried, ShowDocuments::CLASSES_FIELD => $olderCursor]) }}" data-mh-target="{{ ShowDocuments::LIST }}" data-testid="olderClasses">Show older classes</a></p>
        @endif
    </div>
</x-layouts.portal>
