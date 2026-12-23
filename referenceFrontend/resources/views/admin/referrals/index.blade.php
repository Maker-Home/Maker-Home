{{--
    The admin's Referrals page: the card Referral program, with Edit in its head, and under it the referrals, a
    page at a time under the list's bar (REF-1, REF-2, REF-3, REF-4). $program is the four settings as read, a
    refusal fit to show, or null where the person may not read the settings, which the card then says with the
    kit's sentence; $currency the organization's, which the credit is in; $referrals a page of the API's list,
    newest first; $bar the list's bar, with Status, Referrer and Referred person, a person's page leading here
    with Referrer set. Edit opens its form's own page in a modal, drawn disabled where the person may not set
    settings, and its Save redraws the card in place; the bar and the list redraw in place and the address
    follows. A row names the member who referred and the person who joined, each leading to their page, the day
    joined, the status, why it earned no reward, the day it qualifies while pending, and the reward it gave,
    free months leading to the membership they were given to. On a phone the table is a stack of blocks.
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
            <x-pager :list="$referrals" :cursor="$referrals->nextCursor" :filters="array_keys($kept)" :target="\App\Support\Admin\Lists\ListBar::TARGET" label="Pages of the referrals" footer />
        </section>
    </x-list-bar.results>
</x-layouts.admin>
