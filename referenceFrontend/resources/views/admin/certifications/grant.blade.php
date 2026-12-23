{{--
    Granting a person a certification by hand
    (App\Http\Controllers\Admin\Certifications\ShowGrantCertification, CERT-4, CERT-15), a form's own page
    (<x-modal-page>) that the Access section of the person's page opens in a modal. $personId is the person;
    $personName their name, or null where the admin may grant but may not see the person, who is then "this
    person" and nothing else of them is drawn. $certifications are those offered, with $certificationsRefusal
    where the list was refused; $chosen the one chosen to start with, where the form was opened from a
    certification's page, which it then goes back to. The note is plain text wherever it is shown.
    $idempotencyKey is the key the form sends, so a second press grants once. $missing is what the person does
    not have of the certification the last sending named, each with what asks it, or null; $anywayFor the
    certification Grant anyway is drawn for, or null for Grant it; $refusalReplaced whether the warning stands
    in place of the refusal; $overrideRefused whether the server refused Grant anyway to this caller, when it
    is drawn disabled with a few words. Grant anyway and the warning show only while that certification is
    chosen (<x-fits>), and Grant it while another is, so a changed choice sends a plain grant; $others lists
    the others for it, with none chosen as an empty value at the end.
--}}
@use('App\Http\Controllers\Admin\Certifications\GrantCertification')
@use('App\Http\Controllers\Admin\Certifications\ShowGrantCertification')
@use('App\Support\Admin\CertificationWords')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\RequirementWords')
@php
    $form = GrantCertification::FORM;
    $typed = $faults->form === $form;
    $picked = (string) ($typed ? old('certificationId', $chosen ?? '') : ($chosen ?? ''));
    $fromCertification = $chosen !== null;
    $named = $personName ?? 'this person';
    $anyway = $anywayFor !== null;
    $offered = $anyway && ! $overrideRefused;
    $anywayName = $missing[0]->certification->name ?? collect($certifications)->firstWhere('id', $anywayFor)?->name ?? 'the certification chosen';
    $others = $anyway ? implode(' ', [...array_values(array_filter(array_map(static fn (\App\ApiClient\Certification $one): string => $one->id, $certifications), static fn (string $id): bool => $id !== $anywayFor)), '']) : '';
@endphp
<x-layouts.admin :title="ShowGrantCertification::TITLE" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page operation="grantCertification" :title="ShowGrantCertification::TITLE" id="grantCertification" testid="grantCertificationForm" :save="$anyway ? 'Grant anyway' : 'Grant it'"
                  :back="$fromCertification ? route('admin.certifications.show', ['certificationId' => $chosen]) : route('admin.people.show', ['personId' => $personId, ...\App\Support\Admin\Lists\OpenedFrom::keptOrSent(request())]).'#'.\App\Support\Admin\PersonSections::ACCESS"
                  :action="route('admin.people.certifications.store', ['personId' => $personId, ...($fromCertification ? [] : \App\Support\Admin\Lists\OpenedFrom::keptOrSent(request()))])"
                  :refusal="$refusalReplaced ? null : $faults->refusalFor($form)" :save-disabled="$overrideRefused ? ShowGrantCertification::NO_OVERRIDE : null"
                  :save-shown-when="$anyway ? 'certificationId:'.$anywayFor : null" :save-current="$picked">
        <x-slot:line>For {{ $named }}. Grant it after a one-to-one check. A holder who is due for renewal is renewed.</x-slot:line>
        @if ($anyway)
            <x-slot:actions>
                <x-button variant="primary" testid="grantPlain" :shown-when="'certificationId:'.$others" :current="$picked">Grant it</x-button>
            </x-slot:actions>
        @endif
        @if ($certificationsRefusal !== null)
            <x-refusal :refusal="$certificationsRefusal" />
        @endif
        @if ($anyway)
            <x-fits :class="$refusalReplaced ? 'mh-modal__refusal' : null" :data-mh-modal-refusal="$refusalReplaced" :tabindex="$refusalReplaced ? '-1' : null" :when="'certificationId:'.$anywayFor" :current="$picked">
                <x-alert tone="warning" role="alert" data-testid="unmetRequirements">
                    @if ($missing !== null)
                        <h2 class="alert-title h4">{{ ucfirst($named) }} doesn't have everything {{ $anywayName }} requires.</h2>
                        <ul>
                            @foreach ($missing as $requirement)
                                <li data-testid="unmetRequirement">{{ ucfirst(RequirementWords::missing($requirement->type, $requirement->document?->title, $requirement->accepts)) }} <span class="text-secondary">({{ RequirementWords::from($requirement->from) }})</span></li>
                            @endforeach
                        </ul>
                    @endif
                    @if ($offered)
                        <p>Grant anyway grants it without them, and the grant records what was missing.</p>
                    @endif
                    <p class="mb-0" data-testid="anywayFor">This warning is about {{ $anywayName }} alone. Another certification is granted only where {{ $named }} has what it requires.</p>
                </x-alert>
            </x-fits>
            @if ($offered)
                <input type="hidden" name="{{ GrantCertification::OVERRIDE }}" value="{{ $anywayFor }}">
            @endif
        @endif
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @foreach ($fromCertification ? [] : \App\Support\Admin\Lists\OpenedFrom::keptOrSent(request()) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        @if ($fromCertification)
            <input type="hidden" name="{{ GrantCertification::FROM_CERTIFICATION }}" value="1">
        @endif
        @if ($certifications === [])
            <div class="mb-3">
                <label class="form-label required" for="grantCertificationId">Certification</label>
                <p class="text-secondary mb-0" data-testid="noCertificationsToGrant">There is no certification you may grant.</p>
                @if ($faults->fieldFor($form, 'certificationId') !== null)
                    <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'certificationId') }}</div>
                @endif
            </div>
        @else
            <x-field :form="$form" :faults="$faults" field="certificationId" id="grantCertificationId" label="Certification" type="select" required>
                <option value="">Choose a certification</option>
                @foreach ($certifications as $certification)
                    <option value="{{ $certification->id }}" @selected($picked === $certification->id)>{{ $certification->name }} ({{ CertificationWords::validity($certification->validityDays) }})</option>
                @endforeach
            </x-field>
        @endif
        <x-field :form="$form" :faults="$faults" field="note" label="Note" type="textarea" required hint="What the check covered, such as Showed safe start-up and shut-down." />
    </x-modal-page>
</x-layouts.admin>
