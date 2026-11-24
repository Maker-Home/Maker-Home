{{--
    A course's fields for the form 'course', named as the course operations name them, but the length,
    typed in minutes and sent in seconds (App\Http\Controllers\Admin\Courses\CourseInput): what it is, its
    name, text and categories; its rules, who can come (<x-who-can-come>) and whether agreements are required, which every class
    of it follows; and its prices, materials fee, duration and seats, which every class of it takes. $course is the course they
    start from, or null for a new one; $currency is the organization's currency, which every price is typed
    in and which the form carries; $categories the categories the API lists, or a ShownRefusal. With a
    course, the form also carries what each field was drawn with, so that only what is chosen otherwise is
    sent. A price left empty is not set: it is never sent as zero, which is free. Under who can come stand
    its certifications, ticked as the categories are, over those the admin may see ($certifications, a
    ShownRefusal, or null for an admin who may see none): what completing a class of it grants, and what a
    person must hold to register. A refusal is shown at its group. A group the admin may not change is
    drawn with the kit's sentence and never sent: Grants with its boxes disabled where $mayGrant is false (the admin may not call changeCertification),
    and each group with its heading and no box where the admin may see no certification. Roster is a
    choice among the roster types the API declares ($rosterTypes, or a ShownRefusal), by name: a new
    course starts on the standard roster, and a course keeps its own type chosen, a key no longer
    declared listed by itself and marked "(not installed)". It is drawn disabled with the kit's sentence,
    and never sent, for an admin who may not manage courses ($mayManage false). Under it, its roster scope
    and the fields its instructors can edit (admin/courses/rosterScopeFields.blade.php, from $editableFields). After
    the prices, the tax class of the seat and of the materials fee of every class of it
    (admin/courses/taxClassFields.blade.php, from $taxChoices). Last, what a class's
    registrations open, the usual arrangement every class of it takes when it is made (R392): the one
    partial admin/shared/eventAccessFields.blade.php, offered from $accessChoices, which a new course draws
    as it starts and a course draws as the server answered it, with what it drew so a save sends it only
    where it differs, and under them that classes already scheduled keep their access. Where the server gives no access of the course, the fieldset says the kit's sentence
    and sends nothing.
--}}
@use('App\Http\Controllers\Admin\Courses\CourseInput')
@use('App\Support\Admin\MoneyAmount')
@use('App\Support\Events\RosterTypeWords')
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
        CourseInput::AGREEMENTS => $course->agreementsAsked ? '1' : '0',
        CourseInput::ROSTER_TYPE => $course->rosterType,
    ];
    $certificationIds = static fn (array $named): array => array_map(static fn (\App\ApiClient\CertificationSummary $certification): string => $certification->id, $named);
    $certificationGroups = [
        CourseInput::GRANTED => ['Grants', 'Completing a class of it grants these.', $course?->grantedCertifications ?? [], 'courseGrants', $certifications !== null && $mayGrant],
        CourseInput::REQUIRED => ['Required before registering', 'A person must hold these to register.', $course?->requiredCertifications ?? [], 'courseRequires', $certifications !== null],
    ];
    if ($drawn !== null) {
        foreach ($certificationGroups as $field => [, , $named, , $sent]) {
            if ($sent) {
                $drawn[$field] = implode(' ', $certificationIds($named));
            }
        }
    }
    $refused = $faults->form === $form;
    $ticked = $refused ? array_values(array_filter((array) old(CourseInput::CATEGORIES, []), 'is_string')) : ($course === null ? [] : array_map(static fn (\App\ApiClient\CalendarNamed $category): string => $category->id, $course->categories));
    $offered = [];
    foreach ($categories instanceof \App\Support\Api\ShownRefusal ? [] : $categories as $category) {
        $offered[$category->id] = $category->name;
    }
    foreach ($course?->categories ?? [] as $category) {
        $offered[$category->id] ??= $category->name;
    }
    $agreements = $refused && is_string(old(CourseInput::AGREEMENTS)) ? old(CourseInput::AGREEMENTS) : ($course === null || $course->agreementsAsked ? '1' : '0');
    $categoryFault = $faults->fieldFor($form, CourseInput::CATEGORIES);
    $rosterChoices = [];
    foreach ($rosterTypes instanceof \App\Support\Api\ShownRefusal ? [] : $rosterTypes as $rosterType) {
        $rosterChoices[$rosterType->key] = $rosterType->name;
    }
    if ($course !== null && ! isset($rosterChoices[$course->rosterType])) {
        $rosterChoices[$course->rosterType] = $course->rosterTypeDeclared ? $course->rosterType : $course->rosterType.' '.RosterTypeWords::NOT_INSTALLED_MARK;
    }
    $rosterChosen = $refused && is_string(old(CourseInput::ROSTER_TYPE)) ? old(CourseInput::ROSTER_TYPE) : ($course?->rosterType ?? RosterTypeWords::STANDARD);
    $rosterFault = $faults->fieldFor($form, CourseInput::ROSTER_TYPE);
    $prices = [
        'memberPrice' => ['A member\'s price', 'Empty is not set. 0 is free.'],
        'nonmemberPrice' => ['A nonmember\'s price', 'Empty is not set, as for a class for members. 0 is free.'],
        'materialsFee' => ['Materials fee', 'What each person pays for what they take home. Empty is none.'],
    ];
@endphp
<input type="hidden" name="{{ CourseInput::CURRENCY }}" value="{{ $currency }}">
@if ($drawn !== null)
    @foreach ($drawn as $field => $text)
        <input type="hidden" name="{{ CourseInput::DRAWN }}[{{ $field }}]" value="{{ $text }}">
    @endforeach
@endif
@include('admin.shared.field', ['field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off', 'value' => $course?->name ?? ''])
@include('admin.shared.field', ['field' => 'description', 'name' => 'description', 'label' => 'Description', 'type' => 'textarea', 'hint' => 'What every class of it is about, as plain text. Say here what a person needs before they attend.', 'value' => $course?->description ?? ''])
<fieldset class="mb-3" data-testid="courseCategories">
    <legend class="form-label">Categories</legend>
    @forelse ($offered as $categoryId => $categoryName)
        <label class="form-check">
            <input @class(['form-check-input', 'is-invalid' => $categoryFault !== null]) type="checkbox" name="{{ CourseInput::CATEGORIES }}[]" value="{{ $categoryId }}" @checked(in_array($categoryId, $ticked, true))>
            <span class="form-check-label">{{ $categoryName }}</span>
        </label>
    @empty
        <p class="text-secondary mb-1">No category is set up yet. An admin who keeps the categories creates one first.</p>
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
@foreach ($certificationGroups as $field => [$legend, $hint, $named, $testid, $sent])
    @php
        $offeredCertifications = [];
        foreach ($certifications instanceof \App\Support\Api\ShownRefusal || $certifications === null ? [] : $certifications as $certification) {
            $offeredCertifications[$certification->id] = $certification->name;
        }
        foreach ($named as $certification) {
            $offeredCertifications[$certification->id] ??= $certification->name;
        }
        $tickedCertifications = $refused ? array_values(array_filter((array) old($field, []), 'is_string')) : $certificationIds($named);
        $certificationFault = $faults->fieldFor($form, $field);
    @endphp
    <fieldset class="mb-3" data-testid="{{ $testid }}" @disabled(! $sent)>
        <legend class="form-label">{{ $legend }}</legend>
        @if ($certifications !== null)
            @forelse ($offeredCertifications as $certificationId => $certificationName)
                <label class="form-check">
                    <input @class(['form-check-input', 'is-invalid' => $certificationFault !== null]) type="checkbox" name="{{ $field }}[]" value="{{ $certificationId }}" @checked(in_array($certificationId, $tickedCertifications, true))>
                    <span class="form-check-label">{{ $certificationName }}</span>
                </label>
            @empty
                <p class="text-secondary mb-1">No certification is set up yet.</p>
            @endforelse
        @endif
        @if ($certificationFault !== null)
            <div class="invalid-feedback d-block">{{ $certificationFault }}</div>
        @endif
        <div class="form-hint">{{ $sent ? $hint : \App\Support\Kit\NoPermission::WORDS }}</div>
        @if ($certifications instanceof \App\Support\Api\ShownRefusal)
            <x-refusal :refusal="$certifications" />
        @endif
    </fieldset>
@endforeach
<div class="mb-3" data-testid="courseRosterType">
    <x-choices :name="CourseInput::ROSTER_TYPE" :id="$form.'-rosterType'" label="Roster" :value="$rosterChosen" :choices="$rosterChoices" :disabled="! $mayManage || $rosterChoices === []" />
    @if ($rosterFault !== null)
        <div class="invalid-feedback d-block" data-testid="rosterTypeRefused">{{ $rosterFault }}</div>
    @endif
    <div class="form-hint">{{ $mayManage ? 'The page this course\'s instructors use for each class\'s people. Onboarding opens the onboarding tool with them.' : \App\Support\Kit\NoPermission::WORDS }}</div>
    @if ($rosterTypes instanceof \App\Support\Api\ShownRefusal)
        <x-refusal :refusal="$rosterTypes" />
    @endif
</div>
@include('admin.courses.rosterScopeFields')
<div class="mb-3">
    <x-choices :name="CourseInput::AGREEMENTS" :id="$form.'-agreementsAsked'" label="Agreements required" :value="$agreements" :choices="['1' => 'Yes', '0' => 'No']" />
    <div class="form-hint">Each class asks the agreements of the place it is held in, and none online. The doors there ask them either way.</div>
</div>
<fieldset class="mb-1">
    <legend class="form-label">Prices{{ $currency !== '' ? ', in '.$currency : '' }}</legend>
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
@include('admin.courses.taxClassFields')
<div class="row g-3">
    <div class="col-12 col-md-6">
        @include('admin.shared.field', ['field' => CourseInput::LENGTH, 'apiField' => CourseInput::LENGTH_SENT, 'name' => CourseInput::LENGTH, 'label' => 'Duration of a meeting, in minutes', 'type' => 'number', 'hint' => 'Empty is not set.', 'value' => $drawn[CourseInput::LENGTH] ?? ''])
    </div>
    <div class="col-12 col-md-6">
        @include('admin.shared.field', ['field' => 'seats', 'name' => 'seats', 'label' => 'Seats', 'type' => 'number', 'hint' => 'The people who attend, never the instructor. Empty is no limit.', 'value' => $drawn['seats'] ?? ''])
    </div>
</div>
@if ($course === null || $course->access !== null)
    @include('admin.shared.eventAccessFields', ['accessForm' => $form, 'accessPrefix' => \App\Support\Admin\Events\EventAccessFields::GROUP.'.', 'access' => $course?->access, 'accessChoices' => $accessChoices, 'accessDrawn' => $course !== null, 'accessNote' => \App\Support\Admin\EventAccessWords::COURSE_KEEPS])
@else
    <fieldset class="mb-3" data-testid="eventAccessFields" disabled>
        <legend class="form-label">Access</legend>
        <div class="form-hint">{{ \App\Support\Kit\NoPermission::WORDS }}</div>
    </fieldset>
@endif
