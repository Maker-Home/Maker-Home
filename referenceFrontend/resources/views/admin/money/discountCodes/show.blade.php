{{--
    One discount code's page, which is its form (App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode,
    PAY-17, ADM-1, D317), in two sections under its head (<x-record-head>, the part #codeHead), which stays in
    view: the way back and stepping ($steps), the code's title with its status today ($today the
    organization's day) beside it, on a narrow screen a mark in the status's colour, Save, which sends the
    form, with Discard and "Unsaved changes", drawn disabled with $saveWhyOff where the person may not change
    codes, and More, which holds End now for a code not ended, behind its "are you sure", drawn disabled where
    the person may not change the code. The head links to Details and Claims. A refusal of End now stands
    under the head as a notice, so it is said in the shell's place for notices when End now acts in place:
    it stands in neither part End now redraws.

    The part #codeDetails holds the form (#codeForm, PATCH to admin.discountCodes.change, acting in place
    and redrawing ShowDiscountCode::DETAILS), with $etag, the code's version tag as the page read it, or the
    one it was sent with where it comes back refused, and the form's refusal; these stand outside its one
    section, Details. Its main column is the card Details: Description, Uses in all, Uses for each person,
    First day and Last day (admin.money.discountCodes.limits), each drawn disabled with the kit's sentence
    where the person may not change codes, and holding what was typed where the form comes back refused. Its
    side is the card Discount, text: what it takes off, of which type of line, who may use it, a link to the
    one person it is for, and when it was ended; and the part #codeUses, which holds no field: how many times
    it is used against its limit, and that a limit lowered below the uses claimed leaves them standing.

    After the form, the section Claims: every claim of the code, released ones included, the newest first,
    the page's one list. Over it stands the list's bar (<x-list-bar>, $bar), drawn from what the list
    declares (App\Http\Controllers\Admin\Money\DiscountCodes\DiscountCodeClaimList), whose route is this
    page, every address of it carrying the code's id: one form with Order, sent by its one Apply, then Clear
    all. Under the bar the list's results (<x-list-bar.results>): $claims a page of the API's list, or a
    ShownRefusal where the API refused, said over the rows, with a refusal of Release there too, and its
    pager, $cursor its cursor and $kept the code's id, the address's filters and the list the page was
    opened from.

    Every press acts in place (public/assets/parts.js). Save, Discard and End now redraw the head and the
    form (ShowDiscountCode::DETAILS), and End now asks first where the form holds changes not saved
    (public/assets/recordHead.js); Release redraws the list, the head and the uses, never the form
    (ShowDiscountCode::CLAIMS), since a claim released leaves the code's version tag as it was; Apply, Clear
    all and the pager redraw the bar and the list. End now and Release keep their "are you sure", and a press
    the API asks a reauthentication of loads the page with the dialog that confirms it is you, as before.
--}}
@use('App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode')
@use('App\Support\Admin\BillingWords')
@use('App\Support\Admin\Lists\ListBar')
@use('App\Support\Admin\MoneyWords')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Api\ShownRefusal')
@php
    $status = BillingWords::codeStatus($code, $today);
    $tone = BillingWords::codeTone($status);
    $form = ShowDiscountCode::FORM;
    $refusal = $faults->refusalFor($form);
    $off = $saveWhyOff !== null;
@endphp
<x-layouts.admin :title="'Discount code '.$code->code">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="'Discount code '.$code->code" :steps="$steps" :sections="['codeDetailsSection' => 'Details', 'codeClaims' => 'Claims']" part="codeHead" :tone="$tone"
                   :form="ShowDiscountCode::FORM_ID" :save-why-off="$saveWhyOff" :discard="route('admin.discountCodes.show', ['discountCodeId' => $code->id, ...$fromList])"
                   :redraw="\App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode::DETAILS" :changed="$faults->form === $form">
        <x-slot:line>
            <x-status :tone="$tone" data-testid="codeStatus">{{ $status }}</x-status>
        </x-slot:line>
        @if ($code->endedAt === null)
            <x-slot:actions>
                <x-permitted-action item operation="changeDiscountCode" label="End now" testid="endCode">
                    <x-confirm-action item id="endCode" testid="endCode" label="End now" :title="'End '.$code->code.' now?'" confirm="End now"
                                      :action="route('admin.discountCodes.end', ['discountCodeId' => $code->id, ...$fromList])" :target="\App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode::DETAILS"
                                      :etag="RecordTags::forForm(request(), ShowDiscountCode::END_FORM, $code->etag)">
                        <x-slot:fields>@foreach ($fromList as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                        <p class="text-secondary">Nobody can use it from now on, whatever its days say, and it cannot be started again. The uses claimed stand.</p>
                    </x-confirm-action>
                </x-permitted-action>
            </x-slot:actions>
        @endif
    </x-record-head>
    <div class="mh-record">
        @include('admin.shared.formRefusal', ['form' => ShowDiscountCode::END_FORM, 'asNotice' => true])
        <div id="codeDetails" data-mh-part>
            <form id="{{ ShowDiscountCode::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.discountCodes.change', ['discountCodeId' => $code->id, ...$fromList]) }}"
                  data-mh-target="{{ \App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode::DETAILS }}" data-testid="codeForm">
                @csrf
                @method('PATCH')
                @foreach ($fromList as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
                <x-record-tag :etag="$etag" />
                @if ($refusal !== null)
                    <div class="mh-record__refusal" data-testid="codeRefused"><x-refusal :refusal="$refusal" /></div>
                @endif
                <x-record-section id="codeDetailsSection" title="Details" testid="sectionDetails">
                    <x-card title="Details" id="codeFieldsTitle" testid="codeFields" :level="3">
                        <x-field :form="$form" :faults="$faults" field="words" label="Description" :value="$code->words" :required="! $off" hint="As the invoice line it takes something off shows it." autocomplete="off" :no-permission="$off" />
                        @include('admin.money.discountCodes.eligibleAffiliations', ['affiliationTypeId' => $code->affiliationType?->id ?? '', 'affiliationTypeName' => $code->affiliationType?->name, 'byItself' => $code->appliesByItself, 'off' => $off])
                        @include('admin.money.discountCodes.limits', ['byItself' => $code->appliesByItself, 'usesAllowed' => (string) ($code->usesAllowed ?? ''), 'usesPerPerson' => (string) ($code->usesPerPerson ?? ''), 'startsOn' => $code->startsOn, 'endsOn' => $code->endsOn ?? '', 'off' => $off])
                    </x-card>
                    <x-slot:side>
                        <x-card title="Discount" id="codeDiscountTitle" testid="summary" :level="3">
                            <dl class="mb-0">
                                <dt>Discount</dt><dd data-testid="takesOff">{{ BillingWords::takesOff($code) }}{{ $code->amountOff !== null ? ', once across the lines it applies to' : ' off each line it applies to' }}</dd>
                                <dt>Applies to</dt><dd>{{ $code->lineType !== null ? MoneyWords::lineType($code->lineType) : 'Any type but a donation' }}</dd>
                                <dt>Who may use it</dt><dd>@if ($code->forPersonId !== null)<a href="{{ route('admin.people.show', ['personId' => $code->forPersonId]) }}" data-testid="forPerson">One person</a>@elseif ($code->affiliationType !== null)<span data-testid="forAffiliation">For the {{ $code->affiliationType->name }} affiliation</span>@else Anyone @endif</dd>
                                <dt>Applies by itself</dt><dd data-testid="byItself">{{ $code->appliesByItself ? 'Yes, anyone with the affiliation gets it with no code typed' : 'No, the code is typed' }}</dd>
                                @if ($code->endedAt !== null)
                                    <dt>Ended</dt><dd data-testid="endedAt"><x-moment :at="$code->endedAt" /></dd>
                                @endif
                            </dl>
                            <div id="codeUses" data-mh-part class="mt-3" data-testid="uses">
                                <div>Used {{ $code->uses }} {{ $code->uses === 1 ? 'time' : 'times' }} of {{ $code->usesAllowed ?? 'no limit' }}.</div>
                                <div class="form-hint">What it takes off never changes. A limit lowered below the uses claimed leaves them standing and refuses the next.</div>
                            </div>
                        </x-card>
                    </x-slot:side>
                </x-record-section>
            </form>
        </div>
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
                            @include('admin.money.discountCodes.claimRows', ['claims' => $claims->items, 'discountCodeId' => $code->id, 'fromList' => $fromList])
                        </x-table>
                    @endif
                    @if (! $claims instanceof ShownRefusal)
                        <x-pager :list="$claims" :target="ListBar::TARGET" footer :first="$cursor !== null ? route('admin.discountCodes.show', $kept) : null"
                                       :previous="$claims->previousCursor !== null ? route('admin.discountCodes.show', [...$kept, 'cursor' => $claims->previousCursor]) : null"
                                       :next="$claims->nextCursor !== null ? route('admin.discountCodes.show', [...$kept, 'cursor' => $claims->nextCursor]) : null" label="Pages of the claims" />
                    @endif
                </x-card>
            </x-list-bar.results>
        </x-record-section>
    </div>
</x-layouts.admin>
