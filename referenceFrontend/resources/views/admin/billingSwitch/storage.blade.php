{{--
    The Billing switch page, its Storage billed at the store tab
    (App\Http\Controllers\Admin\BillingSwitch\ListStorageAtTheStore, MIG-28): $holdings a page of the holdings
    the store still bills, or null where the API refused, with $refusal then, shown in their place; $cursor
    the page's cursor, and $kept the address's filters, for the pager. Over the rows stands the list's bar
    (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\BillingSwitch\StorageAtTheStoreList): Views, with the saved views of the
    list's report; then one form with Status and Included, the rest under Add filter, sent by its one Apply;
    then Clear all. Who bills the storage is fixed by the page and has no pill. $filtered says whether a
    filter is set. A refusal of a saved view's form is shown above the bar. Each row is one holding: its holder, its item, its unit, the day it was counted as
    paid through, and Switch, behind the kit's "are you sure" (<x-confirm-action>), which asks the day the
    store is paid through now, sent as typed, and says what follows, and carries the holding's version tag
    as its row gives it (App\Support\Admin\RecordTags). Switch is drawn disabled where the person may not switch the biller, with
    its own words. After a refusal of that row's form the box is drawn open, with the
    server's words and the day typed. Every Switch carries its own idempotency key and acts in place: it
    redraws the rows with their pager (ListStorageAtTheStore::ROWS), from which a switched row has left.
--}}
@use('App\Http\Controllers\Admin\BillingSwitch\ListBillerSwitches')
@use('App\Http\Controllers\Admin\BillingSwitch\SwitchStorageBiller')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MembershipWords')
@inject('keys', 'App\Support\Admin\IdempotencyKeys')
<x-layouts.admin :title="ListBillerSwitches::TITLE">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="ListBillerSwitches::TITLE">
        Each membership the source bills or once billed, whether it can be switched to billing here, and what happened after it was.
    </x-page-header>
    @include('admin.billingSwitch.tabs')

    <x-tab-panel>
        @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Lists\ListViewForms::FORM, 'asNotice' => true])

        <x-list-bar :bar="$bar" label="Storage billed at the store" class="mb-3" />

        <x-list-bar.results>
            <section class="card" aria-labelledby="storageTitle" id="{{ \App\Http\Controllers\Admin\BillingSwitch\ListStorageAtTheStore::ROWS }}" data-mh-part data-testid="storageAtTheStore">
                <div class="card-header"><h2 class="card-title" id="storageTitle">Storage billed at the store</h2></div>
                <x-kept-line :of="\App\Http\Controllers\Admin\BillingSwitch\SwitchStorageBiller::SWITCHED" card testid="switchedNext" />
                @if ($refusal !== null)
                    <div class="card-body"><x-refusal :refusal="$refusal" /></div>
                @elseif ($holdings->items === [])
                    <x-empty testid="noStorageAtTheStore">{{ $filtered ? 'No results.' : 'No storage is billed at the store.' }}</x-empty>
                @else
                    <x-table label="Storage billed at the store" :headings="['Holder', 'Item', 'Unit', 'Paid through', 'Actions']">
                        @foreach ($holdings->items as $row)
                            @php($form = SwitchStorageBiller::form($row->id))
                            <tr id="storage-{{ $row->id }}" data-testid="storageRow">
                                <td data-testid="storageHolder"><x-person-link :person="$row->holder" /></td>
                                <td>{{ $row->item->name }}</td>
                                <td>{{ $row->unit === null ? 'None' : $row->unit->number.', '.$row->unit->location }}</td>
                                <td data-testid="storagePaidThrough">{{ MembershipWords::day($row->paidThrough, 'None') }}</td>
                                <td>
                                    <x-permitted-action operation="switchRecurringItemBiller" label="Switch" testid="storageSwitch" small :words="ListBillerSwitches::NO_PERMISSION">
                                        <x-confirm-action :id="'storageSwitch-'.$row->id" testid="storageSwitch" small tone="primary" label="Switch" :title="'Switch '.$row->holder->name.'\'s '.$row->item->name.' to billing here'" confirm="Switch"
                                                          :action="route('admin.billingSwitch.storageBiller', ['recurringItemId' => $row->id])" method="put" :level="3" :opens="$faults->form === $form" :target="\App\Http\Controllers\Admin\BillingSwitch\ListStorageAtTheStore::ROWS" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $row->etag)">
                                            <x-slot:fields>
                                                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $keys->forForm(request(), $form) }}">
                                            </x-slot:fields>
                                            @include('admin.shared.formRefusal', ['form' => $form])
                                            <p>Switch this storage to billing here. Stop its charge at the store at the same time.</p>
                                            <x-field :form="$form" :faults="$faults" :field="SwitchStorageBiller::PAID_THROUGH" :name="SwitchStorageBiller::PAID_THROUGH" label="Paid through at the store" type="date" width="short" value="" required :hint="'The last day the store has been paid for now. It was counted as paid through '.MembershipWords::day($row->paidThrough, 'no day').'. This system bills it from the day after the day you give.'" />
                                            <p class="mb-0">You may be asked to confirm it is you.</p>
                                        </x-confirm-action>
                                    </x-permitted-action>
                                </td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <x-admin.pager :list="$holdings" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.billingSwitch.storage', $kept) : null"
                               :previous="$holdings !== null && $holdings->previousCursor !== null ? route('admin.billingSwitch.storage', [...$kept, 'cursor' => $holdings->previousCursor]) : null"
                               :next="$holdings !== null && $holdings->nextCursor !== null ? route('admin.billingSwitch.storage', [...$kept, 'cursor' => $holdings->nextCursor]) : null" label="Pages of the storage billed at the store" />
            </section>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
