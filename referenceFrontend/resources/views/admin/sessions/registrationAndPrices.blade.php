{{--
    A session's group Registration and cancellation, and a new program's prices, terms and Store items on New
    session, in the parts `sessionTerms`, `guests`, `programPrices`, `programTerms` and `items`, each drawn
    where `parts` names it (EVT-1, EVT-7, EVT-43, EVT-45). $form is the form's name, $faults the page's faults,
    $values each field's value as the record holds it, $now the value a field stands at, and $fromLabel, where
    not null, that a field left empty is the session's it starts from; $terms the session's own `closes`,
    `cancel` and `refund`, behind the switch Use the program's terms, on from the start on New session
    ($newPage) and where $termsFollow says the three equal the program's, turning it on sending the program's,
    with $programTermsWords the line under it and $termsInForce the terms a row stated by none takes,
    $termsNoPermission drawing it disabled with the kit's sentence; $currency the currency a new program's
    prices are typed in; $itemRows a new program's store items and $itemsWhyOff the kit's sentence where the
    person may not choose. The caller draws the session's terms and guests only where people register for the
    program here; a new program's terms row left empty is drawn as the organization's setting gives it. It draws
    its fields alone: where it stands is the caller's.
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
