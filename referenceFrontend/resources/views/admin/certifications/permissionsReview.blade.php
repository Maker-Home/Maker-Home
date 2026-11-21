{{--
    The step before what a certification carries is saved (App\Http\Controllers\Admin\Certifications\
    ReviewCertificationPermissions, PRM-7, CERT-2), a form's own page (<x-modal-page>), so the modal the
    form was opened in shows it: "{n} people hold this now and would gain: {permissions}", and where
    something is lost "… and would lose: {permissions}", from the server's preview ($preview), each
    permission named by $meanings; then what it would carry after saving. Its one form sends the set as
    it was typed ($sent), with the key the form drew ($idempotencyKey) and the certification's version tag
    the form was drawn with ($etag, App\Support\Admin\RecordTags), and may ask the person to
    confirm it is them.
--}}
@use('App\Support\Admin\CertificationPermissionsForm')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\Roles\PowerWords')
@php
    $holders = $preview->holdersNow === 1 ? '1 person holds this now' : $preview->holdersNow.' people hold this now';
    $gained = PowerWords::permissions($preview->gained, $meanings);
    $lost = PowerWords::permissions($preview->lost, $meanings);
    $title = 'Save the permissions of '.$certification->name.'?';
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" id="certificationPermissionsReview" testid="certificationPermissionsReview" save="Save permissions" method="put"
                  :back="route('admin.certifications.show', ['certificationId' => $certification->id])"
                  :action="route('admin.certifications.permissions.save', ['certificationId' => $certification->id])" :etag="$etag">
        <x-slot:line>Nothing is saved yet. Check the change, then save.</x-slot:line>
        <div data-testid="certificationPermissionsPreview">
            @if ($gained !== '')
                <p class="mb-1" data-testid="previewGained">{{ $holders }} and would gain: {{ $gained }}.</p>
                @if ($lost !== '')
                    <p data-testid="previewLost">… and would lose: {{ $lost }}.</p>
                @endif
            @elseif ($lost !== '')
                <p data-testid="previewLost">{{ $holders }} and would lose: {{ $lost }}.</p>
            @else
                <p data-testid="previewNoChange">{{ $holders }}. Nothing they can do changes.</p>
            @endif
        </div>
        <h3 class="h4">After saving</h3>
        <p data-testid="certificationPermissionsAfter">{{ PowerWords::certification($sent->levelsByArea(), $sent->apart, $sent->within, $meanings) }}</p>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ CertificationPermissionsForm::WITHIN }}Drawn" value="1">
        @foreach ($sent->levelsByArea() as $area => $level)
            <input type="hidden" name="levels[{{ $area }}]" value="{{ $level }}">
        @endforeach
        @foreach ($sent->apart as $permission)
            <input type="hidden" name="permissionsApart[]" value="{{ $permission }}">
        @endforeach
        <input type="hidden" name="{{ CertificationPermissionsForm::WITHIN }}" value="{{ $sent->within->value }}">
        <p class="form-hint mb-0">You may be asked to confirm it is you.</p>
    </x-modal-page>
</x-layouts.admin>
