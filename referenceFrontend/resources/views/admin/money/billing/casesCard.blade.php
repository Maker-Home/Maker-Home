{{--
    The Recovery cases card of the Billing section of one person's page (App\Http\Controllers\Admin\People\ShowPerson,
    App\Http\Controllers\Admin\Money\Billing\PayerBillingReader, PAY-22): every case of a failed payment of
    theirs, open or closed, a page at a time ($recoveryCases, listPersonRecoveryCases, $casesCursor its cursor),
    the one read of them the tab makes, each row when it was opened, what it is for, a link to the case's page,
    what is owed, why the payment failed and its status in its tone, so an open case stands out. In the card's
    place stands the kit's sentence where the caller may not list them, the sentence that they can't see them
    where the list was refused at the records, or else the server's refusal. It is the part casesList, which its pager redraws with
    the page's other paged cards (ShowPerson::PAGED), keeping their places (ShowPerson::KEPT).
--}}
@use('App\Http\Controllers\Admin\Money\Billing\PayerBillingReader')
@use('App\Http\Controllers\Admin\People\ShowPerson')
@use('App\Support\Admin\BillingWords')
@use('App\Support\Admin\MoneyWords')
@use('App\Support\Api\ShownRefusal')
<x-card title="Recovery cases" id="casesTitle" part="casesList" flush testid="recoveryCases">
    @if ($recoveryCases === null)
        <x-empty testid="casesHidden">{{ \App\Support\Kit\NoPermission::WORDS }}</x-empty>
    @elseif (is_string($recoveryCases))
        <x-empty testid="casesHidden">{{ $recoveryCases }}</x-empty>
    @elseif ($recoveryCases instanceof ShownRefusal)
        <div class="card-body"><x-refusal :refusal="$recoveryCases" /></div>
    @elseif ($recoveryCases->items === [])
        <x-empty testid="noCases">No payment of theirs has failed.</x-empty>
    @else
        <x-table label="Recovery cases" :headings="['Opened', 'For', 'Owed', 'Reason', 'Status']">
            @foreach ($recoveryCases->items as $case)
                <tr data-testid="caseRow">
                    <td><a href="{{ route('admin.recoveryCases.show', ['recoveryCaseId' => $case->id]) }}" data-testid="caseLink"><x-moment :at="$case->openedAt" /></a></td>
                    <td><a href="{{ route('admin.recoveryCases.show', ['recoveryCaseId' => $case->id]) }}">{{ $case->words }}</a></td>
                    <td>{{ MoneyWords::money($case->owed) }}</td>
                    <td>{{ BillingWords::cause($case->cause) }}</td>
                    <td><x-status :tone="BillingWords::caseTone($case->status)">{{ BillingWords::caseStanding($case->status) }}</x-status></td>
                </tr>
            @endforeach
        </x-table>
        <x-pager :target="ShowPerson::PAGED" footer :list="$recoveryCases" :cursor="$recoveryCases->nextCursor" :name="PayerBillingReader::CASES_CURSOR"
                 :filters="ShowPerson::KEPT" label="Pages of the recovery cases" />
    @endif
</x-card>
