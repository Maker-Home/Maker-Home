{{--
    The Mailing lists page (App\Http\Controllers\Admin\MailingLists\ListMailingLists, MSG-3, MIG-25):
    $lists is a page of the API's list, under its bar (<x-list-bar>, $bar), with Deleted alone, shown from the
    start, and its built-in view, the retired lists left out unless it asks for them alone. Each row names the list, a link to its page, with its type, how
    many it reaches now and its status (MailingListWords), its link carrying the list's address ($from), so
    the list's page steps through the list. New mailing list leads to its page, and is drawn disabled where
    the person may not make one (createMailingList). The pager redraws the list in place
    (ListMailingLists::PART). On a phone the table is a stack of blocks.
--}}
@use('App\Support\Admin\MailingListWords')
<x-layouts.admin title="Mailing lists">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Mailing lists">
        Who a broadcast can go to. A computed list follows the roll by itself; people join and leave a subscribed list.
        <x-slot:actions>
            <x-button variant="primary" :href="route('admin.mailingLists.new')" testid="newMailingList" operation="createMailingList">New mailing list</x-button>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Lists\ListViewForms::FORM, 'asNotice' => true])
    <x-list-bar :bar="$bar" label="Mailing lists" class="mb-3" />
    <x-list-bar.results>
        <x-card title="Mailing lists" id="mailingListsTitle" part="mailingListsList" flush testid="mailingLists">
            @if ($lists->items === [] && \App\Support\Admin\Lists\ListFilter::retiredAlone($kept))
                <x-empty testid="noRetired">No deleted mailing lists.</x-empty>
            @elseif ($lists->items === [])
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
            <x-admin.pager :target="\App\Http\Controllers\Admin\MailingLists\ListMailingLists::PART" :list="$lists" :cursor="$lists->nextCursor" :filters="[\App\Support\Admin\Lists\ListFilter::RETIRED]" label="Pages of the mailing lists" :footer="true" />
        </x-card>
    </x-list-bar.results>
</x-layouts.admin>
