{{--
    The documents in the menu that the person may read (App\Http\Controllers\Portal\Documents\ShowDocuments):
    a table that stacks on a phone, each title a link to its document, or for a document that is a link its address
    opening in a new tab with its host (<x-external-link>), with when it last changed; a link to the next page of the list
    where there is one, which redraws the list, the part #pagesList, in place. With none it says so; a refusal is drawn in the API's words.
--}}
@use('App\Http\Controllers\Portal\Documents\ShowDocuments')
@use('App\Support\Admin\MembershipWords')
<x-layouts.portal :title="ShowDocuments::TITLE">
    <x-page-header :title="ShowDocuments::TITLE">What the organization has written for its members: how things work, and files to keep.</x-page-header>
    <x-card title="Documents for you" id="pagesTitle" part="pagesList" testid="pages" flush>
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
            @if ($nextCursor !== null)
                <div class="card-footer">
                    <a href="{{ route('portal.documents', [ShowDocuments::CURSOR_FIELD => $nextCursor]) }}" data-mh-target="pagesList" data-testid="morePages">Show more documents</a>
                </div>
            @endif
        @endif
    </x-card>
</x-layouts.portal>
