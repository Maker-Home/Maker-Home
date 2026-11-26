{{--
    The member's referrals (App\Http\Controllers\Portal\Referrals\ShowReferrals, REF-1, REF-4). The card
    "Your link" says that referrals are for members in good standing. Where the person has no code yet,
    "Get my link", which acts in place and redraws this card (ShowReferrals::LINK), with its refusal drawn
    in it in the server's words, and which is drawn disabled with the kit's sentence for a person who may
    not refer anyone, and Get my link drawn disabled where they may not make their link ($mayGetLink); then their link ($link) in a field to select, with Copy, which
    assets/copy.js shows and works (with script off it is not drawn), and the code beside it, or the code
    alone where the server gives no link. A refusal of the link's read is drawn in its place ($linkRefused).
    The card "Your referrals" (ShowReferrals::LIST), where the referrals were read, which they never are for
    a person who may not refer: "{n} pending, {n} rewarded" from their record ($counts), then the referrals
    they made ($referrals), the newest first, each with the day joined and its status, a page at a time, or
    the refusal of the list ($referralsRefused). The person referred is never drawn.
--}}
@use('App\Http\Controllers\Portal\Referrals\ShowReferrals')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\ReferralWords')
@php
    $refusal = $faults->refusalFor(ShowReferrals::FORM);
@endphp
<x-layouts.portal :title="ShowReferrals::TITLE">
    <x-slot:scripts>
        <script src="/assets/copy.js?v={{ (int) filemtime(public_path('assets/copy.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="ShowReferrals::TITLE">Give your link to a person who may join. Once they have stayed a member for a while, you are given a reward.</x-page-header>
    @include('admin.shared.done')

    <x-card plain title="Your link" id="referralLinkTitle" part="referralLink" testid="referralLink" class="mb-3">
        @if ($refusal !== null)
            <div class="mb-3" data-testid="referralLinkRefused"><x-refusal :refusal="$refusal" /></div>
        @endif
        <p data-testid="referralsForMembers">{{ ShowReferrals::FOR_MEMBERS }}</p>
        @if ($linkRefused !== null)
            <div data-testid="referralLinkReadRefused"><x-refusal :refusal="$linkRefused" /></div>
        @elseif ($link !== null)
            @if ($link->link !== null)
                <label class="form-label" for="referralLinkAddress">Your link</label>
                <div class="input-group mb-2">
                    <input type="text" class="form-control font-monospace" id="referralLinkAddress" value="{{ $link->link }}" readonly autocomplete="off" spellcheck="false" data-testid="referralLinkAddress">
                    <button type="button" class="btn" data-mh-copy="referralLinkAddress" hidden>Copy</button>
                </div>
            @endif
            <p class="mb-0">Your code: <code data-testid="referralCode">{{ $link->code }}</code></p>
        @else
            <x-permitted-action :when="$mayGetLink" label="Get my link" testid="getReferralLink">
                <form method="post" action="{{ route('portal.referrals.code') }}" data-testid="getReferralLinkForm" data-mh-target="{{ \App\Http\Controllers\Portal\Referrals\ShowReferrals::LINK }}">
                    @csrf
                    @method('PUT')
                    <button type="submit" class="btn btn-primary" data-testid="getReferralLink">Get my link</button>
                </form>
            </x-permitted-action>
        @endif
    </x-card>

    @if ($referrals !== null || $referralsRefused !== null)
        <x-card title="Your referrals" id="referralsTitle" part="referralsList" testid="referrals" flush>
            @if ($counts !== null)
                <div class="card-body pb-0"><p data-testid="referralCounts">{{ $counts->pending }} pending, {{ $counts->rewarded }} rewarded</p></div>
            @endif
            @if ($referralsRefused !== null)
                <div class="card-body"><x-refusal :refusal="$referralsRefused" /></div>
            @elseif ($referrals === null || $referrals->items === [])
                <div class="card-body"><x-empty icon="user" testid="noReferrals">Nobody has joined with your link yet.</x-empty></div>
            @else
                <x-table label="Your referrals" :headings="['Joined', 'Status']">
                    @foreach ($referrals->items as $referral)
                        <tr data-testid="referralRow">
                            <td>{{ MembershipWords::day($referral->joinedOn) }}</td>
                            <td><span class="{{ ReferralWords::statusBadge($referral->status) }}" data-testid="referralStatus">{{ ReferralWords::status($referral->status) }}</span></td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            @if ($referrals !== null)
                <x-admin.pager :list="$referrals" :cursor="$referrals->nextCursor" :target="ShowReferrals::LIST" label="More of your referrals" footer />
            @endif
        </x-card>
    @endif
</x-layouts.portal>
