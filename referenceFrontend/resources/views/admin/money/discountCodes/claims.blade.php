{{--
    Every claim of a discount code (App\Http\Controllers\Admin\Money\DiscountCodes\ListDiscountCodeClaims,
    PAY-17, ADM-1), the Claims tab of the code, under its head (admin/money/discountCodes/head.blade.php,
    which takes $code and $today): $claims a page of the API's list, released ones included, the newest first, or null
    where the API refused, with $refusal then, shown above the rows; $cursor its cursor, $kept the code's id
    and the address's filters, for the pager.
    Over it stands the list's bar (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\Money\DiscountCodes\DiscountCodeClaimList), every address of it carrying
    the code's id: one form with Order, sent by its one Apply, then Clear all. Release acts in place and
    redraws the results (public/assets/parts.js), with its refusal over the rows.
--}}
@use('App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode')
<x-layouts.admin title="Claims of the discount code">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.money.discountCodes.head')
    <x-tab-panel>
        <p class="text-secondary">Every use an order claimed, released ones included, the newest first.</p>
        @include('admin.shared.done')

        <x-list-bar :bar="$bar" label="Claims" class="mb-3" />

        <x-list-bar.results>
            <x-card title="Claims" id="claimsTitle" flush testid="claims">
                @include('admin.shared.formRefusal', ['form' => ShowDiscountCode::RELEASE_FORM])
                @if ($refusal !== null)
                    <div class="card-body"><x-refusal :refusal="$refusal" /></div>
                @elseif ($claims->items === [])
                    <x-empty testid="noClaims">No claim is in this list.</x-empty>
                @else
                    <x-table label="Claims" :headings="['Claimed', 'Payer', 'Order', 'Status', '']" actions>
                        @include('admin.money.discountCodes.claimRows', ['claims' => $claims->items, 'everyClaim' => true])
                    </x-table>
                @endif
                <x-admin.pager :list="$claims" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.discountCodes.claims', $kept) : null"
                               :previous="$claims !== null && $claims->previousCursor !== null ? route('admin.discountCodes.claims', [...$kept, 'cursor' => $claims->previousCursor]) : null"
                               :next="$claims !== null && $claims->nextCursor !== null ? route('admin.discountCodes.claims', [...$kept, 'cursor' => $claims->nextCursor]) : null" label="Pages of the claims" />
            </x-card>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
