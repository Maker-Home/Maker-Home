{{--
    A course's fields for the form 'course', named as the course operations name them, but the length,
    typed in minutes and sent in seconds (App\Http\Controllers\Admin\Courses\CourseInput): what it is, its
    name, text, categories and certifications; its rules, who can come (<x-feature::events.who-can-come>) and whether its
    classes ask the agreements of the place they are held in, which every class of it follows; and its
    pricing levels (admin.shared.pricingLevels), with its seat limit above them, one number or a number on
    each level, and its duration, which every class of it takes, and under its change of option and its
    materials fee, the group Registration and cancellation (admin.shared.termsFields): the terms each new
    class of it starts with as its own. $course
    is the course they start from, or null for a new one; $currency is the organization's currency, which
    every price is typed in and which the form carries. With a course, the form also carries what each
    field was drawn with, so that only what is chosen otherwise is sent: its pricing levels are carried as
    one text, and sent whole where they were typed otherwise. A price left empty is not set: it is never
    sent as zero, which is free.

    Under the description stand five lines of pills (<x-pills-field>), each "None" until something is
    added and each adding through a search by name (admin.picks.*): Categories; Prerequisites, the
    certifications a person must hold to register; Grants certifications, what completing a class of it
    grants, and Refreshes certifications, what completing a class of it renews, each set here and nowhere
    else (CERT-1), each drawn with no pills, the add control disabled and the kit's sentence, and never sent,
    for an admin who may not list the certifications; and, on a course that exists, Agreements required, the agreements it carries (CNT-7), sent with
    its other documents (admin.documents.carriedFields), which a new course's form cannot send. A line's
    add control is drawn disabled with the kit's sentence where the admin may not make its search's list
    call. The search names the course that grants or refreshes each certification already, so the admin sees
    what adding it moves. Grants and Refreshes are drawn with no add control and no remove marks, and with the
    kit's sentence, where the admin may not call changeCertification ($mayGrant false), and are never sent then. Roster is a choice
    among the roster types the API declares ($rosterTypes, or a ShownRefusal), by name: a new course
    starts on the standard roster, and a course keeps its own type chosen, a key no longer declared listed
    by itself and marked "(not installed)". It is drawn disabled with the kit's sentence, and never sent,
    for an admin who may not manage courses ($mayManage false). Under it, its roster scope and the fields
    its instructors can edit (admin/courses/rosterScopeFields.blade.php, from $editableFields). After the
    pricing levels, the tax class of the seat and of the materials fee of every class of it
    (admin/courses/taxClassFields.blade.php, from $taxChoices). Last, Access overrides, what a class's
    registrations also unlock, the usual arrangement every class of it takes when it is made (R392): the one
    partial admin/shared/eventAccessFields.blade.php, offered from $accessChoices, which a new course draws
    as it starts and a course draws as the server answered it, with what it drew so a save sends it only
    where it differs, and under it that classes already scheduled keep their access. Where the server
    gives no access of the course, the fieldset says the kit's sentence and sends nothing.

    `$only` draws one part of them, where the course's page lays them out in its sections
    (admin/courses/show.blade.php): `about` (the hidden fields, the name, the description and the four
    lines), `attend` (who can come, whether its classes ask the place's agreements and, on a course that
    exists, whether they ask attendees for a review), `roster` (the
    roster type, its scope and the fields its instructors can edit), `prices` (the seat limit and the
    pricing levels to the duration) and `access`. Unset or null, it draws them all, in the order above.
--}}
@use('App\Http\Controllers\Admin\Courses\CourseInput')
@use('App\Support\Events\RosterTypeWords')
@inject('fieldsPerson', 'App\Services\Admin\CurrentPerson')
@php
    $form = 'course';
    $only ??= null;
    $shows = static fn (string $part): bool => $only === null || $only === $part;
    $drawn = $course === null ? null : [
        'name' => $course->name,
        'description' => $course->description,
        \App\Support\Admin\Events\PricingLevelForm::FIELD => \App\Support\Admin\Events\PricingLevelForm::signatureOf($course->pricingLevels),
        CourseInput::LENGTH => $course->lengthSeconds === null ? '' : (string) intdiv($course->lengthSeconds, CourseInput::MINUTE),
        'seats' => $course->seats === null ? '' : (string) $course->seats,
        CourseInput::CHANGE_HOURS => $course->pricingLevelChangeHoursBefore === null ? '' : (string) $course->pricingLevelChangeHoursBefore,
        \App\Support\Admin\Events\PricingLevelForm::KEEPS_FEE => $course->keepsMaterialsFee ? '1' : '0',
        CourseInput::CATEGORIES => implode(' ', array_map(static fn (\App\ApiClient\CalendarNamed $category): string => $category->id, $course->categories)),
        CourseInput::AGREEMENTS => $course->agreementsAsked ? '1' : '0',
        CourseInput::CLASS_REVIEWS => $course->classReviewsAsked === true ? '1' : '0',
        CourseInput::ROSTER_TYPE => $course->rosterType,
        ...\App\Support\Admin\Events\TermsForm::drawn($course->registrationClosesHoursBefore, $course->cancelHoursBefore, $course->refundPercentAfter),
    ];
    $certificationIds = static fn (array $named): array => array_map(static fn (\App\ApiClient\Reference $certification): string => $certification->id, $named);
    $seesCertifications = $fieldsPerson->mayCall('listCertifications');
    if ($drawn !== null && $seesCertifications) {
        $drawn[CourseInput::REQUIRED] = implode(' ', $certificationIds($course->requiredCertifications));
        $drawn += $mayGrant ? [CourseInput::GRANTED => implode(' ', $certificationIds($course->grantedCertifications)), CourseInput::REFRESHED => implode(' ', $certificationIds($course->refreshedCertifications ?? []))] : [];
    }
    $refused = $faults->form === $form;
    $named = static fn (array $things): array => array_map(static fn (object $thing): array => ['id' => $thing->id, 'name' => $thing->name ?? $thing->title], $things);
    $listWhyOff = static fn (string $operation): ?string => $fieldsPerson->mayCall($operation) ? null : \App\Support\Kit\NoPermission::WORDS;
    $keepsFee = $refused && is_string(old(\App\Support\Admin\Events\PricingLevelForm::KEEPS_FEE)) ? old(\App\Support\Admin\Events\PricingLevelForm::KEEPS_FEE) : ($course !== null && $course->keepsMaterialsFee ? '1' : '0');
    $agreements = $refused && is_string(old(CourseInput::AGREEMENTS)) ? old(CourseInput::AGREEMENTS) : ($course === null || $course->agreementsAsked ? '1' : '0');
    $rosterChoices = [];
    foreach ($rosterTypes instanceof \App\Support\Api\ShownRefusal ? [] : $rosterTypes as $rosterType) {
        $rosterChoices[$rosterType->key] = $rosterType->name;
    }
    if ($course !== null && ! isset($rosterChoices[$course->rosterType])) {
        $rosterChoices[$course->rosterType] = $course->rosterTypeDeclared ? $course->rosterType : $course->rosterType.' '.RosterTypeWords::NOT_INSTALLED_MARK;
    }
    $rosterChosen = $refused && is_string(old(CourseInput::ROSTER_TYPE)) ? old(CourseInput::ROSTER_TYPE) : ($course?->rosterType ?? RosterTypeWords::STANDARD);
    $rosterFault = $faults->fieldFor($form, CourseInput::ROSTER_TYPE);
@endphp
@if ($shows('about'))
<input type="hidden" name="{{ CourseInput::CURRENCY }}" value="{{ $currency }}">
@if ($drawn !== null)
    @foreach ($drawn as $field => $text)
        <input type="hidden" name="{{ CourseInput::DRAWN }}[{{ $field }}]" value="{{ $text }}">
    @endforeach
@endif
<x-field :form="$form" :faults="$faults" field="name" label="Name" width="long" :value="$course?->name ?? ''" required autocomplete="off" />
<x-field :form="$form" :faults="$faults" field="description" label="Description" type="textarea" :value="$course?->description ?? ''" hint="What every class of it is about, as plain text. Say here what a person needs before they attend." />
<x-pills-field :form="$form" :faults="$faults" :field="CourseInput::CATEGORIES" :name="CourseInput::CATEGORIES" label="Categories" :chosen="$named($course?->categories ?? [])"
               :search="route('admin.picks.categories')" add-label="+ Add a category" hint="Every class of it is listed under these on the calendar. Up to eight."
               :add-why-off="$listWhyOff('listEventCategories')" testid="courseCategories" />
<x-pills-field :form="$form" :faults="$faults" :field="CourseInput::REQUIRED" :name="CourseInput::REQUIRED" label="Prerequisites" :chosen="$named($course?->requiredCertifications ?? [])"
               :search="route('admin.picks.certifications')" add-label="+ Add a prerequisite" hint="Certifications a person must hold to register."
               :unseen="! $seesCertifications" testid="courseRequires" />
<x-pills-field :form="$form" :faults="$faults" :field="CourseInput::GRANTED" :name="CourseInput::GRANTED" label="Grants certifications" :chosen="$named($course?->grantedCertifications ?? [])"
               :search="route('admin.picks.certifications')" add-label="+ Add a certification" hint="Completing a class of it grants these."
               :no-permission="! $mayGrant" :unseen="! $seesCertifications" testid="courseGrants" />
<x-pills-field :form="$form" :faults="$faults" :field="CourseInput::REFRESHED" :name="CourseInput::REFRESHED" label="Refreshes certifications" :chosen="$named($course?->refreshedCertifications ?? [])"
               :search="route('admin.picks.certifications')" add-label="+ Add a certification" hint="Completing a class of it renews these."
               :no-permission="! $mayGrant" :unseen="! $seesCertifications" testid="courseRefreshes" />
@if ($course !== null)
    <x-pills-field :form="$form" :faults="$faults" :field="\App\Http\Controllers\Admin\Documents\CarriedDocuments::FIELD" :name="\App\Http\Controllers\Admin\Documents\CarriedDocuments::FIELD" label="Agreements required"
                   :chosen="$named(array_values(array_filter($course->documents, static fn (\App\ApiClient\DocumentSummary $document): bool => $document->mustBeSigned)))"
                   :search="route('admin.picks.agreements')" add-label="+ Add an agreement" hint="Signed at check-in, in this order."
                   :add-why-off="$listWhyOff('listDocuments')" testid="courseAgreements" />
@endif
@endif
@if ($shows('attend'))
<x-feature::events.who-can-come :form="$form" :faults="$faults" :group="$course?->whoCanCome" testid="courseWhoCanCome" />
@endif
@if ($shows('roster'))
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
@endif
@if ($shows('attend'))
<div class="mb-3">
    <x-choices :name="CourseInput::AGREEMENTS" :id="$form.'-agreementsAsked'" label="The place's agreements" :value="$agreements" :choices="['1' => 'Yes', '0' => 'No']" />
    <div class="form-hint">Each class asks the agreements of the place it is held in, and none online. The doors there ask them either way.</div>
</div>
@endif
@if ($shows('attend') && $course !== null)
<div class="mb-3">
    <input type="hidden" name="{{ CourseInput::CLASS_REVIEWS }}" value="0">
    <x-field :form="$form" :faults="$faults" :field="CourseInput::CLASS_REVIEWS" label="Ask attendees for a review" type="switch" value="1" :checked="$course->classReviewsAsked === true"
             hint="When attendance is handed in, each person checked in is asked for a review by their chosen channels." testid="courseClassReviewsAsked" />
</div>
@endif
@if ($shows('prices'))
@include('admin.shared.pricingLevels', ['form' => $form, 'levels' => $course?->pricingLevels, 'currency' => $currency, 'rowTaxChoices' => $course === null && $taxChoices !== null && $taxChoices['refusal'] === null && $taxChoices['classes'] !== null ? $taxChoices : null,
    'seatLimit' => ['seats' => $drawn['seats'] ?? '', 'none' => 'No limit', 'whole' => 'One number for the whole class', 'hint' => 'The people who attend, never the instructor.']])
<x-field :form="$form" :faults="$faults" :field="CourseInput::CHANGE_HOURS" label="Change of option, hours before the class" type="number" width="short" :hint="\App\Support\Admin\Events\PricingLevelForm::CHANGE_HOURS_HINT" :value="$drawn[CourseInput::CHANGE_HOURS] ?? ''" />
@include('admin.shared.keepsMaterialsFee', ['form' => $form, 'faults' => $faults, 'value' => $keepsFee])
@include('admin.shared.termsFields', ['form' => $form, 'faults' => $faults, 'closes' => $course?->registrationClosesHoursBefore, 'cancel' => $course?->cancelHoursBefore, 'refund' => $course?->refundPercentAfter,
    'classLine' => 'Each new class of it starts with these as its own, and keeps its own after a change here.'])
@include('admin.courses.taxClassFields')
<x-field :form="$form" :faults="$faults" :field="CourseInput::LENGTH" :name="CourseInput::LENGTH" label="Duration of a meeting, in minutes" type="number" width="short" :value="$drawn[CourseInput::LENGTH] ?? ''" hint="Empty is not set." :api-field="CourseInput::LENGTH_SENT" />
@endif
@if ($shows('access'))
    @if ($course === null || $course->access !== null)
        @include('admin.shared.eventAccessFields', ['accessForm' => $form, 'accessPrefix' => \App\Support\Admin\Events\EventAccessFields::GROUP.'.', 'access' => $course?->access, 'accessChoices' => $accessChoices, 'accessDrawn' => $course !== null])
    @else
        <fieldset class="mb-3" data-testid="eventAccessFields" disabled>
            <legend class="form-label">Access</legend>
            <div class="form-hint">{{ \App\Support\Kit\NoPermission::WORDS }}</div>
        </fieldset>
    @endif
@endif
