{{--
    Every claim of a discount code (App\Http\Controllers\Admin\Money\DiscountCodes\ListDiscountCodeClaims,
    PAY-17): $claims a page of the API's list, released ones included, the newest first, $cursor its cursor,
    $orderReference the one order shown where the filter is on, and $mayManage whether a claim that counts
    offers Release.
--}}
@use('App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode')
@php($kept = array_filter(['discountCodeId' => $discountCodeId, 'orderReference' => $orderReference]))
<x-layouts.admin title="Claims of the discount code">
    <x-page-header title="Claims of the discount code" :back="route('admin.discountCodes.show', ['discountCodeId' => $discountCodeId])" back-label="The discount code">
        Every use an order claimed, released ones included, the newest first.
    </x-page-header>
    @include('admin.shared.done')
    @include('admin.shared.formRefusal', ['form' => ShowDiscountCode::RELEASE_FORM])
    <x-filters :action="route('admin.discountCodes.claims', ['discountCodeId' => $discountCodeId])" id="claimFilters" :active="$orderReference !== null ? 1 : 0" label="Filter the claims" data-testid="claimFilters">
        <div>
            <label class="form-label" for="orderReference">Order</label>
            <input type="text" class="form-control" id="orderReference" name="orderReference" value="{{ $orderReference ?? '' }}" autocomplete="off">
        </div>
    </x-filters>
    <x-card title="Claims" id="claimsTitle" flush testid="claims">
        @if ($claims->items === [])
            <x-empty testid="noClaims">No claim is in this list.</x-empty>
        @else
            <x-table label="Claims" :headings="['Claimed', 'Payer', 'Order', 'Status', '']" actions>
                @include('admin.money.discountCodes.claimRows', ['claims' => $claims->items])
            </x-table>
        @endif
        <x-admin.pager footer :first="$cursor !== null ? route('admin.discountCodes.claims', $kept) : null"
                       :next="$claims->nextCursor !== null ? route('admin.discountCodes.claims', [...$kept, 'cursor' => $claims->nextCursor]) : null" label="Pages of the claims" />
    </x-card>
</x-layouts.admin>
