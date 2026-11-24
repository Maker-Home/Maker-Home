{{--
    The rows of a discount code's claims, for its page and the page of every claim: $claims the claims,
    $discountCodeId the code's id, and a claim that counts offers Release, an "are you sure" box, drawn
    disabled where the person may not release a claim; releasing asks a reauthentication. The order reads its type beside its reference, and links
    nowhere. A purchase's buyer not yet on record has no payer until the purchase is completed.

    Release acts in place (public/assets/parts.js), behind its "are you sure", and redraws the parts of the
    page it is on: on every claim of the code ($everyClaim) the list's results, on the code's page its
    claims and its summary (ShowDiscountCode::CLAIMS).
--}}
@use('App\Support\Admin\MoneyWords')
@php($everyClaim = ($everyClaim ?? false) === true)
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
                <span class="badge bg-info-lt">Counts</span>
            @elseif ($claim->releasedAt !== null)
                <span class="badge bg-secondary-lt">Released</span> <x-moment :at="$claim->releasedAt" />
            @else
                <span class="badge bg-secondary-lt">Does not count</span>
            @endif
        </td>
        <td>
            @if ($claim->counts)
                <x-permitted-action operation="releaseDiscountCodeClaim" label="Release" testid="releaseClaim" small>
                    @if ($everyClaim)
                        <x-confirm-action :id="'release'.$claim->id" testid="releaseClaim" label="Release" small
                                          title="Release this use?" confirm="Release"
                                          :action="route('admin.discountCodes.release', ['discountCodeId' => $discountCodeId, 'discountCodeClaimId' => $claim->id])" :target="\App\Support\Admin\Lists\ListBar::RESULTS">
                            <p class="text-secondary">{{ $releaseWords }}</p>
                        </x-confirm-action>
                    @else
                        <x-confirm-action :id="'release'.$claim->id" testid="releaseClaim" label="Release" small
                                          title="Release this use?" confirm="Release"
                                          :action="route('admin.discountCodes.release', ['discountCodeId' => $discountCodeId, 'discountCodeClaimId' => $claim->id])" :target="\App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode::CLAIMS">
                            <p class="text-secondary">{{ $releaseWords }}</p>
                        </x-confirm-action>
                    @endif
                </x-permitted-action>
            @endif
        </td>
    </tr>
@endforeach
