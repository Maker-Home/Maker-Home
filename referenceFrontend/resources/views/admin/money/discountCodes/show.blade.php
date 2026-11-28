{{--
    One discount code (App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode, PAY-17), one page in
    two sections under its head (<x-record-head>, the part #codeHead), which stays in view: Back to the list
    of codes, the code's title with its status today ($today the organization's day) beside it, on a narrow
    screen a mark in the status's colour, Edit in Save's place, which opens the code's form in the modal, and
    More, which holds End now for a code not ended, behind its "are you sure"; each is drawn disabled where
    the person may not change the code. Under them the links to the sections, and a refusal of End now
    under the head.

    Summary, one card that is a part of the page (#codeSummary): what it takes off, of which type of line, for whom, its limits, its days and
    its uses. Claims: every claim of the code, released ones included, the newest first, the page's one
    list. Over it stands the list's bar (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\Money\DiscountCodes\DiscountCodeClaimList), whose route is this page, every
    address of it carrying the code's id: one form with Order, sent by its one Apply, then Clear all. Under
    the bar the list's results (<x-list-bar.results>): $claims a page of the API's list, or a ShownRefusal
    where the API refused, said over the rows, with a refusal of Release there too, and its pager, $cursor
    its cursor and $kept the code's id and the address's filters.

    Every press acts in place (public/assets/parts.js). Edit's save and End now redraw the head and the
    summary (ShowDiscountCode::HEAD); Release redraws the list and the summary, whose uses it changes
    (ShowDiscountCode::CLAIMS); Apply, Clear all and the pager redraw the bar and the list. End now and
    Release keep their "are you sure", and a press the API asks a reauthentication of loads the page with the
    dialog that confirms it is you, as before.
--}}
@use('App\Enums\Tone')
@use('App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode')
@use('App\Support\Admin\BillingWords')
@use('App\Support\Admin\Lists\ListBar')
@use('App\Support\Admin\Lists\Steps')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Api\ShownRefusal')
@php
    $status = BillingWords::codeStatus($code, $today);
    $tone = BillingWords::codeTone($status);
@endphp
<x-layouts.admin :title="'Discount code '.$code->code">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="'Discount code '.$code->code" :steps="Steps::backAlone(route('admin.discountCodes.index'), 'the list')" :sections="['codeSummary' => 'Summary', 'codeClaims' => 'Claims']" part="codeHead" :tone="$tone">
        <x-slot:line>
            <x-status :tone="$tone" data-testid="codeStatus">{{ $status }}</x-status>
        </x-slot:line>
        @if ($code->endedAt === null)
            <x-slot:actions>
                <x-permitted-action item operation="changeDiscountCode" label="End now" testid="endCode">
                    <x-confirm-action item id="endCode" testid="endCode" label="End now" :title="'End '.$code->code.' now?'" confirm="End now"
                                      :action="route('admin.discountCodes.end', ['discountCodeId' => $code->id])" :target="\App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode::HEAD"
                                      :etag="RecordTags::forForm(request(), ShowDiscountCode::END_FORM, $code->etag)">
                        <p class="text-secondary">Nobody can use it from now on, whatever its days say, and it cannot be started again. The uses claimed stand.</p>
                    </x-confirm-action>
                </x-permitted-action>
            </x-slot:actions>
        @endif
        <x-slot:act>
            <x-button small variant="primary" :href="route('admin.discountCodes.edit', ['discountCodeId' => $code->id])" modal :target="\App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode::HEAD" testid="editCode" operation="changeDiscountCode">Edit</x-button>
        </x-slot:act>
    </x-record-head>
    <div class="mh-record">
        @include('admin.shared.formRefusal', ['form' => ShowDiscountCode::END_FORM])
        <x-record-section id="codeSummary" title="Summary" card data-mh-part testid="summary">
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
        </x-record-section>
        <x-record-section id="codeClaims" title="Claims" testid="sectionClaims">
            <p class="text-secondary mb-0">Every use an order claimed, released ones included, the newest first.</p>
            <x-list-bar :bar="$bar" label="Claims" />
            <x-list-bar.results>
                <x-card title="Claims" id="claimsTitle" flush :level="3" testid="claims">
                    @include('admin.shared.formRefusal', ['form' => ShowDiscountCode::RELEASE_FORM])
                    @if ($claims instanceof ShownRefusal)
                        <div class="card-body"><x-refusal :refusal="$claims" /></div>
                    @elseif ($claims->items === [])
                        <x-empty testid="noClaims">No claim is in this list.</x-empty>
                    @else
                        <x-table label="Claims" :headings="['Claimed', 'Payer', 'Order', 'Status', '']" actions>
                            @include('admin.money.discountCodes.claimRows', ['claims' => $claims->items, 'discountCodeId' => $code->id])
                        </x-table>
                    @endif
                    @if (! $claims instanceof ShownRefusal)
                        <x-admin.pager :list="$claims" :target="ListBar::TARGET" footer :first="$cursor !== null ? route('admin.discountCodes.show', $kept) : null"
                                       :previous="$claims->previousCursor !== null ? route('admin.discountCodes.show', [...$kept, 'cursor' => $claims->previousCursor]) : null"
                                       :next="$claims->nextCursor !== null ? route('admin.discountCodes.show', [...$kept, 'cursor' => $claims->nextCursor]) : null" label="Pages of the claims" />
                    @endif
                </x-card>
            </x-list-bar.results>
        </x-record-section>
    </div>
</x-layouts.admin>
