{{--
    The pricing levels of a program or a session, on the forms that make and change them (docs/design.md
    EVT-43, App\Support\Admin\Sessions\PricingLevelForm): one row for each level it offers, none for a new
    record, each a name, a line of description, a member's price, a nonmember's price, a materials fee and
    the most registrations of it at one session, with Remove, and "+ Add pricing level" under them (<x-repeater>,
    admin.shared.pricingLevelRow), eight at most. The levels are a table, one row each under the columns' head,
    and on a phone each stands as a small card; the hint under the legend says once what the fields take. A level's name is asked only where there are several: with
    one, it may be left empty and no page names it. Each price is typed in $currency, the organization's
    currency (empty where it could not be read, and then no price can be typed); empty is not set, never
    zero. $form is the form's name; $levels the record's levels as the API answered them, or null for a new
    one; $drawnField, where given, the name of the hidden field that carries what the form drew, so a change
    sends the levels only where they were typed otherwise. The fieldset carries the hidden
    PricingLevelForm::DRAWN, so a list left with no rows is sent empty and refused, and a fieldset drawn
    disabled sends nothing. After a refusal, or a press of Add or Remove with
    script off, the rows are drawn as they were typed. A refusal of the whole list is drawn above the rows,
    and one of a row's field beside that field. $rowTaxChoices, given on the forms that make a program or a
    session (App\Http\Controllers\Admin\Programs\TaxClassChoices::choices()), draws each row's own tax
    class of the seat and of the materials fee, since a level has no id until it is made
    (App\Support\Admin\Sessions\LevelTaxClasses); null draws none.

    Seats are limited by one number for the record or by a number on each level, never both (docs/design.md
    EVT-43, EVT-6), and the table holds both: each row's Seats cell is a switch No limit, on where the level
    has no number, with the level's number beside it while it is off (<x-fits>). With several rows a last
    row, Total seats, all levels together, holds the same switch and number for the record's own seats
    ($seats, as the record stands, empty for none); with one row that row is drawn hidden and the row's
    number is the record's (PricingLevelForm::withRecordSeats(), keptSeatLimit()). public/assets/seatLimits.js
    keeps the two apart as the person types: a number on a level turns the total row into words, the
    levels' numbers joined ("6 and no limit"), and a total sets every level to No limit; it shows the total
    row as a second row is added, moving the one row's number into it, and hides it as the last but one is
    removed, moving the total back. With script off every cell is drawn and sent, and the API refuses both
    set at once; the refusal is drawn where it names its field. $seatsHint, where given, is a further
    sentence of the hint under the legend.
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
