{{--
    The tax class of the seat and of the materials fee of every class of a course, on the forms that make
    and change it (App\Http\Controllers\Admin\Courses\CourseTaxClasses), after its prices, drawn as a general event's
    form draws its own (admin/events/facts.blade.php), with the same words: each a select of the tax table's
    classes with the class of its type as its empty choice, then on whose advice, and under them that they
    are for every class of the course. $taxChoices is what CourseTaxClasses::choices() gives; on the form that
    makes a course, $course is null and each line starts at the class of its type. They are drawn only while at least one class is taxed,
    disabled with the kit's sentence for a person who may not set them, and the table's refusal in their
    place where it could not be read. The change form carries, under its drawn values, the class each line was
    drawn with, so only a class chosen otherwise is set. A select drawn disabled is never sent, so it always
    shows the class the course holds, after a refusal too. The two lines are those of the course's one pricing
    level (EVT-43); where it offers several, each level's two lines are drawn under its name
    (App\Support\Admin\Events\LevelTaxClasses), and on the form that makes a course the two lines chosen are
    every level's.
--}}
@use('App\ApiClient\InvoiceLineType')
@use('App\Http\Controllers\Admin\Courses\CourseInput')
@use('App\Http\Controllers\Admin\Courses\CourseTaxClasses')
@use('App\Http\Controllers\Admin\Events\EventTaxClasses')
@use('App\Support\Kit\NoPermission')
@use('App\Support\Admin\Events\LevelTaxClasses')
@php
    $taxLevels = LevelTaxClasses::drawnLevels($course?->pricingLevels);
@endphp
@if ($taxChoices !== null && $taxChoices['refusal'] !== null)
    <x-refusal :refusal="$taxChoices['refusal']" />
@elseif ($taxChoices !== null && $taxChoices['classes'] !== null)
    @php
        $taxDrawn = $course === null ? null : EventTaxClasses::current($course->taxClasses);
        $taxByLevel = $taxLevels === [] ? [] : LevelTaxClasses::current($course?->taxClasses, $taxLevels);
    @endphp
    <div data-testid="courseTaxClassFields">
        @foreach ($taxLevels as $taxLevel)
            <fieldset class="mb-2" data-testid="taxClassLevel">
                <legend class="form-label">{{ $taxLevel->name ?? 'Option '.($loop->index + 1) }}</legend>
                @foreach ([[InvoiceLineType::ClassSeat, 'Tax class of the seat', 'As class seats'], [InvoiceLineType::MaterialsFee, 'Tax class of the materials fee', 'As materials fees']] as [$taxLine, $taxLabel, $taxDefault])
                    @php
                        $taxHint = $taxChoices['mayTax'] ? null : NoPermission::WORDS;
                        $taxField = LevelTaxClasses::field($taxLevel->id, $taxLine);
                        $taxId = $form.'-taxClasses-'.$taxLevel->id.'-'.$taxLine->value;
                        $taxWas = $taxByLevel[$taxLevel->id][$taxLine->value] ?? null;
                        $taxOld = $faults->form === $form ? old($taxField) : null;
                        $taxChosen = ! $taxChoices['mayTax'] || $faults->form !== $form ? ($taxWas ?? '') : (is_string($taxOld) ? $taxOld : '');
                        $taxFault = $faults->fieldFor($form, $taxField);
                    @endphp
                    <input type="hidden" name="{{ CourseInput::DRAWN }}[{{ CourseTaxClasses::FIELD }}][{{ LevelTaxClasses::LEVELS }}][{{ $taxLevel->id }}][{{ $taxLine->value }}]" value="{{ $taxWas ?? '' }}">
                    <div class="mb-3">
                        <label class="form-label" for="{{ $taxId }}">{{ $taxLabel }}</label>
                        <select @class(['form-select', 'is-invalid' => $taxFault !== null]) id="{{ $taxId }}" name="{{ CourseTaxClasses::FIELD }}[{{ LevelTaxClasses::LEVELS }}][{{ $taxLevel->id }}][{{ $taxLine->value }}]" data-testid="taxClass-{{ $taxLevel->id }}-{{ $taxLine->value }}" {{ $taxChoices['mayTax'] ? '' : 'disabled' }} @if ($taxHint !== null) aria-describedby="{{ $taxId }}-hint" @endif>
                            @if ($taxChoices['classes'] !== [] || $taxChosen === '')
                                <option value="" @selected($taxChosen === '')>{{ $taxDefault }}</option>
                            @endif
                            @foreach ($taxChoices['classes'] as $taxClass)
                                <option value="{{ $taxClass->key }}" @selected($taxChosen === $taxClass->key)>{{ $taxClass->name }}{{ $taxClass->taxed ? '' : ' (not taxed)' }}</option>
                            @endforeach
                        </select>
                        @if ($taxHint !== null)
                            <div class="form-hint" id="{{ $taxId }}-hint">{{ $taxHint }}</div>
                        @endif
                        @if ($taxFault !== null)
                            <div class="invalid-feedback d-block">{{ $taxFault }}</div>
                        @endif
                    </div>
                @endforeach
            </fieldset>
        @endforeach
        @foreach ($taxLevels !== [] ? [] : [[InvoiceLineType::ClassSeat, 'Tax class of the seat', 'As class seats'], [InvoiceLineType::MaterialsFee, 'Tax class of the materials fee', 'As materials fees']] as [$taxLine, $taxLabel, $taxDefault])
            @php
                $taxHint = $taxChoices['mayTax'] ? null : NoPermission::WORDS;
                $taxField = CourseTaxClasses::FIELD.'.'.$taxLine->value;
                $taxId = $form.'-'.CourseTaxClasses::FIELD.'-'.$taxLine->value;
                $taxWas = $taxDrawn[$taxLine->value] ?? null;
                $taxOld = $faults->form === $form ? old($taxField) : null;
                $taxChosen = ! $taxChoices['mayTax'] || $faults->form !== $form ? ($taxWas ?? '') : (is_string($taxOld) ? $taxOld : '');
                $taxFault = $faults->fieldFor($form, $taxField);
            @endphp
            @if ($taxDrawn !== null)
                <input type="hidden" name="{{ CourseInput::DRAWN }}[{{ CourseTaxClasses::FIELD }}][{{ $taxLine->value }}]" value="{{ $taxWas ?? '' }}">
            @endif
            <div class="mb-3">
                <label class="form-label" for="{{ $taxId }}">{{ $taxLabel }}</label>
                <select @class(['form-select', 'is-invalid' => $taxFault !== null]) id="{{ $taxId }}" name="{{ CourseTaxClasses::FIELD }}[{{ $taxLine->value }}]" data-testid="taxClass-{{ $taxLine->value }}" {{ $taxChoices['mayTax'] ? '' : 'disabled' }} @if ($taxHint !== null) aria-describedby="{{ $taxId }}-hint" @endif>
                    @if ($taxChoices['classes'] !== [] || $taxChosen === '')
                        <option value="" @selected($taxChosen === '')>{{ $taxDefault }}</option>
                    @endif
                    @foreach ($taxChoices['classes'] as $taxClass)
                        <option value="{{ $taxClass->key }}" @selected($taxChosen === $taxClass->key)>{{ $taxClass->name }}{{ $taxClass->taxed ? '' : ' (not taxed)' }}</option>
                    @endforeach
                </select>
                @if ($taxHint !== null)
                    <div class="form-hint" id="{{ $taxId }}-hint">{{ $taxHint }}</div>
                @endif
                @if ($taxFault !== null)
                    <div class="invalid-feedback d-block">{{ $taxFault }}</div>
                @endif
            </div>
        @endforeach
        @include('admin.shared.field', ['form' => $form, 'field' => CourseTaxClasses::ADVISED_BY, 'name' => CourseTaxClasses::ADVISED_BY, 'label' => 'Advised by', 'autocomplete' => 'off', 'value' => '', 'noPermission' => ! $taxChoices['mayTax']])
        <div class="form-hint mb-3" data-testid="courseTaxClassesNote">For every class of this course.</div>
    </div>
@endif
