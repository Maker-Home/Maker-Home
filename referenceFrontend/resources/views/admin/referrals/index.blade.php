{{--
    The admin's Referrals page (App\Http\Controllers\Admin\Referrals\ListReferrals, REF-1 to REF-4).

    First the card Referral program (the part #referralProgram): whether referrals are on, the reward a
    referral gives, free months or credit, and how many months or how much credit, from $program, the four
    settings as read (App\Http\Controllers\Admin\Referrals\ReferralProgram), a refusal fit to show, or null
    where the person may not read the settings, which the card then says with the kit's sentence; the credit is
    in $currency, the organization's. Edit in its head opens its form's own page in a modal
    (admin.referrals.program), drawn disabled where the person may not set settings (setSetting); its Save
    redraws the card in place.

    Then the referrals: $referrals a page of the API's list, the newest first. Over it stands the list's bar (<x-list-bar>, $bar),
    drawn from what the list declares (App\Http\Controllers\Admin\Referrals\ReferralsList): Status, Referrer
    and Referred person, sent by its Apply, then Clear all; a person's page leads here with Referrer set, which
    its pill names. Each row: the member who referred and the person who
    joined, each leading to their page, the day joined, the status, why it earned no reward, the day it
    qualifies while it is pending, and the reward it gave: free months, leading to the membership they were
    given to, or the credit's amount. The bar and the list redraw in place, and the address follows.
    On a phone the table is a stack of blocks.
--}}
@use('App\ApiClient\ReferralRewardType')
@use('App\Http\Controllers\Admin\Referrals\ListReferrals')
@use('App\Http\Controllers\Admin\Referrals\ReferralProgram')
@use('App\Support\Admin\MoneyAmount')
@use('App\Support\Api\ShownRefusal')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\ReferralWords')
<x-layouts.admin :title="ListReferrals::TITLE">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="ListReferrals::TITLE">The people who joined with a member's referral code, and the reward each referral gave.</x-page-header>

    <x-card title="Referral program" id="referralProgramTitle" part="referralProgram" testid="referralProgram" class="mb-3">
        <x-slot:actions>
            <x-button small :href="route('admin.referrals.program')" modal :target="\App\Http\Controllers\Admin\Referrals\ListReferrals::PROGRAM" testid="editReferralProgram" operation="setSetting" :when="$program !== null">Edit</x-button>
        </x-slot:actions>
        @if ($program === null)
            <x-empty testid="referralProgramNotShown">{{ \App\Support\Kit\NoPermission::WORDS }}</x-empty>
        @elseif ($program instanceof ShownRefusal)
            <x-refusal :refusal="$program" />
        @else
            @php
                $rewardType = ReferralProgram::reward($program);
                $months = ReferralProgram::number($program, ReferralProgram::FREE_MONTHS);
                $credit = ReferralProgram::number($program, ReferralProgram::CREDIT_AMOUNT);
                $reward = $rewardType === ReferralRewardType::Credit
                    ? ($credit === null || ! is_string($currency) ? '—' : MoneyAmount::shown($credit, $currency).' credit')
                    : ($months === null ? '—' : ($months === 1 ? '1 free month' : $months.' free months'));
            @endphp
            <x-facts testid="referralProgramFacts">
                <x-facts.fact label="Referrals" :value="ReferralProgram::on($program) ? 'On' : 'Off'" />
                <x-facts.fact label="Reward" :value="$reward" />
            </x-facts>
            <p class="text-secondary small mb-0 mt-2">A member who refers a new member is given the reward once the referral qualifies. A lower price for the new member is a discount code.</p>
        @endif
    </x-card>

    <x-list-bar :bar="$bar" label="Referrals" class="mb-3" />

    <x-list-bar.results>
        <section class="card" aria-labelledby="referralsTitle" data-testid="referrals">
            <div class="card-header"><h2 class="card-title" id="referralsTitle">{{ ListReferrals::TITLE }}</h2></div>
            @if ($referrals->items === [])
                <x-empty testid="noReferrals">{{ $filtered ? 'No referral is in this list.' : 'No referral yet.' }}</x-empty>
            @else
                <x-table :label="ListReferrals::TITLE" :headings="['Referrer', 'Referred', 'Joined', 'Status', 'Detail', 'Qualifies on', 'Reward']">
                    @foreach ($referrals->items as $referral)
                        <tr data-testid="referralRow">
                            <td data-testid="referralReferrer">
                                @if ($referral->referrer !== null)
                                    <x-person-link :person="$referral->referrer" />
                                @else
                                    —
                                @endif
                            </td>
                            <td data-testid="referralReferred">
                                @if ($referral->referred !== null)
                                    <x-person-link :person="$referral->referred" />
                                @else
                                    —
                                @endif
                            </td>
                            <td>{{ MembershipWords::day($referral->joinedOn) }}</td>
                            <td><x-status :tone="ReferralWords::statusTone($referral->status)" data-testid="referralStatus">{{ ReferralWords::status($referral->status) }}</x-status></td>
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
            <x-admin.pager :list="$referrals" :cursor="$referrals->nextCursor" :filters="array_keys($kept)" :target="\App\Support\Admin\Lists\ListBar::TARGET" label="Pages of the referrals" footer />
        </section>
    </x-list-bar.results>
</x-layouts.admin>
