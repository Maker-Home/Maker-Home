{{--
    The Announcements page (App\Http\Controllers\Admin\Announcements\ListAnnouncements, MSG-12, ADM-1):
    $announcements is a page of the API's list, the newest start first, and $cursor the page's cursor. Over
    it stands the list's bar (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\Announcements\AnnouncementList): the Status filter and Clear all. Each row
    names the announcement, a link to its page; when it starts and when it ends, in the organization's time;
    and its status; the link carries the list's address ($from), so that page steps through the list. New
    announcement leads to its page, whose review goes on to the new announcement's page, and is drawn
    disabled where the person may not post one (postAnnouncement). On a phone the table is a stack of blocks.
--}}
@use('App\Http\Controllers\Admin\Announcements\AnnouncementWords')
<x-layouts.admin title="Announcements">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Announcements">
        Shown on the homepage, and sent where you tick when you post one.
        <x-slot:actions>
            <x-button variant="primary" :href="route('admin.announcements.create')" testid="newAnnouncement" operation="postAnnouncement">New announcement</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-list-bar :bar="$bar" label="Announcements" class="mb-3" />

    <x-list-bar.results>
        <x-card title="Announcements" id="announcementsTitle" flush testid="announcements">
            @if ($announcements->items === [] && \App\Support\Admin\Lists\ListFilter::retiredAlone($kept))
                <x-empty testid="noRetired">No deleted announcements.</x-empty>
            @elseif ($announcements->items === [])
                <x-empty testid="noAnnouncements">No announcements</x-empty>
            @else
                <x-table label="Announcements" :headings="['Title', 'Starts', 'Ends', 'Status']">
                    @foreach ($announcements->items as $announcement)
                        <tr data-testid="announcementRow">
                            <td><a href="{{ route('admin.announcements.show', ['announcementId' => $announcement->id, ...$from]) }}" data-testid="announcementLink">{{ $announcement->title }}</a></td>
                            <td data-testid="announcementStarts"><x-moment :at="$announcement->startsAt" /></td>
                            <td data-testid="announcementEnds"><x-moment :at="$announcement->endsAt" /></td>
                            <td><x-status :tone="AnnouncementWords::tone($announcement->status)" data-testid="announcementStatus">{{ AnnouncementWords::status($announcement->status) }}</x-status></td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager :list="$announcements" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.announcements.index', $kept) : null"
                           :previous="$announcements->previousCursor !== null ? route('admin.announcements.index', [...$kept, 'cursor' => $announcements->previousCursor]) : null"
                           :next="$announcements->nextCursor !== null ? route('admin.announcements.index', [...$kept, 'cursor' => $announcements->nextCursor]) : null" label="Pages of the announcements" />
        </x-card>
    </x-list-bar.results>
</x-layouts.admin>
