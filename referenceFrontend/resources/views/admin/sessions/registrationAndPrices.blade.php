{{--
    A session's group Registration and cancellation, and a new program's prices, terms and Store items on New
    session (docs/design.md EVT-1, EVT-7, EVT-43, EVT-45), each part drawn where `parts` names it:
    - `sessionTerms`: the session's own Registration and cancellation (admin.shared.termsFields) from $terms:
      `closes`, `cancel` and `refund`, behind the switch Use the program's terms. On New session ($newPage) it
      is on from the start, its values the program's, each null for the organization's setting, and its
      fields in their own group (SessionInput::SESSION_TERMS). On a session's page it is on where $termsFollow
      says the session's three equal the program's, turning it on sends the program's, and the line under it
      says the program's ($programTermsWords). $termsInForce is the terms in force it draws a row stated by
      none from: the session's `effectiveTerms`, or on New session its program's. $termsNoPermission draws it
      disabled with the kit's sentence.
    - `guests`: the guests each person may bring and when a seat frees (admin.sessions.guestFields). The
      caller draws both only where people register for the program here.
    - `programPrices`: a new program's pricing levels and seats (admin.shared.pricingLevels) in $currency.
    - `programTerms`: a new program's Registration and cancellation, which each session of it starts with,
      with Switch pricing level and Refund materials fee, from $values, a row left empty drawn as the
      organization's `sessionTerms` give it.
    - `items`: a new program's Store items (admin.store.listedFields, EVT-45), where $itemRows is given, with
      $itemsWhyOff the kit's sentence where the person may not choose.

    It draws its fields alone: where it stands is the caller's. $form is the form's name, $faults the page's
    faults, $values each field's value as the record holds it, $now the value a field stands at
    (SessionDetailsDrawn), and $fromLabel, where not null, says that a field left empty is the session's it
    starts from.
--}}
@use('App\Http\Controllers\Admin\Sessions\SessionInput')
@use('App\Support\Admin\Sessions\PricingLevelForm')
@use('App\Support\Admin\Sessions\TermsForm')
@use('App\Support\Admin\Sessions\TermsInForce')
@inject('termsOrganization', 'App\Services\Admin\OrganizationTime')
@php
    $parts ??= [];
    $newPage ??= false;
    $draws = static fn (string $part): bool => in_array($part, $parts, true);
@endphp
@if ($draws('sessionTerms') && ($terms ?? null) !== null)
    @include('admin.shared.termsFields', ['form' => $form, 'faults' => $faults, 'closes' => $terms['closes'], 'cancel' => $terms['cancel'], 'refund' => $terms['refund'],
        'fromLabel' => $fromLabel, 'startWord' => 'session', 'noPermission' => $termsNoPermission ?? false,
        'followsProgram' => $newPage && $fromLabel === null, 'group' => $newPage && $fromLabel === null ? SessionInput::SESSION_TERMS : null,
        'programSwitch' => $newPage ? null : ($termsFollow ?? false), 'programTermsWords' => $programTermsWords ?? null, 'inForce' => $termsInForce ?? null])
@endif
@if ($draws('guests'))
<fieldset class="mb-3" data-testid="guestsAndWaitlist">
    <legend class="visually-hidden">Guests and when a seat frees</legend>
    @include('admin.sessions.guestFields')
</fieldset>
@endif
@if ($draws('programPrices'))
    @include('admin.shared.pricingLevels', ['form' => $form, 'levels' => null, 'currency' => $currency ?? '', 'rowTaxChoices' => null, 'seats' => $values['seats'] ?? '', 'seatsHint' => null])
@endif
@if ($draws('programTerms'))
    @php
        $changeDrawn = $values[TermsForm::CHANGE] ?? '';
        $optionChange = ['hours' => ctype_digit($changeDrawn) ? (int) $changeDrawn : null, 'allowed' => $changeDrawn !== TermsForm::NONE];
        $materialsFee = ['keepsFee' => in_array($now(PricingLevelForm::KEEPS_FEE), ['1', '0'], true) ? $now(PricingLevelForm::KEEPS_FEE) : ''];
    @endphp
    @include('admin.shared.termsFields', ['form' => $form, 'faults' => $faults, 'closes' => null, 'cancel' => null, 'refund' => null,
        'lineWords' => 'Each new session of it starts with these as its own. A row left empty follows the organization\'s setting.', 'optionChange' => $optionChange, 'materialsFee' => $materialsFee, 'startWord' => 'session', 'recordWord' => 'program',
        'inForce' => TermsInForce::of($termsOrganization->organization()?->sessionTerms)])
@endif
@if ($draws('items') && ($itemRows ?? null) !== null)
    @include('admin.store.listedFields', ['rows' => $itemRows, 'listed' => '', 'form' => $form, 'whyOff' => $itemsWhyOff])
@endif
