{{--
    The pricing levels of a program or a session, on the forms that make and change them: a table of one row for
    each level, eight at most, with Remove on each and "+ Add pricing level" under them, and the seats limited
    by one number for the record or by a number on each level, never both (EVT-6, EVT-43). $form is the form's
    name; $levels the record's levels as the API answered them, or null for a new one; $currency the
    organization's currency each price is typed in, empty where it could not be read, when no price can be
    typed; $drawnField, where given, the hidden field that carries what the form drew, so a change sends the
    levels only where they were typed otherwise; $seats the record's own seats as it stands, empty for none;
    $rowTaxChoices, on the forms that make a program or a session, the classes for each row's own tax class,
    since a level has no id until it is made, null drawing none; $seatsHint a further sentence of the hint under
    the legend. A level's name is asked only where there are several; a price left empty is not set, never zero;
    the fieldset carries a mark that the rows were drawn, so a list left with no rows is sent empty and refused,
    and a fieldset drawn disabled sends nothing. With several rows a last row, Total seats, holds the record's
    own switch and number, and with one row that row is hidden and the row's number is the record's; with script
    a number on a level turns the total row into words and a total sets every level to No limit, and with script
    off every cell is sent and the API refuses both set at once. After a refusal, or a press of Add or Remove
    with script off, the rows are drawn as typed, a refusal of the whole list above the rows and one of a row's
    field beside that field. On a phone each row stands as a small card.
--}}
@use('App\Support\Admin\Sessions\PricingLevelForm')
@php
    $levelsTyped = $faults->form === $form && is_array(old(PricingLevelForm::FIELD));
    $levelRows = $levelsTyped ? PricingLevelForm::rowsTyped(old(PricingLevelForm::FIELD)) : PricingLevelForm::rowsOf($levels);
    $levelsFault = $faults->fieldFor($form, PricingLevelForm::FIELD);
    $seats ??= '';
    $seatsTyped = $faults->form === $form ? old(PricingLevelForm::SEATS) : null;
    $levelRows = PricingLevelForm::withRecordSeats($levelRows, is_string($seatsTyped) ? $seatsTyped : $seats);
    $totalShown = count($levelRows) > 1;
    $totalSeats = $totalShown ? (is_string($seatsTyped) ? $seatsTyped : $seats) : '';
    $totalSwitch = $faults->form === $form ? old(PricingLevelForm::SEATS_NO_LIMIT) : null;
    $totalNoLimit = is_string($totalSwitch) ? $totalSwitch === '1' : trim($totalSeats) === '';
    $levelLimits = array_values(array_map(static fn (array $row): ?int => ctype_digit(trim($row['limit'])) ? (int) trim($row['limit']) : null, $levelRows));
@endphp
@if (($drawnField ?? null) !== null)
    <input type="hidden" name="{{ $drawnField }}" value="{{ PricingLevelForm::signatureOf($levels) }}">
@endif
<fieldset class="mb-3" data-testid="pricingLevelsField">
    <legend class="form-label">Pricing levels and seats{{ $currency !== '' ? ', in '.$currency : '' }}</legend>
    <input type="hidden" name="{{ PricingLevelForm::DRAWN }}" value="1">
    <p class="form-hint mt-0">Each before tax. Empty is not set, and 0 is free. Add a level for each way it can be registered for, such as Regular and VIP, or a kit of each type; give each a name where there are several. {{ PricingLevelForm::SEATS_HINT }}{{ ($seatsHint ?? null) !== null ? ' '.$seatsHint : '' }}</p>
    @if ($currency === '')
        <p class="text-secondary small" data-testid="noCurrency">The organization's currency could not be read just now, so a price cannot be entered. Try again in a moment.</p>
    @endif
    @if ($levelsFault !== null)
        <div class="invalid-feedback d-block mb-2" data-testid="pricingLevelsRefused">{{ $levelsFault }}</div>
    @endif
    <x-repeater :name="PricingLevelForm::FIELD" thing="pricing level" :rows="$levelRows" :blank="PricingLevelForm::BLANK" row="admin.shared.pricingLevelRow" testid="pricingLevelRow"
                :columns="['Level and description' => 'text', 'Member' => 'money', 'Nonmember' => 'money', 'Materials fee' => 'money', 'Seats' => 'count']"
                :most="8" most-words="A program or a session offers eight pricing levels at most."
                :with="['form' => $form, 'faults' => $faults, 'currency' => $currency, 'taxChoices' => $rowTaxChoices ?? null]">
        <x-slot:foot>
            <tr data-mh-seats-total data-testid="totalSeats" @if (! $totalShown) hidden @endif>
                <th scope="row" colspan="4">Total seats, all levels together</th>
                <td>
                    <input type="hidden" name="{{ PricingLevelForm::SEATS_NO_LIMIT }}" value="0">
                    <div class="mh-seat-limit" data-mh-seats-total-fields>
                        <x-field :form="$form" :faults="$faults" :field="PricingLevelForm::SEATS_NO_LIMIT" label="No limit" type="switch" value="1" :checked="$totalNoLimit" data-mh-seats-switch testid="totalNoLimit" />
                        <x-fits :when="PricingLevelForm::SEATS_NO_LIMIT.':'" :current="$totalNoLimit">
                            <x-field :form="$form" :faults="$faults" :field="PricingLevelForm::SEATS" label="Total seats" type="number" width="short" :value="$totalSeats" min="0" hide-label testid="totalSeatsNumber" />
                        </x-fits>
                    </div>
                    <span class="text-secondary" data-mh-seats-total-words data-testid="totalSeatsWords" hidden>{{ PricingLevelForm::totalWords($levelLimits) }}</span>
                </td>
                <td></td>
            </tr>
        </x-slot:foot>
    </x-repeater>
</fieldset>
