{{--
    A program's fields for the form 'program', named as the program operations name them, but the length,
    typed in minutes and sent in seconds (App\Http\Controllers\Admin\Programs\ProgramInput): what it is, its
    name, text, categories and certifications; its rules, who can come (<x-feature::sessions.who-can-come>), which
    every class of it follows; and its
    length, which every class of it takes, first on its tab, then how a person comes to its sessions,
    Registration (admin.shared.registrationChoices, EVT-28), then its pricing levels and seats
    (admin.shared.pricingLevels), its seats one number or a number on each level in the levels' table, and
    the group Registration and cancellation (admin.shared.termsFields), one table of the terms each new
    class of it starts with as its own, its change of option and its materials fee among them. $program
    is the program they start from, or null for a new one; $currency is the organization's currency, which
    every price is typed in and which the form carries. With a program, the form also carries what each
    field was drawn with, so that only what is chosen otherwise is sent: its pricing levels are carried as
    one text, and sent whole where they were typed otherwise. A price left empty is not set: it is never
    sent as zero, which is free.

    The description is Markdown, written in the documents' editor (public/assets/documentEditor.js, which
    the program's page loads, admin.documents.editorAssets): its text area is marked data-mh-document-editor
    with no files, so the editor offers nothing to insert, and the box grows with the text. With script off
    the text area shows and is sent.

    Under the description stand four lines of pills (<x-pills-field>), each "None" until something is
    added and each adding through a search by name (admin.picks.*): Categories; Prerequisites, the
    certifications a person must hold to register; Grants certifications, what completing a class of it
    grants, and Refreshes certifications, what completing a class of it renews, each set here and nowhere
    else (CERT-1), each drawn with no pills, the add control disabled and the kit's sentence, and never sent,
    for an admin who may not list the certifications. A line's
    add control is drawn disabled with the kit's sentence where the admin may not make its search's list
    call. The search names the program that grants or refreshes each certification already, so the admin sees
    what adding it moves. Grants and Refreshes are drawn with no add control and no remove marks, and with the
    kit's sentence, where the admin may not call changeCertification ($mayGrant false), and are never sent then. Roster is a choice
    among the roster types the API declares ($rosterTypes, or a ShownRefusal), by name: a new program
    starts on the standard roster, and a program keeps its own type chosen, a key no longer declared listed
    by itself and marked "(not installed)". It is drawn disabled with the kit's sentence, and never sent,
    for an admin who may not manage programs ($mayManage false). Under it, its roster scope and the fields
    its instructors can edit (admin/programs/rosterScopeFields.blade.php, from $editableFields). After the
    pricing levels, the tax class of the seat and of the materials fee of every class of it
    (admin/programs/taxClassFields.blade.php, from $taxChoices). Last, Access overrides, what a class's
    registrations also unlock, the usual arrangement every class of it takes when it is made (R392): the one
    partial admin/shared/sessionAccessFields.blade.php, offered from $accessChoices, which a new program draws
    as it starts and a program draws as the server answered it, with what it drew so a save sends it only
    where it differs, and under it that classes already scheduled keep their access. Where the server
    gives no access of the program, the fieldset says the kit's sentence and sends nothing.

    A program's type, Class or Event (EVT-1), heads `about`: on a new program the choice Type, drawn as words
    with a hidden field where the address fixed it ($newType, `?type=`); on a program, its type as words, read
    only, since it never changes. What is a class's alone, its prerequisites, the certifications it grants
    and refreshes, its roster with its scope and its instructors' editable fields, and its reviews, is drawn
    disabled on an Event program, with the words of the refusal `notAClass`
    (App\Http\Controllers\Admin\Programs\ProgramWords::NOT_A_CLASS), never left out (D312); on a new program
    it follows the choice Type (<x-fits> enabledWhen). An Event program's `attend` also asks Override
    Agreements, ask for none (ProgramInput::AGREEMENTS), which a class never asks, since a class always asks
    agreements.

    `$only` draws one part of them, where the program's page lays them out in its sections
    (admin/programs/show.blade.php): `about` (the hidden fields, the name, the description and the four
    lines), `attend` (who can come), `roster` (the roster type, its scope and the fields its instructors can
    edit), `reviews`, `prices` (the pricing levels and seats to the length) and `access`. Unset or null, it
    draws them all, in the order above.

    The group Reviews (`reviews`) says whether its classes ask their attendees for a review (EVT-47), behind
    its own switch Use the organization's settings (ProgramInput::REVIEWS_FOLLOWS), after a hidden `0`: on
    where the program's read leaves `reviewsAsked` out, as a new program's, and as it was sent where the
    form is drawn again. On, the switch Ask attendees for a review is drawn disabled showing the value in
    force: the program's `effectiveReviewsAsked`, or the organization's `sessionTerms` for a new program, so no
    setting is read; and the kit's rule (<x-fits> enabledWhen) enables it while the switch is turned off,
    keeping that value as a start. Where neither is given it is drawn off, with the words that it is set on
    the Session settings page. Off, it is the program's own. The group Registration and cancellation draws the
    values in force the same way, from the program's `effectiveTerms` or the organization's `sessionTerms`.
--}}
@use('App\Http\Controllers\Admin\Programs\ProgramInput')
@use('App\Support\Sessions\RosterTypeWords')
@inject('fieldsPerson', 'App\Services\Admin\CurrentPerson')
@inject('fieldsOrganization', 'App\Services\Admin\OrganizationTime')
@php
    $form = 'program';
    $only ??= null;
    $shows = static fn (string $part): bool => $only === null || $only === $part;
    $drawn = $program === null ? null : [
        'name' => $program->name,
        'description' => $program->description,
        \App\Support\Admin\Sessions\PricingLevelForm::FIELD => \App\Support\Admin\Sessions\PricingLevelForm::signatureOf($program->pricingLevels),
        ProgramInput::LENGTH => $program->lengthSeconds === null ? '' : (string) intdiv($program->lengthSeconds, ProgramInput::MINUTE),
        'seats' => $program->seats === null ? '' : (string) $program->seats,
        \App\Support\Admin\Sessions\TermsForm::CHANGE => \App\Support\Admin\Sessions\TermsForm::changeDrawn($program->pricingLevelChangeHoursBefore, $program->pricingLevelChangeAllowed),
        \App\Support\Admin\Sessions\PricingLevelForm::KEEPS_FEE => $program->keepsMaterialsFee === null ? '' : ($program->keepsMaterialsFee ? '1' : '0'),
        ProgramInput::CATEGORIES => implode(' ', array_map(static fn (\App\ApiClient\SessionNamed $category): string => $category->id, $program->categories)),
        ProgramInput::SESSION_REVIEWS => $program->reviewsAsked === null ? '' : ($program->reviewsAsked ? '1' : '0'),
        ProgramInput::ROSTER_TYPE => $program->rosterType,
        ProgramInput::REGISTRATION => $program->registration->value,
        ...\App\Support\Admin\Sessions\TermsForm::drawn($program->registrationClosesHoursBefore, $program->cancelHoursBefore, $program->cancellationFeePercent),
    ];
    $certificationIds = static fn (?array $named): array => array_map(static fn (\App\ApiClient\Reference $certification): string => $certification->id, $named ?? []);
    $seesCertifications = $fieldsPerson->mayCall('listCertifications');
    if ($drawn !== null && $seesCertifications) {
        $drawn[ProgramInput::REQUIRED] = implode(' ', $certificationIds($program->requiredCertifications));
        $drawn += $mayGrant ? [ProgramInput::GRANTED => implode(' ', $certificationIds($program->grantedCertifications)), ProgramInput::REFRESHED => implode(' ', $certificationIds($program->refreshedCertifications))] : [];
    }
    $refused = $faults->form === $form;
    $named = static fn (array $things): array => array_map(static fn (object $thing): array => ['id' => $thing->id, 'name' => $thing->name ?? $thing->title], $things);
    $listWhyOff = static fn (string $operation): ?string => $fieldsPerson->mayCall($operation) ? null : \App\Support\Kit\NoPermission::WORDS;
    $keepsFee = $refused && is_string(old(\App\Support\Admin\Sessions\PricingLevelForm::KEEPS_FEE)) ? old(\App\Support\Admin\Sessions\PricingLevelForm::KEEPS_FEE) : ($program?->keepsMaterialsFee === null ? '' : ($program->keepsMaterialsFee ? '1' : '0'));
    $rosterChoices = [];
    foreach ($rosterTypes instanceof \App\Support\Api\ShownRefusal ? [] : $rosterTypes as $rosterType) {
        $rosterChoices[$rosterType->key] = $rosterType->name;
    }
    if ($program !== null && ! isset($rosterChoices[$program->rosterType])) {
        $rosterChoices[$program->rosterType] = $program->rosterTypeDeclared ? $program->rosterType : $program->rosterType.' '.RosterTypeWords::NOT_INSTALLED_MARK;
    }
    $rosterChosen = $refused && is_string(old(ProgramInput::ROSTER_TYPE)) ? old(ProgramInput::ROSTER_TYPE) : ($program?->rosterType ?? RosterTypeWords::STANDARD);
    $rosterFault = $faults->fieldFor($form, ProgramInput::ROSTER_TYPE);
    $reviewsSent = $refused ? old(ProgramInput::REVIEWS_FOLLOWS) : null;
    $reviewsFollow = is_string($reviewsSent) ? $reviewsSent === '1' : $program?->reviewsAsked === null;
    // What applies where the program states nothing: its own answer's, or the organization's for a new program (EVT-7, EVT-47).
    $organizationTerms = $program === null ? $fieldsOrganization->organization()?->sessionTerms : null;
    $reviewsInForce = $program !== null ? $program->effectiveReviewsAsked : $organizationTerms?->reviewsAsked;
    $termsInForce = \App\Support\Admin\Sessions\TermsInForce::of($program !== null ? $program->effectiveTerms : $organizationTerms);
    $reviewsChecked = $reviewsFollow ? $reviewsInForce === true : $program?->reviewsAsked ?? $reviewsInForce === true;
    $newType ??= null;
    $typeNow = $program !== null ? ($program->type === \App\ApiClient\ProgramType::Event ? 'event' : 'class') : ($refused && is_string(old(ProgramInput::TYPE)) ? old(ProgramInput::TYPE) : ($newType ?? 'class'));
    // A class's own parts follow the choice Type on a new program, and stand disabled on an Event program.
    $classOnlyWhen = $program === null && $newType === null ? ProgramInput::TYPE.':class' : null;
    $classOnlyOff = $classOnlyWhen === null && $typeNow === 'event';
    $registrationNow = $refused && is_string(old(ProgramInput::REGISTRATION)) ? old(ProgramInput::REGISTRATION) : ($program?->registration->value ?? \App\ApiClient\SessionRegistration::Here->value);
    $agreementsAsked = $refused && is_string(old(ProgramInput::AGREEMENTS)) ? old(ProgramInput::AGREEMENTS) : ($program !== null && ! $program->agreementsAsked ? '0' : '1');
@endphp
@if ($shows('about'))
<input type="hidden" name="{{ ProgramInput::CURRENCY }}" value="{{ $currency }}">
@if ($drawn !== null)
    @foreach ($drawn as $field => $text)
        <input type="hidden" name="{{ ProgramInput::DRAWN }}[{{ $field }}]" value="{{ $text }}">
    @endforeach
@endif
@if ($program !== null)
    <div class="mb-3" data-testid="programType">
        <span class="form-label d-block">Type</span>
        <p class="mb-0">{{ $typeNow === 'event' ? 'Event' : 'Class' }}</p>
    </div>
@elseif ($newType !== null)
    <div class="mb-3" data-testid="programType">
        <input type="hidden" name="{{ ProgramInput::TYPE }}" value="{{ $newType }}">
        <input type="hidden" name="fixedType" value="1">
        <span class="form-label d-block">Type</span>
        <p class="mb-0">{{ $newType === 'event' ? 'Event' : 'Class' }}</p>
    </div>
@else
    <x-choices class="mb-3" :name="ProgramInput::TYPE" :id="$form.'-type'" label="Type" :value="$typeNow" :choices="['class' => 'Class', 'event' => 'Event']" :form="$form" :faults="$faults" :field="ProgramInput::TYPE"
               hint="A class is taught by its instructors and can grant certifications; an event, such as an open night, has hosts. It never changes." data-testid="programTypeChoice" />
@endif
<x-field :form="$form" :faults="$faults" field="name" label="Name" width="long" :value="$program?->name ?? ''" required autocomplete="off" />
<x-field :form="$form" :faults="$faults" field="description" label="Description" type="textarea" :value="$program?->description ?? ''" hint="What every class of it is about. Say here what a person needs before they attend." rows="8" data-mh-document-editor data-mh-document-files="[]" />
<x-pills-field :form="$form" :faults="$faults" :field="ProgramInput::CATEGORIES" :name="ProgramInput::CATEGORIES" label="Categories" :chosen="$named($program?->categories ?? [])"
               :search="route('admin.picks.categories')" add-label="+ Add a category" hint="Every class of it is listed under these on the calendar. Up to eight."
               :add-why-off="$listWhyOff('listCategories')" testid="programCategories" />
<x-fits as="fieldset" :enabled-when="$classOnlyWhen" :current="$typeNow" :disabled="$classOnlyOff" data-testid="classOnlyCertifications">
<legend class="visually-hidden">Certifications</legend>
<x-pills-field :form="$form" :faults="$faults" :field="ProgramInput::REQUIRED" :name="ProgramInput::REQUIRED" label="Prerequisites" :chosen="$named($program?->requiredCertifications ?? [])"
               :search="route('admin.picks.certifications')" add-label="+ Add a prerequisite" hint="Certifications a person must hold to register."
               :unseen="! $seesCertifications" testid="programRequires" />
<x-pills-field :form="$form" :faults="$faults" :field="ProgramInput::GRANTED" :name="ProgramInput::GRANTED" label="Grants certifications" :chosen="$named($program?->grantedCertifications ?? [])"
               :search="route('admin.picks.certifications')" add-label="+ Add a certification" hint="Completing a class of it grants these."
               :no-permission="! $mayGrant" :unseen="! $seesCertifications" testid="programGrants" />
<x-pills-field :form="$form" :faults="$faults" :field="ProgramInput::REFRESHED" :name="ProgramInput::REFRESHED" label="Refreshes certifications" :chosen="$named($program?->refreshedCertifications ?? [])"
               :search="route('admin.picks.certifications')" add-label="+ Add a certification" hint="Completing a class of it renews these."
               :no-permission="! $mayGrant" :unseen="! $seesCertifications" testid="programRefreshes" />
<x-fits.words>{{ \App\Http\Controllers\Admin\Programs\ProgramWords::NOT_A_CLASS }}</x-fits.words>
</x-fits>
@endif
@if ($shows('attend'))
<x-feature::sessions.who-can-come :form="$form" :faults="$faults" :group="$program?->whoCanCome ?? $newWhoCanCome ?? null" testid="programWhoCanCome" />
@if ($typeNow === 'event' || $classOnlyWhen !== null)
    <x-fits class="mb-3" :when="$classOnlyWhen === null ? null : ProgramInput::TYPE.':event'" :current="$typeNow" data-testid="agreementsOverride">
        {{-- Ticked sends `0` after the hidden `1`: the API's agreementsAsked keeps its sense, and the tick says the override. --}}
        <input type="hidden" name="{{ ProgramInput::AGREEMENTS }}" value="1">
        <x-field :field="ProgramInput::AGREEMENTS" :id="$form.'-agreementsAsked'" label="Override Agreements, ask for none" type="checkbox" value="0" :checked="$agreementsAsked === '0'"
                 hint="The doors there still ask what they ask. A program that asks agreements takes no guests." testid="agreementsAskedOverride" />
    </x-fits>
@endif
@endif
@if ($shows('roster'))
<x-fits as="fieldset" :enabled-when="$classOnlyWhen" :current="$typeNow" :disabled="$classOnlyOff" data-testid="classOnlyRoster">
<legend class="visually-hidden">Roster</legend>
<div class="mb-3" data-testid="programRosterType">
    <x-choices :name="ProgramInput::ROSTER_TYPE" :id="$form.'-rosterType'" label="Roster" :value="$rosterChosen" :choices="$rosterChoices" :disabled="! $mayManage || $rosterChoices === []"
               :hint="$mayManage ? 'The page this program\'s instructors use for each class\'s people. Onboarding opens the onboarding tool with them.' : \App\Support\Kit\NoPermission::WORDS" />
    @if ($rosterFault !== null)
        <div class="invalid-feedback d-block" data-testid="rosterTypeRefused">{{ $rosterFault }}</div>
    @endif
    @if ($rosterTypes instanceof \App\Support\Api\ShownRefusal)
        <x-refusal :refusal="$rosterTypes" />
    @endif
</div>
@include('admin.programs.rosterScopeFields')
<x-fits.words>{{ \App\Http\Controllers\Admin\Programs\ProgramWords::NOT_A_CLASS }}</x-fits.words>
</x-fits>
@endif
@if ($shows('reviews'))
<x-fits as="fieldset" class="mb-3" :enabled-when="$classOnlyWhen" :current="$typeNow" :disabled="$classOnlyOff" data-testid="programReviews">
    <legend class="visually-hidden">Reviews</legend>
    <div class="form-hint mb-2" data-testid="programReviewsLine">Set on the Session settings page; switch it off to set this program's own.</div>
    <input type="hidden" name="{{ ProgramInput::REVIEWS_FOLLOWS }}" value="0">
    <x-field :form="$form" :faults="$faults" :field="ProgramInput::REVIEWS_FOLLOWS" label="Use the organization's settings" type="switch" value="1" :checked="$reviewsFollow"
             :hint="$reviewsInForce !== null ? null : 'Set on the Session settings page.'" testid="programReviewsFollows" />
    <x-fits as="fieldset" :enabled-when="ProgramInput::REVIEWS_FOLLOWS.':'" :current="$reviewsFollow ? '1' : ''" data-testid="programReviewsFollowed">
        <input type="hidden" name="{{ ProgramInput::SESSION_REVIEWS }}" value="0">
        {{-- While it follows, it is drawn from the setting and not from what was sent, since a disabled switch sends nothing. --}}
        <x-field :form="$reviewsFollow ? null : $form" :faults="$reviewsFollow ? null : $faults" :field="ProgramInput::SESSION_REVIEWS" label="Ask attendees for a review" type="switch" value="1" :checked="$reviewsChecked"
                 hint="When attendance is handed in, each person checked in is asked for a review by their chosen channels." testid="programSessionReviewsAsked" />
    </x-fits>
    <x-fits.words>{{ \App\Http\Controllers\Admin\Programs\ProgramWords::NOT_A_CLASS }}</x-fits.words>
</x-fits>
@endif
@if ($shows('prices'))
<x-field :form="$form" :faults="$faults" :field="ProgramInput::LENGTH" :name="ProgramInput::LENGTH" label="Length of program" type="number" width="short" :value="$drawn[ProgramInput::LENGTH] ?? ''"
         hint="Empty is not set. A new class of it lasts this long where its end is left empty." :api-field="ProgramInput::LENGTH_SENT">
    <x-slot:suffix><span class="input-group-text">minutes</span></x-slot:suffix>
</x-field>
@include('admin.shared.registrationChoices', ['form' => $form, 'faults' => $faults, 'value' => $registrationNow, 'disabled' => ! $mayManage])
@include('admin.shared.pricingLevels', ['form' => $form, 'levels' => $program?->pricingLevels, 'currency' => $currency, 'rowTaxChoices' => $program === null && $taxChoices !== null && $taxChoices['refusal'] === null && $taxChoices['classes'] !== null ? $taxChoices : null,
    'seats' => $drawn['seats'] ?? ''])
@include('admin.shared.termsFields', ['form' => $form, 'faults' => $faults, 'closes' => $program?->registrationClosesHoursBefore, 'cancel' => $program?->cancelHoursBefore, 'refund' => $program?->cancellationFeePercent,
    'optionChange' => ['hours' => $program?->pricingLevelChangeHoursBefore, 'allowed' => $program?->pricingLevelChangeAllowed !== false], 'materialsFee' => ['keepsFee' => $keepsFee], 'noPermission' => ! $mayManage,
    'classLine' => 'Each new class of it starts with these as its own.', 'recordWord' => 'program', 'inForce' => $termsInForce])
@include('admin.programs.taxClassFields')
@endif
@if ($shows('access'))
    @if ($program === null || $program->access !== null)
        @include('admin.shared.sessionAccessFields', ['accessForm' => $form, 'accessPrefix' => \App\Support\Admin\Sessions\SessionAccessFields::GROUP.'.', 'access' => $program?->access, 'accessChoices' => $accessChoices, 'accessDrawn' => $program !== null])
    @else
        <fieldset class="mb-3" data-testid="eventAccessFields" disabled>
            <legend class="form-label">Access</legend>
            <div class="form-hint">{{ \App\Support\Kit\NoPermission::WORDS }}</div>
        </fieldset>
    @endif
@endif
