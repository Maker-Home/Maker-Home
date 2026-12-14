{{--
    An event's section Registration and prices, as the event's page draws it, a new event's among them
    (docs/design.md EVT-1, EVT-43, EVT-45), in four parts, each drawn where `parts` names it, or all four where
    it is null:
    - `registration`: required here, not needed, or on another site, each a radio button with a short line
      where it needs one.
    - `prices`: while people register here (<x-fits>), a class's prices, materials fee, seats,
      length and tax classes, its course's, drawn read only from $classCourse (the course as readCourse
      answered it, or a ShownRefusal, or null where no course is known yet) and $classTaxClasses
      (App\Http\Controllers\Admin\Courses\CourseTaxClasses::forClass()), with a link to the course, and the
      class's levels that are sold out named under them. An existing class's prices, seats and length are
      drawn from its own read ($classEvent), which answers its course's while it follows it and what it
      recorded once over or canceled, and its sold out levels, which are the event's alone; where
      $ownPrices says so, a general event's pricing levels (admin.shared.pricingLevels, $levels, null for a
      new event, in $currency; a class's are given too, for what is sold out), the tax classes of the seat and of the materials fee with on whose advice,
      on a new event that starts from none each level's in its row (admin.shared.pricingLevelRow)
      ($taxChoices, App\Http\Controllers\Admin\Events\EventTaxClasses::choices(), null where none is
      asked): only while at least one class is taxed, disabled with the kit's sentence for a person who may
      not set them, and the table's refusal in their place where it could not be read, with the levels that
      are sold out named under them. Its seat
      limit, one number with its seats or a number on each level, stands above its levels, drawn with them;
      on a duplicate, the first choice leaves the limit as in the event it starts from.
    - `terms`: for either, while people register here, the group Registration and cancellation
      (admin.shared.termsFields) from $terms: `closes`, `cancel` and `refund`, the values the event holds,
      or a new class's course's, each null for the organization's setting, and `classLine`, the line a
      class's form says under the legend; with them, where $ownPrices says so, a general event's change of
      option and whether the materials fee is kept, from $values. $termsNoPermission draws them disabled
      with the kit's sentence.
    - `guests`: for either, the guests each person may bring and when a seat frees (admin.events.guestFields),
      while people register here.
    - `items`: a general event's Store items (admin.store.listedFields, EVT-45), where $itemRows is given:
      $itemsListed what it lists as it was read, and $itemsWhyOff the kit's sentence where the person may not
      choose. A class's are its course's.

    It draws its fields alone: where it stands is the caller's. $classPricesWhen and $ownPricesWhen are
    the choices of course a class's and a general event's prices are shown for, or null where the course is
    not chosen on the form (App\Support\Admin\Events\EventDetailsDrawn::courseChoice()), and $courseNow the
    course the form's choice is drawn with. $form is the form's
    name, $faults the page's faults, $values each field's value as the record holds it, $now the value a
    field stands at and $fault a field's fault (EventDetailsDrawn), and $fromLabel, where not null, says that a
    field left empty is the event's it starts from.
--}}
@use('App\ApiClient\Course')
@use('App\ApiClient\EventRegistration')
@use('App\ApiClient\InvoiceLineType')
@use('App\Http\Controllers\Admin\Courses\CourseWords')
@use('App\Support\Admin\Events\EventWords')
@use('App\Http\Controllers\Admin\Events\EventTaxClasses')
@use('App\Support\Api\ShownRefusal')
@php
    $parts ??= null;
    $classEvent ??= null;
    $courseNow ??= null;
    $registrationChoices = [
        EventRegistration::Here->value => ['Required: people register here', null],
        EventRegistration::None->value => ['Not needed: just show up', 'It is free.'],
    ];
    // The choice of registration the form is drawn with: none chosen where it stands at none offered.
    $registrationNow = isset($now) && isset($registrationChoices[$now('registration')]) ? $now('registration') : null;
@endphp
@if ($parts === null || in_array('registration', $parts, true))
<x-choices class="mb-3" data-testid="registrationChoices" name="registration" :id="$form.'-registration'" label="Registration" stacked :hide-label="false" :value="$now('registration')"
           :choices="array_map(static fn (array $choice): string => $choice[0], $registrationChoices)"
           :hints="array_filter(array_map(static fn (array $choice): ?string => $choice[1], $registrationChoices), static fn (?string $line): bool => $line !== null)"
           :hint="$fromLabel" :form="$form" :faults="$faults" field="registration" />
@endif

@if ($parts === null || in_array('prices', $parts, true))
@php
    // Which of the event's levels are sold out, worked out by the server for the event itself, a class's among them.
    $soldOut = array_values(array_filter($levels ?? [], static fn (\App\ApiClient\PricingLevel $level): bool => ! $level->retired && $level->soldOut === true));
    $soldOutWords = 'Sold out: '.implode(', ', array_map(static fn (\App\ApiClient\PricingLevel $level): string => $level->name, $soldOut)).'.';
@endphp
<x-fits as="fieldset" class="mb-3" :when="'registration:'.EventRegistration::Here->value" :current="$registrationNow" data-testid="pricesAndSeats">
    <legend class="form-label">Prices and seats, where people register here</legend>
    @if ($classCourse !== null)
        <x-fits class="mb-3" data-testid="classPricesAndSeats" :when="$classPricesWhen" :current="$courseNow">
            @if ($classCourse instanceof ShownRefusal && $classEvent === null)
                <x-refusal :refusal="$classCourse" />
            @else
                <dl class="row mb-1">
                    @php
                        // An existing class's own read answers what it runs at: its course's while it follows it, and what it recorded once over or canceled.
                        $classFacts = $classCourse instanceof Course ? $classCourse : null;
                        $classLevels = CourseWords::offered($classEvent?->pricingLevels ?? $classFacts?->pricingLevels ?? []);
                        $classSeats = $classEvent !== null ? $classEvent->seats?->limit : $classFacts?->seats;
                        $classLength = $classEvent !== null ? $classEvent->lengthSeconds : $classFacts?->lengthSeconds;
                    @endphp
                    @if (count($classLevels) <= 1)
                        <dt class="col-7">A member's price</dt><dd class="col-5" data-testid="classMemberPrice">{{ CourseWords::price(($classLevels[0] ?? null)?->memberPrice) }}</dd>
                        <dt class="col-7">A nonmember's price</dt><dd class="col-5" data-testid="classNonmemberPrice">{{ CourseWords::price(($classLevels[0] ?? null)?->nonmemberPrice) }}</dd>
                        <dt class="col-7">Materials fee</dt><dd class="col-5" data-testid="classMaterialsFee">{{ CourseWords::fee(($classLevels[0] ?? null)?->materialsFee) }}</dd>
                    @else
                        @foreach ($classLevels as $classLevel)
                            <dt class="col-7" data-testid="classPricingLevelName">{{ $classLevel->name }}</dt><dd class="col-5" data-testid="classPricingLevelPrices">{{ CourseWords::levelPrices($classLevel) }}</dd>
                        @endforeach
                    @endif
                    <dt class="col-7">Seats</dt><dd class="col-5" data-testid="classSeats">{{ CourseWords::seats($classSeats) }}</dd>
                    <dt class="col-7">Length of class</dt><dd class="col-5" data-testid="classLength">{{ CourseWords::length($classLength) }}</dd>
                    @foreach ($classTaxClasses['lines'] ?? [] as [$taxLine, $taxLabel, $taxName])
                        <dt class="col-7">{{ $taxLabel }}</dt><dd class="col-5" data-testid="classTaxClass-{{ $taxLine }}">{{ $taxName }}</dd>
                    @endforeach
                </dl>
                @if ($soldOut !== [])
                    <p class="mb-2" data-testid="pricingLevelsSoldOut">{{ $soldOutWords }}</p>
                @endif
                @if (($classTaxClasses['refusal'] ?? null) !== null)
                    <x-refusal :refusal="$classTaxClasses['refusal']" />
                @endif
                @if ($classFacts !== null)
                    <p class="form-hint mb-0" data-testid="classPricesAndSeats-course">They are set on the course, for every class of it. <a href="{{ route('admin.courses.show', ['courseId' => $classFacts->id]) }}">Open the course</a>.</p>
                @else
                    <x-refusal :refusal="$classCourse" />
                @endif
            @endif
        </x-fits>
    @endif
    @if ($ownPrices)
        <x-fits data-testid="ownPricesAndSeats" :when="$ownPricesWhen" :current="$courseNow">
            <p class="form-hint mt-0">
                {{ $fromLabel !== null ? 'Left empty, its pricing levels are those of the event it starts from. ' : '' }}Where registration is not needed, none is sent. An event for members takes no nonmember's price.
            </p>
            @include('admin.shared.pricingLevels', ['form' => $form, 'levels' => $levels ?? null, 'currency' => $currency ?? '',
                'rowTaxChoices' => ($levels ?? null) === null && $fromLabel === null && $taxChoices !== null && $taxChoices['refusal'] === null && $taxChoices['classes'] !== null ? $taxChoices : null,
                'seatLimit' => ['seats' => $values['seats'] ?? '', 'none' => $fromLabel !== null ? 'As in the event it starts from' : 'No limit',
                    'hint' => 'How many people may attend. An instructor never takes a seat.'.($fromLabel !== null ? ' Left empty, it is as in the event it starts from.' : '')]])
            @if ($soldOut !== [])
                <p class="mb-3" data-testid="pricingLevelsSoldOut">{{ $soldOutWords }}</p>
            @endif
            @php
                $eventTaxLevels = \App\Support\Admin\Events\LevelTaxClasses::drawnLevels($levels ?? null);
            @endphp
            @if ($taxChoices !== null && $taxChoices['refusal'] !== null)
                <x-refusal :refusal="$taxChoices['refusal']" />
            @elseif ($taxChoices !== null && $taxChoices['classes'] !== null)
                <div data-testid="eventTaxClassFields">
                    @foreach ($eventTaxLevels as $taxLevel)
                        <fieldset class="mb-2" data-testid="taxClassLevel">
                            <legend class="form-label">{{ $taxLevel->name ?? 'Option '.($loop->index + 1) }}</legend>
                            @foreach ([[InvoiceLineType::ClassSeat, 'Tax class of the seat', 'As class seats'], [InvoiceLineType::MaterialsFee, 'Tax class of the materials fee', 'As materials fees']] as [$taxLine, $taxLabel, $taxDefault])
                                @php
                                    $taxField = \App\Support\Admin\Events\LevelTaxClasses::field($taxLevel->id, $taxLine);
                                    $taxId = $form.'-taxClasses-'.$taxLevel->id.'-'.$taxLine->value;
                                    $taxChosen = $now($taxField);
                                @endphp
                                <x-field :form="$form" :faults="$faults" :field="$taxField" :name="EventTaxClasses::FIELD.'['.\App\Support\Admin\Events\LevelTaxClasses::LEVELS.']['.$taxLevel->id.']['.$taxLine->value.']'" :id="$taxId" :label="$taxLabel" type="select" :no-permission="! $taxChoices['mayTax']" :testid="'taxClass-'.$taxLevel->id.'-'.$taxLine->value">
                                    @if ($taxChoices['classes'] !== [] || $taxChosen === '')
                                        <option value="" @selected($taxChosen === '')>{{ $taxDefault }}</option>
                                    @endif
                                    @foreach ($taxChoices['classes'] as $taxClass)
                                        <option value="{{ $taxClass->key }}" @selected($taxChosen === $taxClass->key)>{{ $taxClass->name }}{{ $taxClass->taxed ? '' : ' (not taxed)' }}</option>
                                    @endforeach
                                
                                </x-field>
                            @endforeach
                        </fieldset>
                    @endforeach
                    @foreach ($eventTaxLevels !== [] || (($levels ?? null) === null && $fromLabel === null) ? [] : [[InvoiceLineType::ClassSeat, 'Tax class of the seat', 'As class seats'], [InvoiceLineType::MaterialsFee, 'Tax class of the materials fee', 'As materials fees']] as [$taxLine, $taxLabel, $taxDefault])
                        @php
                            $taxField = EventTaxClasses::FIELD.'.'.$taxLine->value;
                            $taxId = $form.'-'.EventTaxClasses::FIELD.'-'.$taxLine->value;
                            $taxChosen = $now($taxField);
                        @endphp
                        <x-field :form="$form" :faults="$faults" :field="$taxField" :name="EventTaxClasses::FIELD.'['.$taxLine->value.']'" :id="$taxId" :label="$taxLabel" type="select" :no-permission="! $taxChoices['mayTax']" :testid="'taxClass-'.$taxLine->value">
                            @if ($taxChoices['classes'] !== [] || $taxChosen === '')
                                <option value="" @selected($taxChosen === '')>{{ $taxDefault }}</option>
                            @endif
                            @foreach ($taxChoices['classes'] as $taxClass)
                                <option value="{{ $taxClass->key }}" @selected($taxChosen === $taxClass->key)>{{ $taxClass->name }}{{ $taxClass->taxed ? '' : ' (not taxed)' }}</option>
                            @endforeach
                        
                        </x-field>
                    @endforeach
                    <x-field :form="$form" :faults="$faults" :field="EventTaxClasses::ADVISED_BY" :name="EventTaxClasses::ADVISED_BY" label="Advised by" width="long" value="" autocomplete="off" :no-permission="! $taxChoices['mayTax']" />
                </div>
            @endif
        </x-fits>
    @endif
</x-fits>
@endif
@if (($parts === null || in_array('terms', $parts, true)) && ($terms ?? null) !== null)
    @php
        // A general event's change of option and its materials fee stand in the table; a class's are its course's (EVT-43).
        $changeDrawn = $values[\App\Support\Admin\Events\TermsForm::CHANGE] ?? '';
        $optionChange = $ownPrices ? ['hours' => $changeDrawn === '' ? null : (int) $changeDrawn, 'shownWhen' => $ownPricesWhen, 'current' => $courseNow] : null;
        $materialsFee = $ownPrices ? ['keepsFee' => $now(\App\Support\Admin\Events\PricingLevelForm::KEEPS_FEE) === '1' ? '1' : '0', 'shownWhen' => $ownPricesWhen, 'current' => $courseNow] : null;
    @endphp
    @include('admin.shared.termsFields', ['form' => $form, 'faults' => $faults, 'closes' => $terms['closes'], 'cancel' => $terms['cancel'], 'refund' => $terms['refund'],
        'classLine' => $terms['classLine'] ?? null, 'fromLabel' => $fromLabel, 'shownWhen' => 'registration:'.EventRegistration::Here->value, 'shownCurrent' => $registrationNow,
        'optionChange' => $optionChange, 'materialsFee' => $materialsFee, 'startWord' => $ownPrices ? 'event' : 'class', 'noPermission' => $termsNoPermission ?? false])
@endif
@if ($parts === null || in_array('guests', $parts, true))
<x-fits as="fieldset" class="mb-3" :when="'registration:'.EventRegistration::Here->value" :current="$registrationNow" data-testid="guestsAndWaitlist">
    <legend class="visually-hidden">Guests and when a seat frees, where people register here</legend>
    @include('admin.events.guestFields')
</x-fits>
@endif
@if (($parts === null || in_array('items', $parts, true)) && ($itemRows ?? null) !== null)
    @include('admin.store.listedFields', ['rows' => $itemRows, 'listed' => $itemsListed, 'form' => $form, 'whyOff' => $itemsWhyOff])
@endif
