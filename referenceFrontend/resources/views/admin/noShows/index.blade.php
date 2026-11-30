{{--
    The No-shows page (App\Http\Controllers\Admin\NoShows\ListBlocks, EVT-21, ADM-1): $blocks is a page of
    the API's list of blocks from registering, the newest first, and $cursor the page's cursor. Over it
    stands the list's bar (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\NoShows\BlockList): Views, with Waiting and Active, the Status filter and
    Clear all. Each row names the person, with a link to their page; the missed class that called for the
    block and its day, which leads to the block's page with the list's address ($bar->from), so that page
    steps through this list; how many no-shows it counts; its status; the day
    it holds until, in the organization's time zone ($zone); and who decided it. On a phone the table is a
    stack of blocks.
--}}
@use('App\Support\Admin\NoShowWords')
<x-layouts.admin title="No-shows">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="No-shows" />

    <x-list-bar :bar="$bar" label="No-shows" class="mb-3" />

    <x-list-bar.results>
        <x-card title="Blocks" id="blocksTitle" flush testid="blocks">
            @if ($blocks->items === [])
                <x-empty testid="noBlocks">No blocks</x-empty>
            @else
                <x-table label="Blocks" :headings="['Person', 'Missed class', 'No-shows', 'Status', 'Until', 'Decided by']">
                    @foreach ($blocks->items as $block)
                        <tr data-testid="blockRow">
                            <td><x-person-link :id="$block->person->id" :name="$block->person->name" /></td>
                            <td><a href="{{ route('admin.noShows.show', ['registrationBlockId' => $block->id, ...$bar->from]) }}" data-testid="blockLink">{{ $block->registration->event->name }}, {{ NoShowWords::calendarDay($block->registration->endsOn) }}</a></td>
                            <td>{{ $block->noShowCount ?? '—' }}</td>
                            <td><x-status :tone="NoShowWords::tone($block->status)">{{ NoShowWords::status($block->status) }}</x-status></td>
                            <td>{{ NoShowWords::day($block->endsAt, $zone) }}</td>
                            <td>{{ $block->decidedBy?->name ?? '—' }}</td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager :list="$blocks" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.noShows.index', $kept) : null"
                           :previous="$blocks->previousCursor !== null ? route('admin.noShows.index', [...$kept, 'cursor' => $blocks->previousCursor]) : null"
                           :next="$blocks->nextCursor !== null ? route('admin.noShows.index', [...$kept, 'cursor' => $blocks->nextCursor]) : null" label="Pages of the blocks" />
        </x-card>
    </x-list-bar.results>
</x-layouts.admin>
