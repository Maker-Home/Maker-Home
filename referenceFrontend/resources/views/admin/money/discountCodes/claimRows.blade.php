{{--
    The rows of a discount code's claims, for the list of them on its page: $claims the claims,
    $discountCodeId the code's id, $fromList where the page was opened from, which Release carries, and a claim that counts offers Release, an "are you sure" box, drawn
    disabled where the person may not release a claim; releasing asks a reauthentication. The order reads its type beside its reference, and links
    nowhere. A purchase's buyer not yet on record has no payer until the purchase is completed.

    Release acts in place (public/assets/parts.js), behind its "are you sure", and redraws the list, the
    head and the code's uses, never the code's form (ShowDiscountCode::CLAIMS): a claim is a record of its
    own, and releasing it leaves the code's version tag as it was.
--}}
@use('App\Support\Admin\MoneyWords')
@php($releaseWords = 'It no longer counts against the code\'s limits. The order is not changed: if it is charged later, it is charged at the price it was given. You may be asked to confirm it is you.')
@foreach ($claims as $claim)
    <tr data-testid="claimRow">
        <td><x-moment :at="$claim->claimedAt" /></td>
        <td data-testid="claimPayer">
            @if ($claim->payerId !== null)
                <a href="{{ route('admin.people.show', ['personId' => $claim->payerId]) }}">The payer</a>
            @else
                <span class="text-secondary">Not on record yet</span>
            @endif
        </td>
        <td data-testid="claimOrder">
            @if ($claim->orderType !== null)
                {{ MoneyWords::claimingOrderType($claim->orderType) }}
            @endif
            <span class="text-secondary">{{ $claim->orderReference }}</span>
        </td>
        <td>
            @if ($claim->counts)
                <x-status tone="info">Counts</x-status>
            @elseif ($claim->releasedAt !== null)
                <x-status tone="neutral">Released</x-status> <x-moment :at="$claim->releasedAt" />
            @else
                <x-status tone="neutral">Does not count</x-status>
            @endif
        </td>
        <td>
            @if ($claim->counts)
                <x-permitted-action operation="releaseDiscountCodeClaim" label="Release" testid="releaseClaim" small>
                    <x-confirm-action :id="'release'.$claim->id" testid="releaseClaim" label="Release" small
                                      title="Release this use?" confirm="Release"
                                      :action="route('admin.discountCodes.release', ['discountCodeId' => $discountCodeId, 'discountCodeClaimId' => $claim->id, ...$fromList])" :target="\App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode::CLAIMS">
                        <x-slot:fields>@foreach ($fromList as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                        <p class="text-secondary">{{ $releaseWords }}</p>
                    </x-confirm-action>
                </x-permitted-action>
            @endif
        </td>
    </tr>
@endforeach
