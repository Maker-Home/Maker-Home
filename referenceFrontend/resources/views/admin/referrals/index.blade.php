{{--
    The admin's Referrals page (App\Http\Controllers\Admin\Referrals\ListReferrals, REF-1 to REF-4):
    $referrals a page of the API's list, the newest first. $chips filter by status, All first, and keep the
    member filter; where the list is kept to one member ($referrerId), a line names them, from the rows, with
    the way back to every referral ($everyReferral). Each row: the member who referred and the person who
    joined, each leading to their page, the day joined, the status, why it earned no reward, the day it
    qualifies while it is pending, and the reward it gave: free months, leading to the membership they were
    given to, or the credit's amount. The chips, the line and the list are one part (ListReferrals::LIST),
    which each chip and each page redraws in place.
    On a phone the table is a stack of blocks.
--}}
@use('App\Http\Controllers\Admin\Referrals\ListReferrals')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\ReferralWords')
@php
    $referrerName = $referrerId === null ? null : ($referrals->items[0]->referrer->name ?? null);
@endphp
<x-layouts.admin :title="ListReferrals::TITLE">
    <x-page-header :title="ListReferrals::TITLE">The people who joined with a member's referral code, and the reward each referral gave.</x-page-header>
    <div id="{{ \App\Http\Controllers\Admin\Referrals\ListReferrals::LIST }}" data-mh-part>
        <x-chips class="mb-3" label="Status" :chips="$chips" :target="ListReferrals::LIST" data-testid="referralStatuses" />
        @if ($referrerId !== null)
            <p data-testid="referrerFilter">{{ $referrerName !== null ? 'Referrals made by '.$referrerName.'.' : 'Referrals made by one member.' }}
                <a href="{{ $everyReferral }}" data-mh-target="{{ ListReferrals::LIST }}" data-testid="everyReferral">Show every referral</a></p>
        @endif
        <section class="card" aria-labelledby="referralsTitle" data-testid="referrals">
            <div class="card-header"><h2 class="card-title" id="referralsTitle">{{ ListReferrals::TITLE }}</h2></div>
            @if ($referrals->items === [])
                <x-empty testid="noReferrals">No referral here.</x-empty>
            @else
                <x-table :label="ListReferrals::TITLE" :headings="['Referrer', 'Referred', 'Joined', 'Status', 'Detail', 'Qualifies on', 'Reward']">
                    @foreach ($referrals->items as $referral)
                        <tr data-testid="referralRow">
                            <td data-testid="referralReferrer">
                                @if ($referral->referrer !== null)
                                    <a href="{{ route('admin.people.show', ['personId' => $referral->referrer->id]) }}">{{ $referral->referrer->name }}</a>
                                @else
                                    —
                                @endif
                            </td>
                            <td data-testid="referralReferred">
                                @if ($referral->referred !== null)
                                    <a href="{{ route('admin.people.show', ['personId' => $referral->referred->id]) }}">{{ $referral->referred->name }}</a>
                                @else
                                    —
                                @endif
                            </td>
                            <td>{{ MembershipWords::day($referral->joinedOn) }}</td>
                            <td><span class="{{ ReferralWords::statusBadge($referral->status) }}" data-testid="referralStatus">{{ ReferralWords::status($referral->status) }}</span></td>
                            <td data-testid="referralDetail">{{ ReferralWords::detail($referral->detail) }}</td>
                            <td data-testid="referralQualifiesOn">{{ MembershipWords::day($referral->qualifiesOn) }}</td>
                            <td data-testid="referralReward">
                                @if ($referral->reward === null)
                                    —
                                @elseif ($referral->reward->membershipId !== null)
                                    <a href="{{ route('admin.memberships.show', ['membershipId' => $referral->reward->membershipId]) }}">{{ ReferralWords::reward($referral->reward) }}</a>
                                @else
                                    {{ ReferralWords::reward($referral->reward) }}
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager :cursor="$referrals->nextCursor" :filters="[ListReferrals::STATUS, ListReferrals::REFERRER]" :target="ListReferrals::LIST" label="Pages of the referrals" footer />
        </section>
    </div>
</x-layouts.admin>
