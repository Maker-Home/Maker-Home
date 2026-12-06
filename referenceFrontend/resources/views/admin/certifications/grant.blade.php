{{--
    Granting a person a certification by hand (App\Http\Controllers\Admin\Certifications\
    ShowGrantCertification, CERT-4): $personId is the person it is for, and $personName their name, or null
    where the admin may grant but may not see the person, who is then named "this person" and nothing else
    of them is drawn; $certifications are those the API gave
    that may be granted by hand and are not deleted, with $certificationsRefusal where it refused. The
    certification is a choice, $chosen to start with where the form was opened from a certification's page,
    which it then goes back to and Cancel leads to, and otherwise the Access section of the person's page; then the note of what the one-to-one check covered, which is plain text
    wherever it is shown. $idempotencyKey is the key the form sends, so a second press grants once. It is a
    form's own page (<x-modal-page>): the Access section of the person's page opens it in a modal.

    $missing is what the person does not have of the certification the last sending named, each with what
    asks it (CERT-15), or null, and $anywayFor the certification Grant anyway is drawn for, or null for
    Grant it. A warning names each missing, in place of the refusal where $refusalReplaced says so, and
    beside it otherwise, and says which certification it is about. Save is Grant anyway, which sends the
    form again with the certification it was offered for; where $overrideRefused says the server refused
    Grant anyway to this caller, it is drawn disabled with a few words. Grant anyway and the warning are
    shown only while that certification is chosen (data-mh-shown-when, public/assets/formFits.js), and
    Grant it, drawn hidden beside them, while another is, so a changed choice reads and sends as a plain
    grant; $others lists the others for it, and none chosen, as an empty value at the end. With script off
    Grant anyway stands for any choice, and a plain grant goes for another.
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
                  :save-shown-when="$anyway ? 'certificationId:'.$anywayFor : null">
        <x-slot:line>For {{ $named }}. Grant it after a one-to-one check. A holder who is due for renewal is renewed.</x-slot:line>
        @if ($anyway)
            <x-slot:actions>
                <x-button variant="primary" testid="grantPlain" hidden data-mh-shown-when="certificationId:{{ $others }}">Grant it</x-button>
            </x-slot:actions>
        @endif
        @if ($certificationsRefusal !== null)
            <x-refusal :refusal="$certificationsRefusal" />
        @endif
        @if ($anyway)
            <div @class(['mh-modal__refusal' => $refusalReplaced]) @if ($refusalReplaced) data-mh-modal-refusal tabindex="-1" @endif data-mh-shown-when="certificationId:{{ $anywayFor }}">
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
            </div>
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
                <p class="text-secondary mb-0" data-testid="noCertificationsToGrant">No certification you may grant is granted by hand.</p>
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
