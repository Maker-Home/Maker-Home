{{--
    One discount code (App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode, PAY-17): $code as
    read, with its newest claims that stand, $today the organization's day, and $mayManage whether Edit, End
    now and Release work; each is drawn disabled where not. The summary gives what it takes off, of which type of line, for whom, its
    limits, its days and its uses; then its claims, leading to every claim of the code.

    Every press acts in place (public/assets/parts.js). The page's parts: the head, with a refusal of End
    now under it (#codeHead), the summary (#codeSummary) and the claims, with a refusal of Release over
    them (#claimsList). Edit's save and End now redraw the head and the summary (ShowDiscountCode::HEAD);
    Release redraws the claims and the summary, whose uses it changes (ShowDiscountCode::CLAIMS). End now
    and Release keep their "are you sure", and a press the API asks a reauthentication of loads the page
    with the dialog that confirms it is you, as before.
--}}
@use('App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode')
@use('App\Support\Admin\BillingWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@php($status = BillingWords::codeStatus($code, $today))
<x-layouts.admin :title="'Discount code '.$code->code">
    <div id="codeHead" data-mh-part>
        <x-page-header :title="'Discount code '.$code->code" :back="route('admin.discountCodes.index')" back-label="Discount codes">
            <span class="{{ BillingWords::codeBadge($status) }}" data-testid="codeStatus">{{ $status }}</span>
            <x-slot:actions>
                <div class="btn-list">
                    <x-permitted-action :when="$mayManage" label="Edit" testid="editCode">
                        <a class="btn btn-outline-primary" href="{{ route('admin.discountCodes.edit', ['discountCodeId' => $code->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode::HEAD }}" data-testid="editCode">Edit</a>
                    </x-permitted-action>
                    @if ($code->endedAt === null)
                        <x-permitted-action :when="$mayManage" label="End now" testid="endCode">
                            <x-confirm-action id="endCode" testid="endCode" label="End now" :title="'End '.$code->code.' now?'" confirm="End now"
                                              :action="route('admin.discountCodes.end', ['discountCodeId' => $code->id])" :target="\App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode::HEAD">
                                <p class="text-secondary">Nobody can use it from now on, whatever its days say, and it cannot be started again. The uses claimed stand.</p>
                            </x-confirm-action>
                        </x-permitted-action>
                    @endif
                </div>
            </x-slot:actions>
        </x-page-header>
        @include('admin.shared.formRefusal', ['form' => ShowDiscountCode::END_FORM])
    </div>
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
        <x-card title="Claims" id="claimsTitle" part="claimsList" flush testid="claims" :href="route('admin.discountCodes.claims', ['discountCodeId' => $code->id])" more="All claims">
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
</x-layouts.admin>
