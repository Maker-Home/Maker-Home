{{--
    The Discount codes page (App\Http\Controllers\Admin\Money\DiscountCodes\ListDiscountCodes, PAY-17):
    $codes a page of the API's list, the newest first, $cursor its cursor, $today the organization's day,
    and Create a discount code is drawn disabled where the person may not make one. Each row is a code leading to its page, what
    it is, what it takes off and of which type of line, its uses against its limit, its days and its status
    today. On a phone the table is a stack of blocks. Create a discount code opens its form in a modal over
    the list (#codesList), and its save leads on to the new code's page.
--}}
@use('App\Support\Admin\BillingWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
<x-layouts.admin title="Discount codes">
    <x-page-header title="Discount codes">
        Codes a payer types to take an amount or a share off a price.
        <x-slot:actions>
            <x-permitted-action operation="createDiscountCode" label="Create a discount code" testid="createCode">
                <a class="btn btn-primary" href="{{ route('admin.discountCodes.create') }}" data-mh-modal data-mh-target="codesList" data-testid="createCode">Create a discount code</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    <x-card title="Discount codes" id="codesTitle" part="codesList" flush testid="discountCodes">
        @if ($codes->items === [])
            <x-empty testid="noCodes">No discount code yet.</x-empty>
        @else
            <x-table label="Discount codes" :headings="['Code', 'Description', 'Discount', 'Applies to', 'Uses', 'Valid', 'Status']">
                @foreach ($codes->items as $code)
                    @php($status = BillingWords::codeStatus($code, $today))
                    <tr data-testid="codeRow">
                        <td><a href="{{ route('admin.discountCodes.show', ['discountCodeId' => $code->id]) }}" data-testid="codeLink"><code>{{ $code->code }}</code></a></td>
                        <td>{{ $code->words }}</td>
                        <td>{{ BillingWords::takesOff($code) }}</td>
                        <td>{{ $code->lineType !== null ? MoneyWords::lineType($code->lineType) : 'Any but a donation' }}</td>
                        <td>{{ $code->uses }}{{ $code->usesAllowed !== null ? ' of '.$code->usesAllowed : '' }}</td>
                        <td>{{ MembershipWords::day($code->startsOn) }} to {{ MembershipWords::day($code->endsOn, 'no end') }}</td>
                        <td><span class="{{ BillingWords::codeBadge($status) }}">{{ $status }}</span></td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager :list="$codes" target="codesList" footer :first="$cursor !== null ? route('admin.discountCodes.index') : null"
                       :previous="$codes->previousCursor !== null ? route('admin.discountCodes.index', ['cursor' => $codes->previousCursor]) : null"
                       :next="$codes->nextCursor !== null ? route('admin.discountCodes.index', ['cursor' => $codes->nextCursor]) : null" label="Pages of the discount codes" />
    </x-card>
</x-layouts.admin>
