{{--
    The documents and links for the person (App\Http\Controllers\Portal\Documents\ShowDocuments), in one part,
    #documentsList, that every press of the page redraws in place:

    - The search by title, where the groups hold more than ShowDocuments::SEARCH_FROM items: a GET form that
      reloads the page with the term, and Clear search while a term is set.
    - One list under a heading for each area ($groups, App\Http\Controllers\Portal\Documents\DocumentsByArea),
      the organization's own group first, an area only where it has rows: under each, its documents by title and
      then its links by title, each drawn as portal.documents.carried draws one, with Sign it beside a document
      a registration names as still the person's to sign ($toSign).
    - Show older, where the person's registrations go on: it reloads the page with one page more of them, in
      place, and the groups grow.

    With nothing at all it says so; with nothing for a term it says that. A refusal is drawn in the API's words.
--}}
@use('App\Http\Controllers\Portal\Documents\ShowDocuments')
<x-layouts.portal :title="ShowDocuments::TITLE">
    <x-page-header :title="ShowDocuments::TITLE">What the organization has written for you, and what your certifications and classes gave you.</x-page-header>
    <div id="{{ ShowDocuments::LIST }}" data-mh-part>
        @if ($searchable)
            <form method="get" action="{{ route('portal.documents') }}" role="search" aria-label="Search documents and links" class="mb-3" data-mh-target="{{ ShowDocuments::LIST }}" data-testid="documentsSearch">
                <x-field field="find" :name="ShowDocuments::SEARCH_FIELD" id="documentsSearchTerm" label="Search by title" type="search" width="long" :value="$term" autocomplete="off" data-testid="documentsSearchTerm">
                    <x-slot:suffix><x-button variant="primary" testid="documentsSearchButton">Search</x-button></x-slot:suffix>
                </x-field>
                @if ($term !== '')
                    <a class="d-inline-block mt-2" href="{{ route('portal.documents') }}" data-mh-target="{{ ShowDocuments::LIST }}" data-testid="documentsSearchClear">Clear search</a>
                @endif
            </form>
        @endif

        @foreach ($refusals as $refusal)
            <div class="mb-3" data-testid="documentsRefused"><x-refusal :refusal="$refusal" /></div>
        @endforeach

        @if ($groups === [] && $term !== '')
            <x-empty icon="search" testid="noMatch">Nothing matches “{{ $term }}”.</x-empty>
        @elseif ($groups === [] && $refusals === [])
            <x-empty icon="inbox" testid="noPages">No document yet.</x-empty>
        @endif

        @foreach ($groups as $group)
            <section class="mb-4" data-testid="documentsGroup" aria-labelledby="documentsGroup{{ $loop->index }}">
                <h2 class="h3 mb-2" id="documentsGroup{{ $loop->index }}" data-testid="documentsGroupHeading">{{ $group['heading'] }}</h2>
                @include('portal.documents.carried', ['documents' => $group['documents'], 'links' => $group['links'], 'heading' => null, 'toSign' => $toSign, 'started' => true, 'testid' => 'groupItems'])
            </section>
        @endforeach

        @if ($olderHref !== null)
            <p><a href="{{ $olderHref }}" data-mh-target="{{ ShowDocuments::LIST }}" data-testid="showOlder">Show older</a></p>
        @endif
    </div>
</x-layouts.portal>
