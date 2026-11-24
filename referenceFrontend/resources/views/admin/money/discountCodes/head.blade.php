{{--
    The head of a discount code's two tabs (PAY-17): its title with its status, Edit and End now, each
    drawn disabled where the person may not change the code, with a refusal of End now under it,
    as the part #codeHead; under it the strip of tabs, Overview (admin/money/discountCodes/show.blade.php)
    and Claims (admin/money/discountCodes/claims.blade.php), each at its own address. A tab switches in place
    (<x-tabs>): the head stays as it stands, and each tab's page marks what is under the strip with
    <x-tab-panel> and loads the same scripts. On the Claims tab the summary is not drawn, so Edit's save
    and End now go to the Overview tab, as their answer sends them there.
--}}
@use('App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode')
@use('App\Support\Admin\BillingWords')
@php($status = BillingWords::codeStatus($code, $today))
<div id="codeHead" data-mh-part>
    <x-page-header :title="'Discount code '.$code->code" :back="route('admin.discountCodes.index')" back-label="Discount codes">
        <span class="{{ BillingWords::codeBadge($status) }}" data-testid="codeStatus">{{ $status }}</span>
        <x-slot:actions>
            <div class="btn-list">
                <x-permitted-action operation="changeDiscountCode" label="Edit" testid="editCode">
                    <a class="btn btn-outline-primary" href="{{ route('admin.discountCodes.edit', ['discountCodeId' => $code->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode::HEAD }}" data-testid="editCode">Edit</a>
                </x-permitted-action>
                @if ($code->endedAt === null)
                    <x-permitted-action operation="changeDiscountCode" label="End now" testid="endCode">
                        <x-confirm-action id="endCode" testid="endCode" label="End now" :title="'End '.$code->code.' now?'" confirm="End now"
                                          :action="route('admin.discountCodes.end', ['discountCodeId' => $code->id])" :target="\App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode::HEAD"
                                          :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode::END_FORM, $code->etag)">
                            <p class="text-secondary">Nobody can use it from now on, whatever its days say, and it cannot be started again. The uses claimed stand.</p>
                        </x-confirm-action>
                    </x-permitted-action>
                @endif
            </div>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.formRefusal', ['form' => ShowDiscountCode::END_FORM])
</div>
<x-tabs label="Pages of the discount code" class="mb-3" :tabs="['admin.discountCodes.show' => 'Overview', 'admin.discountCodes.claims' => 'Claims']" :parameters="['discountCodeId' => $code->id]" />
