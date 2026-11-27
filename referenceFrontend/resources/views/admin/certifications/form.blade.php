{{--
    The form that defines a certification or edits one (App\Http\Controllers\Admin\Certifications\
    ShowCertificationForm, CERT-1, CERT-6, CERT-7): $certification is the one edited, or null for a new one.
    In order: the name, the description, the area it is managed from, drawn as the tree of $areas where the
    caller may see areas, how many days a period lasts, left empty for one that never expires, how many days
    before its end renewal opens and how many after its end it can still be renewed, the ways it renews, the
    course that grants it and the one that refreshes it, chosen from $courses where the caller may see
    courses, and whether it may be granted by hand. Where $areas or
    $courses is null, the caller may not list them: the field is drawn disabled with what the certification
    holds now and the kit's sentence as its hint, and is not sent. Each field is named as App\Http\Controllers\Admin\Certifications\SaveCertification
    reads it. $idempotencyKey is a new one's key; an edit carries the certification's version tag as it was read
    (App\Support\Admin\RecordTags). It is a form's own page (<x-modal-page>), full width: on a desktop the
    fields above stand on the left and its Requirements on the right, and on a phone one under the other.

    Requirements (CERT-15): the certification's rows in order, or one empty row, with Remove on each and
    "+ Add requirement" under them (<x-repeater>, admin.certifications.requirementRow), each a type and the
    one field it takes, the agreement chosen from $agreements; after a refusal, or a press of Add or Remove
    with script off, what was typed. A fault the server names on the whole list is drawn above the rows.
    formFits.js, which this page loads, as do the list and the certification's page that open it in a
    modal, shows each row's field for its type.

    Documents (CNT-7), on an edit alone, under its Requirements: admin.documents.carriedFields, with
    $documentRows the ticks and $documentsCarried what it carries as it was read, sent in the same
    changeCertification only where they changed. orderRows.js, which this page loads, as does the
    certification's page that opens it in a modal, orders the ticked ones.
--}}
@use('App\ApiClient\RenewalMethod')
@use('App\Http\Controllers\Admin\Certifications\RequirementRows')
@use('App\Http\Controllers\Admin\Certifications\SaveCertification')
@use('App\Support\Admin\CertificationWords')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Kit\NoPermission')
@php
    $form = SaveCertification::FORM;
    $refused = $faults->refusalFor($form);
    $typed = $faults->form === $form;
    $areaChosen = (string) ($typed ? old('areaId', '') : ($certification?->area?->id ?? ''));
    $courseChosen = (string) ($typed ? old('courseId', '') : ($certification?->course?->id ?? ''));
    $refresherChosen = (string) ($typed ? old('refresherCourseId', '') : ($certification?->refresherCourse?->id ?? ''));
    $methodsChosen = $typed
        ? array_map('strval', (array) old('renewalMethods', []))
        : array_map(static fn (RenewalMethod|string $method): string => $method instanceof RenewalMethod ? $method->value : $method, $certification?->renewalMethods ?? []);
    $byHand = $typed ? old('grantedByHand') === '1' : ($certification?->grantedByHand ?? true);
    $removesFromChannel = $typed ? old('removesFromCourseChannel') === '1' : ($certification?->removesFromCourseChannel ?? false);
    $drawnValidity = $certification === null || $certification->validityDays === null ? '' : (string) $certification->validityDays;
    $requirementRows = RequirementRows::rows($certification === null ? [] : $certification->requirements, $typed, (array) old(RequirementRows::FIELD, []));
    $requirementsFault = $faults->fieldFor($form, RequirementRows::FIELD);
@endphp
<x-layouts.admin :title="$title" width="full">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/orderRows.js?v={{ (int) filemtime(public_path('assets/orderRows.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="$title" id="certification" testid="certificationForm" width="full" :save="$certification === null ? 'Define it' : 'Save'" :method="$certification === null ? 'post' : 'patch'"
                  :back="$certification === null ? route('admin.certifications.index') : route('admin.certifications.show', ['certificationId' => $certification->id])"
                  :action="$certification === null ? route('admin.certifications.add') : route('admin.certifications.change', ['certificationId' => $certification->id])"
                  :refusal="$refused" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $certification?->etag)">
        <x-slot:line>Name it the way people here call it, such as Laser cutter or Orientation.</x-slot:line>
        @if ($idempotencyKey !== null)
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @endif
        @if ($certification !== null)
            <input type="hidden" name="{{ SaveCertification::DRAWN_VALIDITY }}" value="{{ $drawnValidity }}">
        @endif
        <input type="hidden" name="{{ RequirementRows::DRAWN }}" value="1">
        <div data-testid="certificationFields">
            <x-field :form="$form" :faults="$faults" field="name" label="Name" :value="$certification?->name" required autocomplete="off" />
            <x-field :form="$form" :faults="$faults" field="description" label="Description" type="textarea" :value="$certification?->description" hint="What it covers, as plain text." />
            @if ($areas !== null)
                <input type="hidden" name="{{ SaveCertification::AREA_DRAWN }}" value="1">
            @endif
            <x-field :form="$form" :faults="$faults" field="areaId" id="certificationArea" label="Managed from" type="select" :no-permission="$areas === null" hint="That area's steward defines, grants and revokes it. It says nothing of what it opens: that is set on each tool and area." testid="certificationArea">
                @if ($areas !== null)
                    <option value="">{{ CertificationWords::WHOLE_ORGANIZATION }}</option>
                    @include('admin.places.areaOptions', ['rows' => $areas, 'chosen' => $areaChosen])
                @else
                    <option value="" selected>{{ $certification?->area?->name ?? CertificationWords::WHOLE_ORGANIZATION }}</option>
                @endif
            </x-field>
            <x-field :form="$form" :faults="$faults" field="validityDays" label="Valid for, in days" :value="$drawnValidity" hint="Leave empty for one that does not expire. A new figure counts from today for everyone who holds it." autocomplete="off" />
            <x-field :form="$form" :faults="$faults" field="renewalOpensDays" label="Renewal opens, days before it expires" :value="$certification === null ? null : (string) $certification->renewalOpensDays" hint="Leave empty for the usual figure." autocomplete="off" />
            <x-field :form="$form" :faults="$faults" field="renewableDaysAfterExpiry" label="Can be renewed, days after it expires" :value="$certification === null ? null : (string) $certification->renewableDaysAfterExpiry" hint="After that it is earned again from the start. Leave empty for the usual figure." autocomplete="off" />
            <fieldset class="mb-3" data-testid="renewalMethodsField">
                <legend class="form-label">Renews by</legend>
                @foreach (RenewalMethod::cases() as $method)
                    <label class="form-check">
                        <input class="form-check-input" type="checkbox" name="renewalMethods[]" value="{{ $method->value }}" @checked(in_array($method->value, $methodsChosen, true))>
                        <span class="form-check-label">{{ CertificationWords::renewalMethod($method) }}</span>
                    </label>
                @endforeach
                <div class="form-hint">With none ticked, it is earned again from the start each time.</div>
                <x-admin.field-error field="renewalMethods" id="certificationMethodsError" />
            </fieldset>
            @if ($courses !== null)
                <input type="hidden" name="{{ SaveCertification::COURSES_DRAWN }}" value="1">
            @endif
            @php($courseFields = ['courseId' => ['Course', 'Completing a class of it grants this certification.', $courseChosen, $certification?->course], 'refresherCourseId' => ['Refresher course', 'Completing a class of it renews this certification.', $refresherChosen, $certification?->refresherCourse]])
            @foreach ($courseFields as $field => [$label, $hint, $chosen, $held])
                <x-field :form="$form" :faults="$faults" :field="$field" :id="'certification'.ucfirst($field)" :label="$label" type="select" :no-permission="$courses === null" :hint="$hint" :testid="'certification'.ucfirst($field)">
                    @if ($courses !== null)
                        <option value="">None</option>
                        @foreach ($courses as $course)
                            <option value="{{ $course->id }}" @selected($chosen === $course->id)>{{ $course->name }}</option>
                        @endforeach
                    @else
                        <option value="" selected>{{ $held?->name ?? 'None' }}</option>
                    @endif
                </x-field>
            @endforeach
            <input type="hidden" name="grantedByHand" value="0">
            <x-field :form="$form" :faults="$faults" field="grantedByHand" id="certificationByHand" label="May be granted by hand" type="checkbox" value="1" :checked="$byHand" hint="A person allowed to grant it does so after a one-to-one check, with a note." />
            <input type="hidden" name="removesFromCourseChannel" value="0">
            <x-field :form="$form" :faults="$faults" field="removesFromCourseChannel" id="certificationCourseChannel" label="Remove people from the course's channel when this certification expires or is revoked" type="checkbox" value="1" :checked="$removesFromChannel" hint="Turning this on removes from the course's channel, at the next sync, everyone whose certification has expired or been revoked. Each is told." testid="certificationRemovesFromCourseChannel" />
        </div>
        <div data-testid="certificationRequirementsField">
            <fieldset class="mb-3">
                <legend class="form-label">Requirements</legend>
                @if ($requirementsFault !== null)
                    <div class="invalid-feedback d-block mb-2" id="{{ $form }}-requirements-error">{{ $requirementsFault }}</div>
                @endif
                <x-repeater :name="RequirementRows::FIELD" thing="requirement" :rows="$requirementRows" :blank="RequirementRows::BLANK" row="admin.certifications.requirementRow" testid="requirementRow"
                            :with="['form' => $form, 'faults' => $faults, 'agreements' => $agreements]" />
            </fieldset>
            @if ($certification !== null)
                @include('admin.documents.carriedFields', ['rows' => $documentRows, 'carried' => $documentsCarried, 'form' => $form, 'signedInOrder' => false])
            @endif
        </div>
    </x-modal-page>
</x-layouts.admin>
