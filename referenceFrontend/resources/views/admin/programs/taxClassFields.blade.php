{{--
    The tax class of the seat and of the materials fee of every class of a program, on the forms that make and
    change it, after its prices: each a select of the tax table's classes with the class of its type as its
    empty choice, then on whose advice (EVT-43). $taxChoices are the classes to choose from, or the table's
    refusal, drawn in their place; $program the program, or null on the form that makes one, when each line
    starts at the class of its type in its level's row. The lines are drawn only while at least one class is
    taxed, and disabled with the kit's sentence for a person who may not set them; a select drawn disabled is
    never sent, so it always shows the class the program holds, after a refusal too. The change form carries the
    class each line was drawn with, so only a class chosen otherwise is set. A program of one pricing level
    draws two lines; one of several draws each level's two lines under its name, or in its row on the form that
    makes a program.
--}}
@use('App\ApiClient\InvoiceLineType')
@use('App\Http\Controllers\Admin\Programs\ProgramInput')
@use('App\Http\Controllers\Admin\Programs\ProgramTaxClasses')
@use('App\Http\Controllers\Admin\Programs\TaxClassChoices')
@use('App\Support\Admin\Sessions\LevelTaxClasses')
@php
    $taxLevels = LevelTaxClasses::drawnLevels($program?->pricingLevels);
@endphp
@if ($taxChoices !== null && $taxChoices['refusal'] !== null)
    <x-refusal :refusal="$taxChoices['refusal']" />
@elseif ($taxChoices !== null && $taxChoices['classes'] !== null)
    @php
        $taxDrawn = $program === null ? null : TaxClassChoices::current($program->taxClasses);
        $taxByLevel = $taxLevels === [] ? [] : LevelTaxClasses::current($program?->taxClasses, $taxLevels);
    @endphp
    <div data-testid="programTaxClassFields">
        @foreach ($taxLevels as $taxLevel)
            <fieldset class="mb-2" data-testid="taxClassLevel">
                <legend class="form-label">{{ $taxLevel->name ?? 'Option '.($loop->index + 1) }}</legend>
                @foreach ([[InvoiceLineType::ClassSeat, 'Tax class of the seat', 'As class seats'], [InvoiceLineType::MaterialsFee, 'Tax class of the materials fee', 'As materials fees']] as [$taxLine, $taxLabel, $taxDefault])
                    @php
                        $taxField = LevelTaxClasses::field($taxLevel->id, $taxLine);
                        $taxId = $form.'-taxClasses-'.$taxLevel->id.'-'.$taxLine->value;
                        $taxWas = $taxByLevel[$taxLevel->id][$taxLine->value] ?? null;
                        $taxOld = $faults->form === $form ? old($taxField) : null;
                        $taxChosen = ! $taxChoices['mayTax'] || $faults->form !== $form ? ($taxWas ?? '') : (is_string($taxOld) ? $taxOld : '');
                    @endphp
                    <input type="hidden" name="{{ ProgramInput::DRAWN }}[{{ ProgramTaxClasses::FIELD }}][{{ LevelTaxClasses::LEVELS }}][{{ $taxLevel->id }}][{{ $taxLine->value }}]" value="{{ $taxWas ?? '' }}">
                    <x-field :form="$form" :faults="$faults" :field="$taxField" :name="ProgramTaxClasses::FIELD.'['.LevelTaxClasses::LEVELS.']['.$taxLevel->id.']['.$taxLine->value.']'" :id="$taxId" :label="$taxLabel" type="select" :no-permission="! $taxChoices['mayTax']" :testid="'taxClass-'.$taxLevel->id.'-'.$taxLine->value">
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
        @foreach ($taxLevels !== [] || $program === null ? [] : [[InvoiceLineType::ClassSeat, 'Tax class of the seat', 'As class seats'], [InvoiceLineType::MaterialsFee, 'Tax class of the materials fee', 'As materials fees']] as [$taxLine, $taxLabel, $taxDefault])
            @php
                $taxField = ProgramTaxClasses::FIELD.'.'.$taxLine->value;
                $taxId = $form.'-'.ProgramTaxClasses::FIELD.'-'.$taxLine->value;
                $taxWas = $taxDrawn[$taxLine->value] ?? null;
                $taxOld = $faults->form === $form ? old($taxField) : null;
                $taxChosen = ! $taxChoices['mayTax'] || $faults->form !== $form ? ($taxWas ?? '') : (is_string($taxOld) ? $taxOld : '');
            @endphp
            @if ($taxDrawn !== null)
                <input type="hidden" name="{{ ProgramInput::DRAWN }}[{{ ProgramTaxClasses::FIELD }}][{{ $taxLine->value }}]" value="{{ $taxWas ?? '' }}">
            @endif
            <x-field :form="$form" :faults="$faults" :field="$taxField" :name="ProgramTaxClasses::FIELD.'['.$taxLine->value.']'" :id="$taxId" :label="$taxLabel" type="select" :no-permission="! $taxChoices['mayTax']" :testid="'taxClass-'.$taxLine->value">
                @if ($taxChoices['classes'] !== [] || $taxChosen === '')
                    <option value="" @selected($taxChosen === '')>{{ $taxDefault }}</option>
                @endif
                @foreach ($taxChoices['classes'] as $taxClass)
                    <option value="{{ $taxClass->key }}" @selected($taxChosen === $taxClass->key)>{{ $taxClass->name }}{{ $taxClass->taxed ? '' : ' (not taxed)' }}</option>
                @endforeach
            </x-field>
        @endforeach
        <x-field :form="$form" :faults="$faults" :field="ProgramTaxClasses::ADVISED_BY" :name="ProgramTaxClasses::ADVISED_BY" label="Advised by" width="long" value="" autocomplete="off" :no-permission="! $taxChoices['mayTax']" />
        <div class="form-hint mb-3" data-testid="programTaxClassesNote">For every class of this program.</div>
    </div>
@endif
