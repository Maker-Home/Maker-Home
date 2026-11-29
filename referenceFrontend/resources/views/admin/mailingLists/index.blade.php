{{--
    The Mailing lists page (App\Http\Controllers\Admin\MailingLists\ListMailingLists, MSG-3, MIG-25):
    $lists is a page of the API's list. Each row names the list, a link to its page, with its type, how
    many it reaches now and its status (MailingListWords), its link carrying the list's address ($from), so
    the list's page steps through the list. New mailing list leads to its page, and is drawn disabled where
    the person may not make one (createMailingList). The pager redraws the list in place
    (ListMailingLists::PART). On a phone the table is a stack of blocks.
--}}
@use('App\Support\Admin\MailingListWords')
<x-layouts.admin title="Mailing lists">
    <x-page-header title="Mailing lists">
        Who a broadcast can go to. A computed list follows the roll by itself; people join and leave a subscribed list.
        <x-slot:actions>
            <x-button variant="primary" :href="route('admin.mailingLists.new')" testid="newMailingList" operation="createMailingList">New mailing list</x-button>
        </x-slot:actions>
    </x-page-header>
    <x-card title="Mailing lists" id="mailingListsTitle" part="mailingListsList" flush testid="mailingLists">
        @if ($lists->items === [])
            <x-empty testid="noMailingLists">No mailing list yet.</x-empty>
        @else
            <x-table label="Mailing lists" :headings="['Name', 'Type', 'Recipients', 'Status']">
                @foreach ($lists->items as $list)
                    <tr data-testid="mailingListRow">
                        <td><a href="{{ route('admin.mailingLists.show', ['mailingListId' => $list->id, ...$from]) }}">{{ $list->name }}</a></td>
                        <td>{{ MailingListWords::type($list->type ?? '') }}</td>
                        <td>{{ $list->size ?? 0 }}</td>
                        <td data-testid="mailingListStatus">{{ MailingListWords::status($list) }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager :target="\App\Http\Controllers\Admin\MailingLists\ListMailingLists::PART" :list="$lists" :cursor="$lists->nextCursor" :filters="[]" label="Pages of the mailing lists" :footer="true" />
    </x-card>
</x-layouts.admin>
