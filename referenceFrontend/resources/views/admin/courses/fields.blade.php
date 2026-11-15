{{--
    A course's fields for the form 'course', named as the course operations name them, but the length,
    typed in minutes and sent in seconds (App\Http\Controllers\Admin\Courses\CourseInput): what it is, its
    name, text and categories; its rules, who can come (<x-who-can-come>) and the waiver, which every class
    of it follows; and the usual arrangements a class takes when it is made. $course is the course they
    start from, or null for a new one; $currency is the organization's currency, which every price is typed
    in and which the form carries; $categories the categories the API lists, or a ShownRefusal. With a
    course, the form also carries what each field was drawn with, so that only what is chosen otherwise is
    sent. A default left empty is no default: it is never sent as zero, which is free.
--}}
@use('App\Http\Controllers\Admin\Courses\CourseInput')
@use('App\Support\Admin\MoneyAmount')
@php
    $form = 'course';
    $typedPrice = static fn (?\App\ApiClient\Money $price): string => $price === null ? '' : MoneyAmount::typed($price->amount, $price->currency);
    $drawn = $course === null ? null : [
        'name' => $course->name,
        'description' => $course->description,
        'memberPrice' => $typedPrice($course->memberPrice),
        'nonmemberPrice' => $typedPrice($course->nonmemberPrice),
        'materialsFee' => $typedPrice($course->materialsFee),
        CourseInput::LENGTH => $course->lengthSeconds === null ? '' : (string) intdiv($course->lengthSeconds, CourseInput::MINUTE),
        'seats' => $course->seats === null ? '' : (string) $course->seats,
        CourseInput::CATEGORIES => implode(' ', array_map(static fn (\App\ApiClient\CalendarNamed $category): string => $category->id, $course->categories)),
        CourseInput::WAIVER => $course->waiverAsked ? '1' : '0',
    ];
    $refused = $faults->form === $form;
    $ticked = $refused ? array_values(array_filter((array) old(CourseInput::CATEGORIES, []), 'is_string')) : ($course === null ? [] : array_map(static fn (\App\ApiClient\CalendarNamed $category): string => $category->id, $course->categories));
    $offered = [];
    foreach ($categories instanceof \App\Support\Api\ShownRefusal ? [] : $categories as $category) {
        $offered[$category->id] = $category->name;
    }
    foreach ($course?->categories ?? [] as $category) {
        $offered[$category->id] ??= $category->name;
    }
    $waiver = $refused && is_string(old(CourseInput::WAIVER)) ? old(CourseInput::WAIVER) : ($course === null || $course->waiverAsked ? '1' : '0');
    $categoryFault = $faults->fieldFor($form, CourseInput::CATEGORIES);
    $prices = [
        'memberPrice' => ['A member\'s price', 'Leave it empty for no default. 0 is free.'],
        'nonmemberPrice' => ['A nonmember\'s price', 'Leave it empty for no default, as for a class for members. 0 is free.'],
        'materialsFee' => ['Materials fee', 'What each person pays for what they take home. Leave it empty for no default. 0 is none.'],
    ];
@endphp
<input type="hidden" name="{{ CourseInput::CURRENCY }}" value="{{ $currency }}">
@if ($drawn !== null)
    @foreach ($drawn as $field => $text)
        <input type="hidden" name="{{ CourseInput::DRAWN }}[{{ $field }}]" value="{{ $text }}">
    @endforeach
@endif
@include('admin.shared.field', ['field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off', 'value' => $course?->name ?? ''])
@include('admin.shared.field', ['field' => 'description', 'name' => 'description', 'label' => 'Description', 'type' => 'textarea', 'hint' => 'What every class of it is about, as plain text. Say here what a person needs before they come.', 'value' => $course?->description ?? ''])
<fieldset class="mb-3" data-testid="courseCategories">
    <legend class="form-label">Categories</legend>
    @forelse ($offered as $categoryId => $categoryName)
        <label class="form-check">
            <input @class(['form-check-input', 'is-invalid' => $categoryFault !== null]) type="checkbox" name="{{ CourseInput::CATEGORIES }}[]" value="{{ $categoryId }}" @checked(in_array($categoryId, $ticked, true))>
            <span class="form-check-label">{{ $categoryName }}</span>
        </label>
    @empty
        <p class="text-secondary mb-1">No category is set up yet. An admin who keeps the categories makes one first.</p>
    @endforelse
    @if ($categoryFault !== null)
        <div class="invalid-feedback d-block">{{ $categoryFault }}</div>
    @endif
    <div class="form-hint">Every class of it is listed under these on the calendar. Up to eight.</div>
    @if ($categories instanceof \App\Support\Api\ShownRefusal)
        <x-refusal :refusal="$categories" />
    @endif
</fieldset>
<x-who-can-come :form="$form" :faults="$faults" :group="$course?->whoCanCome" testid="courseWhoCanCome" />
<div class="mb-3">
    <x-choices :name="CourseInput::WAIVER" :id="$form.'-waiverAsked'" label="Asks the liability waiver" :value="$waiver" :choices="['1' => 'Yes', '0' => 'No']" />
    <div class="form-hint">For every class of it.</div>
</div>
<fieldset class="mb-1">
    <legend class="form-label">Default prices{{ $currency !== '' ? ', in '.$currency : '' }}</legend>
    @if ($currency === '')
        <p class="text-secondary small" data-testid="noCurrency">The organization's currency could not be read just now, so a price cannot be entered. Try again in a moment.</p>
    @endif
    <div class="row g-3">
        @foreach ($prices as $field => [$label, $hint])
            @php
                $inputId = $form.'-'.$field;
                $fault = $faults->fieldFor($form, $field) ?? $faults->fieldFor($form, $field.'.amount');
                $entered = $faults->form === $form ? old($field, $drawn[$field] ?? '') : ($drawn[$field] ?? '');
                $entered = is_scalar($entered) ? (string) $entered : '';
            @endphp
            <div class="col-12 col-md-4">
                <div class="mb-3">
                    <label class="form-label" for="{{ $inputId }}">{{ $label }}</label>
                    <div class="input-group has-validation">
                        <input type="text" inputmode="decimal" @class(['form-control', 'is-invalid' => $fault !== null]) id="{{ $inputId }}" name="{{ $field }}" value="{{ $entered }}" autocomplete="off"
                               @if ($currency === '') readonly @endif
                               @if ($fault !== null) aria-invalid="true" @endif
                               aria-describedby="{{ $inputId }}-hint{{ $fault !== null ? ' '.$inputId.'-error' : '' }}">
                        @if ($currency !== '')
                            <span class="input-group-text">{{ $currency }}</span>
                        @endif
                        @if ($fault !== null)
                            <div class="invalid-feedback" id="{{ $inputId }}-error">{{ $fault }}</div>
                        @endif
                    </div>
                    <div class="form-hint" id="{{ $inputId }}-hint">{{ $hint }}</div>
                </div>
            </div>
        @endforeach
    </div>
</fieldset>
<div class="row g-3">
    <div class="col-12 col-md-6">
        @include('admin.shared.field', ['field' => CourseInput::LENGTH, 'apiField' => CourseInput::LENGTH_SENT, 'name' => CourseInput::LENGTH, 'label' => 'Length of a meeting, in minutes', 'type' => 'number', 'hint' => 'Leave it empty for no default.', 'value' => $drawn[CourseInput::LENGTH] ?? ''])
    </div>
    <div class="col-12 col-md-6">
        @include('admin.shared.field', ['field' => 'seats', 'name' => 'seats', 'label' => 'Seats', 'type' => 'number', 'hint' => 'The people who attend, never the instructor. Leave it empty for no default.', 'value' => $drawn['seats'] ?? ''])
    </div>
</div>
