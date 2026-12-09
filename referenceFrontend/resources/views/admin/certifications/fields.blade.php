{{--
    A certification's own fields, on its page and on a new one's (admin.certifications.show, CERT-1, CERT-6):
    the name, the description, the area it is managed from, drawn as the tree of $areas, how many days a
    period lasts, left empty for one that never expires, how many days before its end renewal opens and how
    many after its end it can still be renewed, the ways it renews, the course that grants it and the one that
    refreshes it, chosen from $courses, whether it may be granted by hand, and whether people are removed from
    the course's channel when it expires or is revoked. Where $areas or $courses is null the choice is drawn
    disabled with what the certification holds now and, as its hint, the refusal of the list in
    $areasRefused or $coursesRefused, or else the kit's sentence, and is not sent. $certification is null for a
    new one. $typed says the form is drawn again with what was typed. Each field is named as
    App\Http\Controllers\Admin\Certifications\CertificationInput reads it; on an existing certification the
    validity it was drawn with stands beside it.
--}}
@use('App\ApiClient\RenewalMethod')
@use('App\Http\Controllers\Admin\Certifications\CertificationInput')
@use('App\Support\Admin\CertificationWords')
@php
    $areaChosen = (string) ($typed ? old('areaId', '') : ($certification?->area?->id ?? ''));
    $courseChosen = (string) ($typed ? old('courseId', '') : ($certification?->course?->id ?? ''));
    $refresherChosen = (string) ($typed ? old('refresherCourseId', '') : ($certification?->refresherCourse?->id ?? ''));
    $methodsChosen = $typed
        ? array_map('strval', (array) old('renewalMethods', []))
        : array_map(static fn (RenewalMethod|string $method): string => $method instanceof RenewalMethod ? $method->value : $method, $certification?->renewalMethods ?? []);
    $byHand = $typed ? old('grantedByHand') === '1' : ($certification?->grantedByHand ?? true);
    $removesFromChannel = $typed ? old('removesFromCourseChannel') === '1' : ($certification?->removesFromCourseChannel ?? false);
    $drawnValidity = $certification === null || $certification->validityDays === null ? '' : (string) $certification->validityDays;
    $areasOff = $areas === null ? ($areasRefused?->message ?? \App\Support\Kit\NoPermission::WORDS) : null;
    $coursesOff = $courses === null ? ($coursesRefused?->message ?? \App\Support\Kit\NoPermission::WORDS) : null;
@endphp
<div data-testid="certificationFields">
    @if ($certification !== null)
        <input type="hidden" name="{{ CertificationInput::DRAWN_VALIDITY }}" value="{{ $drawnValidity }}">
    @endif
    <x-field :form="$form" :faults="$faults" field="name" label="Name" width="long" :value="$certification?->name" required autocomplete="off" hint="Name it the way people here call it, such as Laser engraver or Orientation." />
    <x-field :form="$form" :faults="$faults" field="description" label="Description" type="textarea" :value="$certification?->description" hint="What it covers, as plain text." />
    @if ($areas !== null)
        <input type="hidden" name="{{ CertificationInput::AREA_DRAWN }}" value="1">
    @endif
    <x-field :form="$form" :faults="$faults" field="areaId" id="certificationArea" label="Managed from" type="select" :disabled="$areas === null" :hint="$areasOff ?? 'That area\'s steward defines, grants and revokes it. It says nothing of what it opens: that is set on each tool and area.'" testid="certificationArea">
        @if ($areas !== null)
            <option value="">{{ CertificationWords::WHOLE_ORGANIZATION }}</option>
            @include('admin.places.areaOptions', ['rows' => $areas, 'chosen' => $areaChosen])
        @else
            <option value="" selected>{{ $certification?->area?->name ?? CertificationWords::WHOLE_ORGANIZATION }}</option>
        @endif
    </x-field>
    <x-field :form="$form" :faults="$faults" field="validityDays" label="Valid for, in days" width="short" :value="$drawnValidity" hint="Leave empty for one that does not expire. A new figure counts from today for everyone who holds it." autocomplete="off" />
    <x-field :form="$form" :faults="$faults" field="renewalOpensDays" label="Renewal opens, days before it expires" width="short" :value="$certification === null ? null : (string) $certification->renewalOpensDays" hint="Leave empty for the usual figure." autocomplete="off" />
    <x-field :form="$form" :faults="$faults" field="renewableDaysAfterExpiry" label="Can be renewed, days after it expires" width="short" :value="$certification === null ? null : (string) $certification->renewableDaysAfterExpiry" hint="After that it is earned again from the start. Leave empty for the usual figure." autocomplete="off" />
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
        <input type="hidden" name="{{ CertificationInput::COURSES_DRAWN }}" value="1">
    @endif
    @php($courseFields = ['courseId' => ['Course', 'Completing a class of it grants this certification.', $courseChosen, $certification?->course], 'refresherCourseId' => ['Refresher course', 'Completing a class of it renews this certification.', $refresherChosen, $certification?->refresherCourse]])
    @foreach ($courseFields as $field => [$label, $hint, $chosen, $held])
        <x-field :form="$form" :faults="$faults" :field="$field" :id="'certification'.ucfirst($field)" :label="$label" type="select" :disabled="$courses === null" :hint="$coursesOff ?? $hint" :testid="'certification'.ucfirst($field)">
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
