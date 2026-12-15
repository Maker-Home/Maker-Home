{{--
    A session's group Registration and cancellation, and a new program's prices, terms and Store items on New
    session (docs/design.md EVT-1, EVT-7, EVT-43, EVT-45), each part drawn where `parts` names it:
    - `registration`: required here, or not needed, each a radio button with a short line where it needs one,
      with the line that prices and seats are the program's.
    - `sessionTerms`: while people register here, the session's own Registration and cancellation
      (admin.shared.termsFields) from $terms: `closes`, `cancel` and `refund`. On New session ($newPage) it
      stands behind the switch Use the program's terms, on from the start, its values the program's where it
      is known, each null for the organization's setting, and its fields in their own group
      (SessionInput::SESSION_TERMS); on a session's page it is the session's own, behind Use the
      organization's settings. $termsNoPermission draws it disabled with the kit's sentence.
    - `guests`: the guests each person may bring and when a seat frees (admin.sessions.guestFields), while
      people register here.
    - `programPrices`: a new program's pricing levels and seats (admin.shared.pricingLevels) in $currency.
    - `programTerms`: a new program's Registration and cancellation, which each session of it starts with,
      with Switch pricing level and Refund materials fee, from $values.
    - `items`: a new program's Store items (admin.store.listedFields, EVT-45), where $itemRows is given, with
      $itemsWhyOff the kit's sentence where the person may not choose.

    It draws its fields alone: where it stands is the caller's. $form is the form's name, $faults the page's
    faults, $values each field's value as the record holds it, $now the value a field stands at
    (SessionDetailsDrawn), and $fromLabel, where not null, says that a field left empty is the session's it
    starts from.
--}}
@use('App\ApiClient\SessionRegistration')
@use('App\Http\Controllers\Admin\Sessions\SessionInput')
@use('App\Support\Admin\Sessions\PricingLevelForm')
@use('App\Support\Admin\Sessions\TermsForm')
@php
    $parts ??= [];
    $newPage ??= false;
    $registrationChoices = [
        SessionRegistration::Here->value => ['Required: people register here', null],
        SessionRegistration::None->value => ['Not needed: just show up', 'It is free.'],
    ];
    // The choice of registration the form is drawn with: none chosen where it stands at none offered.
    $registrationNow = isset($now) && isset($registrationChoices[$now('registration')]) ? $now('registration') : null;
    $draws = static fn (string $part): bool => in_array($part, $parts, true);
@endphp
@if ($draws('registration'))
<x-choices class="mb-3" data-testid="registrationChoices" name="registration" :id="$form.'-registration'" label="Registration" stacked :hide-label="false" :value="$now('registration')"
           :choices="array_map(static fn (array $choice): string => $choice[0], $registrationChoices)"
           :hints="array_filter(array_map(static fn (array $choice): ?string => $choice[1], $registrationChoices), static fn (?string $line): bool => $line !== null)"
           :hint="$fromLabel" :form="$form" :faults="$faults" field="registration" />
<p class="form-hint mb-3" data-testid="pricesOnTheProgram">Prices and seats are the program's, for every session of it.</p>
@endif
@if ($draws('sessionTerms') && ($terms ?? null) !== null)
    @include('admin.shared.termsFields', ['form' => $form, 'faults' => $faults, 'closes' => $terms['closes'], 'cancel' => $terms['cancel'], 'refund' => $terms['refund'],
        'fromLabel' => $fromLabel, 'shownWhen' => 'registration:'.SessionRegistration::Here->value, 'shownCurrent' => $registrationNow,
        'startWord' => 'session', 'noPermission' => $termsNoPermission ?? false,
        'followsProgram' => $newPage && $fromLabel === null, 'group' => $newPage && $fromLabel === null ? SessionInput::SESSION_TERMS : null])
@endif
@if ($draws('guests'))
<x-fits as="fieldset" class="mb-3" :when="'registration:'.SessionRegistration::Here->value" :current="$registrationNow" data-testid="guestsAndWaitlist">
    <legend class="visually-hidden">Guests and when a seat frees, where people register here</legend>
    @include('admin.sessions.guestFields')
</x-fits>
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
        'lineWords' => 'Each new session of it starts with these as its own. A row left empty follows the organization\'s setting.', 'optionChange' => $optionChange, 'materialsFee' => $materialsFee, 'startWord' => 'session', 'recordWord' => 'program'])
@endif
@if ($draws('items') && ($itemRows ?? null) !== null)
    @include('admin.store.listedFields', ['rows' => $itemRows, 'listed' => '', 'form' => $form, 'whyOff' => $itemsWhyOff])
@endif
