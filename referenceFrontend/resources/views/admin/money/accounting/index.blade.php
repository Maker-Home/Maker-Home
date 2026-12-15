{{--
    The page Accounting postings (App\Http\Controllers\Admin\Accounting\ListAccountingPostings, PAY-15, QBO-6,
    W-150): $postings is a page of the API's list, the newest first, and $cursor the page's cursor. Over it
    stands the line that says the list holds one record's posting, where a task of the list Accounting postings set its id,
    with a link that clears it, and the list's bar (<x-list-bar>, $bar): Views, with Failed and Waits for a person, the Status and Type
    filters and Clear all; the bar and the list redraw in place and the address follows. Each row: the
    record's type, a link to its page where the admin screens have one, its reference in the books and,
    where it was posted, Open in the books; the
    day and the amount; the person, a link to their page, with the customer or vendor it posts to in the
    books under it ("QuickBooks customer 58"); the status, with the books' own words of the last fault under
    it; the tries and the next try; and, last, Retry or Post again where it offers one
    (<x-feature::accounting.posting-act>), which redraws the list, and, beside Retry on a posting that waits
    for a person whose customer or vendor is not in the books yet, Set vendor or Set customer, named by the
    accounting plugin ($booksPlugin, where known), which opens the pick in a modal with the list's address
    ($listUrl) so its save redraws the list. $booksName names the books. Under the list, Clearing balances (admin.money.accounting.balances), where the person may
    read them (where they were read, $balances or their refusal). On a phone the table is a stack of blocks.
--}}
@use('App\Support\Admin\AccountingWords')
@use('App\Support\Admin\Lists\ListUrl')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
<x-layouts.admin title="Accounting postings">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Accounting postings">
        Each record of money as it was posted to {{ $booksName }}. A posting that failed is tried again by itself; one that waits for a person is retried here once you have mended it.
    </x-page-header>

    <div id="{{ \App\Support\Admin\Lists\ListBar::ELSEWHERE }}" data-mh-part>
        @foreach ($bar->setElsewhere as $record)
            <p class="mb-3" data-testid="recordFilter">
                Showing the posting of one record.
                <a href="{{ $record->clear }}" data-mh-target="listElsewhere listBar listResults">Show every posting</a>
            </p>
        @endforeach
    </div>

    <x-list-bar :bar="$bar" label="Accounting postings" class="mb-3" />

    <x-list-bar.results>
        <x-card title="Postings" id="postingsTitle" part="postingsList" flush testid="postings">
            @if ($postings->items === [])
                <x-empty testid="noPostings">{{ $filtered ? 'No posting is in this list.' : 'Nothing has been posted to '.$booksName.' yet.' }}</x-empty>
            @else
                <x-table label="Postings" :headings="['Record', 'Day', 'Amount', 'Person', 'Status', 'Tries', '']" actions>
                    @foreach ($postings->items as $posting)
                        @php($page = AccountingWords::recordPage($posting))
                        <tr data-testid="postingRow">
                            <td>
                                @if ($page !== null)
                                    <a href="{{ route(...$page) }}" data-testid="postingRecord">{{ AccountingWords::recordType($posting->recordType) }}</a>
                                @else
                                    {{ AccountingWords::recordType($posting->recordType) }}
                                @endif
                                @if ($posting->docNumber !== null)
                                    <div class="text-secondary small">{{ $posting->docNumber }}</div>
                                @endif
                                @if ($posting->externalLink !== null)
                                    <div class="small text-break"><x-external-link :title="'Open in '.$booksName" :address="$posting->externalLink" testid="postingOpen" /></div>
                                @endif
                            </td>
                            <td>{{ MembershipWords::day($posting->day) }}</td>
                            <td data-testid="postingAmount">{{ MoneyWords::money($posting->amount) }}</td>
                            <td>
                                @if ($posting->person !== null)
                                    <x-person-link :person="$posting->person" plain />
                                    @if ($posting->payee !== null)
                                        <div class="text-secondary small" data-testid="postingPayee">{{ AccountingWords::payee($posting->payee) }}</div>
                                    @endif
                                @else
                                    None
                                @endif
                            </td>
                            <td>
                                <x-status :tone="AccountingWords::tone($posting->state)" data-testid="postingState">{{ AccountingWords::state($posting->state) }}</x-status>
                                @if ($posting->lastFaultWords !== null && $posting->lastFaultWords !== '' && AccountingWords::tone($posting->state) !== \App\Enums\Tone::Success)
                                    <div class="small" data-testid="postingWords">{{ $posting->lastFaultWords }}</div>
                                @endif
                            </td>
                            <td>
                                {{ \App\Support\Admin\SystemWords::count($posting->tries, 'try', 'tries') }}
                                @if ($posting->nextTryAt !== null)
                                    <div class="text-secondary small">Next <x-moment :at="$posting->nextTryAt" /></div>
                                @endif
                            </td>
                            <td>
                                <x-feature::accounting.posting-act :posting="$posting" target="postingsList" small />
                                @if ($booksPlugin !== null && $posting->person !== null && $posting->payeeType !== null && AccountingWords::payeePickable($posting))
                                    @php($payeeType = AccountingWords::payeeType($posting->payeeType))
                                    <x-button small class="ms-1" :href="route('admin.people.accountingPayees.new', ['personId' => $posting->person->id, 'type' => $payeeType, ListUrl::FIELD => $listUrl])" :of="'for '.$posting->person->name" modal target="postingsList" operation="createAccountingPayee" testid="setPayee">Set {{ $booksPlugin->name }} {{ $payeeType }}</x-button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-pager :list="$postings" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.accountingPostings.index', $kept) : null"
                           :previous="$postings->previousCursor !== null ? route('admin.accountingPostings.index', [...$kept, 'cursor' => $postings->previousCursor]) : null"
                           :next="$postings->nextCursor !== null ? route('admin.accountingPostings.index', [...$kept, 'cursor' => $postings->nextCursor]) : null" label="Pages of the postings" />
        </x-card>
    </x-list-bar.results>

    @if ($balances !== null || $balancesRefusal !== null)
        <div class="mt-3">
            @include('admin.money.accounting.balances', ['cardId' => 'postingBalancesTitle'])
        </div>
    @endif
</x-layouts.admin>
