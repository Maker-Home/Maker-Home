{{--
    One discount code (App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode, PAY-17): $code as
    read, with its newest claims that stand, $today the organization's day, and Edit, End now
    and Release, each drawn disabled where the person may not make the call it makes. The summary gives what it takes off, of which type of line, for whom, its
    limits, its days and its uses; then its newest claims. It is the Overview tab of the code
    (admin/money/discountCodes/head.blade.php), and the Claims tab holds every claim of it.

    Every press acts in place (public/assets/parts.js). The page's parts: the head, with a refusal of End
    now under it (#codeHead), the region its tabs switch (<x-tab-panel>), the summary (#codeSummary) and the claims, with a refusal of Release over
    them (#claimsList). Edit's save and End now redraw the head and the summary (ShowDiscountCode::HEAD);
    Release redraws the claims and the summary, whose uses it changes (ShowDiscountCode::CLAIMS). End now
    and Release keep their "are you sure", and a press the API asks a reauthentication of loads the page
    with the dialog that confirms it is you, as before.
--}}
@use('App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode')
@use('App\Support\Admin\BillingWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
<x-layouts.admin :title="'Discount code '.$code->code">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.money.discountCodes.head')
    <x-tab-panel>
        @include('admin.shared.done')
        <x-split>
            <x-slot:side>
                <x-card title="Summary" id="summaryTitle" part="codeSummary" testid="summary">
                    <dl class="mb-0">
                        <dt>Description</dt><dd>{{ $code->words }}</dd>
                        <dt>Discount</dt><dd data-testid="takesOff">{{ BillingWords::takesOff($code) }}{{ $code->amountOff !== null ? ', once across the lines it applies to' : ' off each line it applies to' }}</dd>
                        <dt>Applies to</dt><dd>{{ $code->lineType !== null ? MoneyWords::lineType($code->lineType) : 'Any type but a donation' }}</dd>
                        <dt>Who may use it</dt><dd>@if ($code->forPersonId !== null)<a href="{{ route('admin.people.show', ['personId' => $code->forPersonId]) }}" data-testid="forPerson">One person</a>@else Anyone @endif</dd>
                        <dt>Uses</dt><dd data-testid="uses">{{ $code->uses }} of {{ $code->usesAllowed ?? 'no limit' }}</dd>
                        <dt>Uses for each person</dt><dd>{{ $code->usesPerPerson ?? 'No limit' }}</dd>
                        <dt>Valid</dt><dd @class(['mb-0' => $code->endedAt === null])>{{ MembershipWords::day($code->startsOn) }} to {{ MembershipWords::day($code->endsOn, 'no end') }}</dd>
                        @if ($code->endedAt !== null)
                            <dt>Ended</dt><dd class="mb-0" data-testid="endedAt"><x-moment :at="$code->endedAt" /></dd>
                        @endif
                    </dl>
                </x-card>
            </x-slot:side>
            <x-card title="Claims" id="claimsTitle" part="claimsList" flush testid="claims">
                @include('admin.shared.formRefusal', ['form' => ShowDiscountCode::RELEASE_FORM])
                @if ($code->claims === [])
                    <x-empty testid="noClaims">No use of this code stands.</x-empty>
                @else
                    <x-table label="Claims" :headings="['Claimed', 'Payer', 'Order', 'Status', '']" actions>
                        @include('admin.money.discountCodes.claimRows', ['claims' => $code->claims, 'discountCodeId' => $code->id])
                    </x-table>
                @endif
            </x-card>
        </x-split>
    </x-tab-panel>
</x-layouts.admin>
