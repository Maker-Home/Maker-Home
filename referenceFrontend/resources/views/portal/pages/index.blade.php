{{--
    The pages the person may read (App\Http\Controllers\Portal\Pages\ShowPages): a table that stacks on a
    phone, each title a link to its page, with when it last changed; a link to the next page of the list
    where there is one. With none it says so; a refusal is drawn in the API's words.
--}}
@use('App\Http\Controllers\Portal\Pages\ShowPages')
@use('App\Support\Admin\MembershipWords')
<x-layouts.portal :title="ShowPages::TITLE">
    <x-page-header :title="ShowPages::TITLE">What the organization has written for its members: how things work, and files to keep.</x-page-header>
    <x-card title="Pages for you" id="pagesTitle" testid="pages" flush>
        @if ($refused !== null)
            <div class="card-body"><x-refusal :refusal="$refused" /></div>
        @elseif ($pages === [])
            <div class="card-body"><x-empty icon="inbox" testid="noPages">There are no pages for you yet.</x-empty></div>
        @else
            <x-table :headings="['Page', 'Last changed']" label="Pages for you">
                @foreach ($pages as $heading)
                    <tr data-testid="pageLine">
                        <td><a href="{{ route('portal.pages.show', ['pageId' => $heading->id]) }}">{{ $heading->title }}</a></td>
                        <td>{{ MembershipWords::day($heading->changedAt->format('Y-m-d')) }}</td>
                    </tr>
                @endforeach
            </x-table>
            @if ($nextCursor !== null)
                <div class="card-footer">
                    <a href="{{ route('portal.pages', [ShowPages::CURSOR_FIELD => $nextCursor]) }}" data-testid="morePages">Show more pages</a>
                </div>
            @endif
        @endif
    </x-card>
</x-layouts.portal>
