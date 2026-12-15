{{--
    The tax class of the seat and of the materials fee of every class of a program, on the forms that make
    and change it (App\Http\Controllers\Admin\Programs\ProgramTaxClasses), after its prices, drawn as a session's
    form draws its own (admin/sessions/facts.blade.php), with the same words: each a select of the tax table's
    classes with the class of its type as its empty choice, then on whose advice, and under them that they
    are for every class of the program. $taxChoices is what ProgramTaxClasses::choices() gives; on the form that
    makes a program, $program is null and each line starts at the class of its type, in its level's row. They are drawn only while at least one class is taxed,
    disabled with the kit's sentence for a person who may not set them, and the table's refusal in their
    place where it could not be read. The change form carries, under its drawn values, the class each line was
    drawn with, so only a class chosen otherwise is set. A select drawn disabled is never sent, so it always
    shows the class the program holds, after a refusal too. The two lines are those of the program's one pricing
    level (EVT-43); where it offers several, each level's two lines are drawn under its name
    (App\Support\Admin\Sessions\LevelTaxClasses). On the form that makes a program each level's two lines are
    drawn in its row (admin.shared.pricingLevelRow), and here only on whose advice.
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
