{{--
    The rows of a discount code's claims, for its page and the page of every claim: $claims the claims,
    $discountCodeId the code's id, and $mayManage whether a claim that counts offers Release, an "are you
    sure" box; releasing asks a reauthentication. The order of a charge leads to the charge's page.
--}}
@use('App\ApiClient\ClaimingOrderType')
@foreach ($claims as $claim)
    <tr data-testid="claimRow">
        <td><x-moment :at="$claim->claimedAt" /></td>
        <td><a href="{{ route('admin.people.show', ['personId' => $claim->payerId]) }}">The payer</a></td>
        <td>
            @if ($claim->orderType === ClaimingOrderType::Charge && preg_match('/^[A-Za-z0-9]{22,64}$/', $claim->orderReference) === 1)
                <a href="{{ route('admin.charges.show', ['chargeId' => $claim->orderReference]) }}">A charge</a>
            @else
                {{ $claim->orderReference }}
            @endif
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
            @if ($mayManage && $claim->counts)
                <x-confirm-action :id="'release'.$claim->id" testid="releaseClaim" label="Release" small
                                  title="Release this use?" confirm="Release"
                                  :action="route('admin.discountCodes.release', ['discountCodeId' => $discountCodeId, 'discountCodeClaimId' => $claim->id])">
                    <p class="text-secondary">It no longer counts against the code's limits. The order is not changed: if it is charged later, it is charged at the price it was given. You may be asked to confirm it is you.</p>
                </x-confirm-action>
            @endif
        </td>
    </tr>
@endforeach
