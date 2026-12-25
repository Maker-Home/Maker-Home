{{--
    A new discount code's page (App\Http\Controllers\Admin\Money\DiscountCodes\ShowCreateDiscountCode,
    PAY-17, D317), which the list's New discount code leads to: a page that is its form, under the record
    head (<x-record-head>, the part #newCodeHead) with Back alone to the list ($steps), Create where Save
    stands, and no More and no Discard. It is one section, so the head draws no links. The form
    (#newCodeForm) is sent as a page (data-mh-page) to admin.discountCodes.store, its refusal drawn at the top
    of it and a field's beside the field with what was typed kept and the head marked as holding changes,
    and Create can be pressed from the start. Where the person may not make a code ($saveWhyOff) the fields
    and Create are drawn disabled with the kit's sentence. $currency is the organization's, which an amount
    is typed in, $today the first day offered, and $affiliationTypes the affiliation types not retired. The code,
    what it is, the type of line it applies to, an amount or a percentage off (the fields of the one not
    chosen hidden, <x-fits>), whom it applies to (admin.money.discountCodes.eligibleAffiliations), and its limits
    (admin.money.discountCodes.limits). The form carries $idempotencyKey, so a second press makes one code.
    Create leads to the new code's page.
--}}
@use('App\ApiClient\CreateDiscountCodeRequestLineType')
@use('App\Http\Controllers\Admin\Money\DiscountCodes\ShowCreateDiscountCode')
@use('App\Http\Controllers\Admin\Money\MoneyForms')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyWords')
@php
    $form = ShowCreateDiscountCode::FORM;
    $refused = $faults->form === $form;
    $off = $refused ? (string) old('off', 'amount') : 'amount';
    $chosenType = $refused ? (string) old('lineType', '') : '';
    $offChosen = $off === 'share' ? 'share' : 'amount';
    $byItself = $refused && old('appliesByItself') === '1';
@endphp
<x-layouts.admin title="New discount code">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head title="New discount code" :steps="$steps" :form="ShowCreateDiscountCode::FORM_ID" save="Create" :save-why-off="$saveWhyOff" part="newCodeHead" :changed="$refused" />
    <div id="newCodeBody" class="mh-record">
        <p class="text-secondary mh-record__line" data-testid="newCodeLine">What a code takes off never changes once it is created. A lower price for one sponsored member is a code for that person.</p>
        <form id="{{ ShowCreateDiscountCode::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.discountCodes.store') }}" data-mh-page data-testid="createCodeForm">
            @csrf
            <input type="hidden" name="{{ MoneyForms::CURRENCY }}" value="{{ $currency }}">
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            @if ($faults->refusalFor($form) !== null)
                <div class="mh-record__refusal" data-testid="createCodeRefused"><x-refusal :refusal="$faults->refusalFor($form)" /></div>
            @endif
            @if ($saveWhyOff !== null)
                <div class="form-hint mb-3" data-testid="createCodeNoPermission">{{ $saveWhyOff }}</div>
            @endif
            <fieldset @disabled($saveWhyOff !== null) class="mh-record__fields">
                <x-record-section id="newCodeDetails" title="Details" card testid="sectionDetails">
                    <x-field :form="$form" :faults="$faults" field="code" label="Code" width="medium" value="" required hint="Six to forty letters, digits and dashes. It is kept in capitals." autocomplete="off" />
                    <x-field :form="$form" :faults="$faults" field="words" label="Description" value="" required hint="As the invoice line it takes something off shows it." autocomplete="off" />
                    <x-field :form="$form" :faults="$faults" field="lineType" id="createCode-lineType" label="Applies to" type="select">
                        <option value="" @selected($chosenType === '')>Any type but a donation</option>
                        @foreach (CreateDiscountCodeRequestLineType::cases() as $type)
                            <option value="{{ $type->value }}" @selected($chosenType === $type->value)>{{ MoneyWords::lineType($type->value) }}</option>
                        @endforeach
                    </x-field>
                    <x-choices class="mb-3" name="off" label="Discount" required stacked :hide-label="false" :value="$offChosen"
                               :choices="['amount' => 'An amount, once across the lines it applies to', 'share' => 'A percentage off each line it applies to']" />
                    <x-fits when="off:amount" :current="$offChosen">
                        <x-field :form="$form" :faults="$faults" field="amountOff" :label="'Amount, in '.$currency" width="short" value="" autocomplete="off" />
                    </x-fits>
                    <x-fits when="off:share" :current="$offChosen">
                        <x-field :form="$form" :faults="$faults" field="shareOff" label="Percentage" width="short" value="" hint="Such as 25 for a quarter off." api-field="shareOffMillionths" autocomplete="off" />
                    </x-fits>
                    @include('admin.money.discountCodes.eligibleAffiliations', ['affiliationTypeId' => $refused ? (string) old('affiliationTypeId', '') : '', 'byItself' => $byItself])
                    @include('admin.money.discountCodes.limits', ['usesAllowed' => '', 'usesPerPerson' => '', 'startsOn' => $today, 'endsOn' => '', 'byItself' => $byItself])
                </x-record-section>
            </fieldset>
        </form>
    </div>
</x-layouts.admin>
