{{--
    The Announcements page (App\Http\Controllers\Admin\Announcements\ListAnnouncements, MSG-12, ADM-1):
    $announcements is a page of the API's list, the newest first, and $cursor the page's cursor. Over it
    stands the list's bar (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\Announcements\AnnouncementList): the Status filter and Clear all. Each row
    names the announcement, a link to its page; when it was posted, in the organization's time; who posted
    it; where it went: the homepage, the website where it was ticked, and the blast that sent it, a link to
    the blast's page; and its status. New announcement opens its form in a modal, whose confirm goes on to
    the new announcement's page, and is drawn disabled where the person may not post announcements
    ($mayPost). On a phone the table is a stack of blocks.
--}}
@use('App\ApiClient\AnnouncementWebsiteVisibility')
@use('App\Http\Controllers\Admin\Announcements\AnnouncementWords')
<x-layouts.admin title="Announcements">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Announcements">
        Shown on the homepage, and sent where you tick when you post one.
        <x-slot:actions>
            <x-permitted-action :when="$mayPost" label="New announcement" testid="newAnnouncement">
                <a class="btn btn-primary" href="{{ route('admin.announcements.create') }}" data-mh-modal data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}" data-testid="newAnnouncement">New announcement</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')

    <x-list-bar :bar="$bar" label="Announcements" class="mb-3" />

    <x-list-bar.results>
        <x-card title="Announcements" id="announcementsTitle" flush testid="announcements">
            @if ($announcements->items === [])
                <x-empty testid="noAnnouncements">No announcements</x-empty>
            @else
                <x-table label="Announcements" :headings="['Title', 'Posted', 'By', 'Where', 'Status']">
                    @foreach ($announcements->items as $announcement)
                        <tr data-testid="announcementRow">
                            <td><a href="{{ route('admin.announcements.show', ['announcementId' => $announcement->id]) }}" data-testid="announcementLink">{{ $announcement->title }}</a></td>
                            <td><x-moment :at="$announcement->postedAt" /></td>
                            <td>{{ AnnouncementWords::postedBy($announcement) ?? '—' }}</td>
                            <td data-testid="announcementWhere">{{ $announcement->websiteVisibility === AnnouncementWebsiteVisibility::Everyone ? 'Homepage, Website' : 'Homepage' }}@if ($announcement->blastId !== null), <a href="{{ route('admin.blasts.show', ['blastId' => $announcement->blastId]) }}">Blast</a>@endif</td>
                            <td><span class="{{ AnnouncementWords::badge($announcement->status) }}" data-testid="announcementStatus">{{ AnnouncementWords::status($announcement->status) }}</span></td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.announcements.index', $kept) : null"
                           :next="$announcements->nextCursor !== null ? route('admin.announcements.index', [...$kept, 'cursor' => $announcements->nextCursor]) : null" label="Pages of the announcements" />
        </x-card>
    </x-list-bar.results>
</x-layouts.admin>
