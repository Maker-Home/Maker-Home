{{--
    A course's fields for the form 'course', named as the course operations name them, but the length,
    typed in minutes and sent in seconds (App\Http\Controllers\Admin\Courses\CourseInput): what it is, its
    name, text, categories and certifications; its rules, who can come (<x-feature::events.who-can-come>), which
    every class of it follows; and its
    pricing levels and seats (admin.shared.pricingLevels), its seats one number or a number on each level
    in the levels' table, the group Registration and cancellation (admin.shared.termsFields), one table of the terms
    each new class of it starts with as its own, its change of option and its materials fee among them, and
    its length, which every class of it takes. $course
    is the course they start from, or null for a new one; $currency is the organization's currency, which
    every price is typed in and which the form carries. With a course, the form also carries what each
    field was drawn with, so that only what is chosen otherwise is sent: its pricing levels are carried as
    one text, and sent whole where they were typed otherwise. A price left empty is not set: it is never
    sent as zero, which is free.

    The description is Markdown, written in the documents' editor (public/assets/documentEditor.js, which
    the course's page loads, admin.documents.editorAssets): its text area is marked data-mh-document-editor
    with no files, so the editor offers nothing to insert, and the box grows with the text. With script off
    the text area shows and is sent.

    Under the description stand four lines of pills (<x-pills-field>), each "None" until something is
    added and each adding through a search by name (admin.picks.*): Categories; Prerequisites, the
    certifications a person must hold to register; Grants certifications, what completing a class of it
    grants, and Refreshes certifications, what completing a class of it renews, each set here and nowhere
    else (CERT-1), each drawn with no pills, the add control disabled and the kit's sentence, and never sent,
    for an admin who may not list the certifications. A line's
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
    lines), `attend` (who can come), `roster` (the roster type, its scope and the fields its instructors can
    edit), `reviews`, `prices` (the pricing levels and seats to the length) and `access`. Unset or null, it
    draws them all, in the order above.

    The group Reviews (`reviews`) says whether its classes ask their attendees for a review (EVT-47), behind
    its own switch Use the organization's settings (CourseInput::REVIEWS_FOLLOWS), after a hidden `0`: on
    where the course's read leaves `classReviewsAsked` out, as a new course's, and as it was sent where the
    form is drawn again. On, the switch Ask attendees for a review is drawn disabled showing the setting
    `classReviewsAsked` (App\Http\Controllers\Admin\Events\EventTermsDefaults), and the kit's rule
    (<x-fits> enabledWhen) enables it while the switch is turned off, keeping the setting's value as a
    start. A person who may not read the settings sees it off, with the words that it is set on the Event
    settings page. Off, it is the course's own.
--}}
@use('App\Http\Controllers\Admin\Courses\CourseInput')
@use('App\Support\Events\RosterTypeWords')
@inject('fieldsPerson', 'App\Services\Admin\CurrentPerson')
@inject('reviewsDefaults', 'App\Http\Controllers\Admin\Events\EventTermsDefaults')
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
        \App\Support\Admin\Events\TermsForm::CHANGE => \App\Support\Admin\Events\TermsForm::changeDrawn($course->pricingLevelChangeHoursBefore, $course->pricingLevelChangeAllowed),
        \App\Support\Admin\Events\PricingLevelForm::KEEPS_FEE => $course->keepsMaterialsFee ? '1' : '0',
        CourseInput::CATEGORIES => implode(' ', array_map(static fn (\App\ApiClient\CalendarNamed $category): string => $category->id, $course->categories)),
        CourseInput::CLASS_REVIEWS => $course->classReviewsAsked === null ? '' : ($course->classReviewsAsked ? '1' : '0'),
        CourseInput::ROSTER_TYPE => $course->rosterType,
        ...\App\Support\Admin\Events\TermsForm::drawn($course->registrationClosesHoursBefore, $course->cancelHoursBefore, $course->cancellationFeePercent),
    ];
    $certificationIds = static fn (array $named): array => array_map(static fn (\App\ApiClient\Reference $certification): string => $certification->id, $named);
    $seesCertifications = $fieldsPerson->mayCall('listCertifications');
    if ($drawn !== null && $seesCertifications) {
        $drawn[CourseInput::REQUIRED] = implode(' ', $certificationIds($course->requiredCertifications));
        $drawn += $mayGrant ? [CourseInput::GRANTED => implode(' ', $certificationIds($course->grantedCertifications)), CourseInput::REFRESHED => implode(' ', $certificationIds($course->refreshedCertifications))] : [];
    }
    $refused = $faults->form === $form;
    $named = static fn (array $things): array => array_map(static fn (object $thing): array => ['id' => $thing->id, 'name' => $thing->name ?? $thing->title], $things);
    $listWhyOff = static fn (string $operation): ?string => $fieldsPerson->mayCall($operation) ? null : \App\Support\Kit\NoPermission::WORDS;
    $keepsFee = $refused && is_string(old(\App\Support\Admin\Events\PricingLevelForm::KEEPS_FEE)) ? old(\App\Support\Admin\Events\PricingLevelForm::KEEPS_FEE) : ($course !== null && $course->keepsMaterialsFee ? '1' : '0');
    $rosterChoices = [];
    foreach ($rosterTypes instanceof \App\Support\Api\ShownRefusal ? [] : $rosterTypes as $rosterType) {
        $rosterChoices[$rosterType->key] = $rosterType->name;
    }
    if ($course !== null && ! isset($rosterChoices[$course->rosterType])) {
        $rosterChoices[$course->rosterType] = $course->rosterTypeDeclared ? $course->rosterType : $course->rosterType.' '.RosterTypeWords::NOT_INSTALLED_MARK;
    }
    $rosterChosen = $refused && is_string(old(CourseInput::ROSTER_TYPE)) ? old(CourseInput::ROSTER_TYPE) : ($course?->rosterType ?? RosterTypeWords::STANDARD);
    $rosterFault = $faults->fieldFor($form, CourseInput::ROSTER_TYPE);
    $reviewsSent = $refused ? old(CourseInput::REVIEWS_FOLLOWS) : null;
    $reviewsFollow = is_string($reviewsSent) ? $reviewsSent === '1' : $course?->classReviewsAsked === null;
    $reviewsChecked = $reviewsFollow ? $reviewsDefaults->reviews() === true : $course?->classReviewsAsked ?? $reviewsDefaults->reviews() === true;
@endphp
@if ($shows('about'))
<input type="hidden" name="{{ CourseInput::CURRENCY }}" value="{{ $currency }}">
@if ($drawn !== null)
    @foreach ($drawn as $field => $text)
        <input type="hidden" name="{{ CourseInput::DRAWN }}[{{ $field }}]" value="{{ $text }}">
    @endforeach
@endif
<x-field :form="$form" :faults="$faults" field="name" label="Name" width="long" :value="$course?->name ?? ''" required autocomplete="off" />
<x-field :form="$form" :faults="$faults" field="description" label="Description" type="textarea" :value="$course?->description ?? ''" hint="What every class of it is about. Say here what a person needs before they attend." rows="8" data-mh-document-editor data-mh-document-files="[]" />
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
@endif
@if ($shows('attend'))
<x-feature::events.who-can-come :form="$form" :faults="$faults" :group="$course?->whoCanCome ?? $newWhoCanCome ?? null" testid="courseWhoCanCome" />
@endif
@if ($shows('roster'))
<div class="mb-3" data-testid="courseRosterType">
    <x-choices :name="CourseInput::ROSTER_TYPE" :id="$form.'-rosterType'" label="Roster" :value="$rosterChosen" :choices="$rosterChoices" :disabled="! $mayManage || $rosterChoices === []"
               :hint="$mayManage ? 'The page this course\'s instructors use for each class\'s people. Onboarding opens the onboarding tool with them.' : \App\Support\Kit\NoPermission::WORDS" />
    @if ($rosterFault !== null)
        <div class="invalid-feedback d-block" data-testid="rosterTypeRefused">{{ $rosterFault }}</div>
    @endif
    @if ($rosterTypes instanceof \App\Support\Api\ShownRefusal)
        <x-refusal :refusal="$rosterTypes" />
    @endif
</div>
@include('admin.courses.rosterScopeFields')
@endif
@if ($shows('reviews'))
<fieldset class="mb-3" data-testid="courseReviews">
    <legend class="visually-hidden">Reviews</legend>
    <div class="form-hint mb-2" data-testid="courseReviewsLine">Set on the Event settings page; switch it off to set this course's own.</div>
    <input type="hidden" name="{{ CourseInput::REVIEWS_FOLLOWS }}" value="0">
    <x-field :form="$form" :faults="$faults" :field="CourseInput::REVIEWS_FOLLOWS" label="Use the organization's settings" type="switch" value="1" :checked="$reviewsFollow"
             :hint="$reviewsDefaults->readable() ? null : 'Set on the Event settings page.'" testid="courseReviewsFollows" />
    <x-fits as="fieldset" :enabled-when="CourseInput::REVIEWS_FOLLOWS.':'" :current="$reviewsFollow ? '1' : ''" data-testid="courseReviewsFollowed">
        <input type="hidden" name="{{ CourseInput::CLASS_REVIEWS }}" value="0">
        {{-- While it follows, it is drawn from the setting and not from what was sent, since a disabled switch sends nothing. --}}
        <x-field :form="$reviewsFollow ? null : $form" :faults="$reviewsFollow ? null : $faults" :field="CourseInput::CLASS_REVIEWS" label="Ask attendees for a review" type="switch" value="1" :checked="$reviewsChecked"
                 hint="When attendance is handed in, each person checked in is asked for a review by their chosen channels." testid="courseClassReviewsAsked" />
    </x-fits>
</fieldset>
@endif
@if ($shows('prices'))
@include('admin.shared.pricingLevels', ['form' => $form, 'levels' => $course?->pricingLevels, 'currency' => $currency, 'rowTaxChoices' => $course === null && $taxChoices !== null && $taxChoices['refusal'] === null && $taxChoices['classes'] !== null ? $taxChoices : null,
    'seats' => $drawn['seats'] ?? ''])
@include('admin.shared.termsFields', ['form' => $form, 'faults' => $faults, 'closes' => $course?->registrationClosesHoursBefore, 'cancel' => $course?->cancelHoursBefore, 'refund' => $course?->cancellationFeePercent,
    'optionChange' => ['hours' => $course?->pricingLevelChangeHoursBefore, 'allowed' => $course?->pricingLevelChangeAllowed !== false], 'materialsFee' => ['keepsFee' => $keepsFee], 'noPermission' => ! $mayManage,
    'classLine' => 'Each new class of it starts with these as its own.', 'recordWord' => 'course'])
@include('admin.courses.taxClassFields')
<x-field :form="$form" :faults="$faults" :field="CourseInput::LENGTH" :name="CourseInput::LENGTH" label="Length of course" type="number" width="short" :value="$drawn[CourseInput::LENGTH] ?? ''"
         hint="Empty is not set. Where a class has several meetings, it is each meeting's length." :api-field="CourseInput::LENGTH_SENT">
    <x-slot:suffix><span class="input-group-text">minutes</span></x-slot:suffix>
</x-field>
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
