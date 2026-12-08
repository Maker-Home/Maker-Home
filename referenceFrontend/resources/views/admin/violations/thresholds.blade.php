{{--
    The form of the two thresholds of points (App\Http\Controllers\Admin\Violations\ShowThresholds, VIO-1, OPS-9):
    $suspend and $end are the settings as read, each with its version tag, or null where $readRefused, the
    refusal of a read fit to show, stands in the form's place. Suspension at and Ending the membership at, each
    a whole number of points from 1 to 100, with the value each was drawn with kept beside it, so Save sends
    only what was typed otherwise. It is a form's own page (<x-modal-page>): the Thresholds card's Edit opens
    it in a modal, and it is a page of its own with script off. Save asks a reauthentication, as every setting
    does, and is drawn disabled where the person may not set settings (setSetting).
--}}
@use('App\Http\Controllers\Admin\Violations\SaveThresholds')
@use('App\Http\Controllers\Admin\Violations\ShowThresholds')
@use('App\Http\Controllers\Admin\Violations\ViolationThresholds')
@use('App\Support\Admin\RecordTags')
@php
    $form = SaveThresholds::FORM;
    $drawn = [
        ViolationThresholds::SUSPEND => $suspend === null ? '' : (string) (ViolationThresholds::points($suspend) ?? ''),
        ViolationThresholds::END => $end === null ? '' : (string) (ViolationThresholds::points($end) ?? ''),
    ];
@endphp
<x-layouts.admin :title="ShowThresholds::TITLE" width="reading">
    <x-modal-page operation="setSetting" :title="ShowThresholds::TITLE" id="violationThresholdsForm" testid="thresholdsForm" save="Save"
                  :back="route('admin.violationTypes.index')" :action="route('admin.violationTypes.thresholds.save')"
                  :refusal="$readRefused ?? $faults->refusalFor($form)" :save-disabled="$readRefused !== null ? 'The thresholds could not be read.' : null">
        <x-slot:line>A person whose points reach a threshold is put on the board's list, Violations to review. Ending is never below suspension.</x-slot:line>
        @if ($readRefused === null)
            @foreach ([ViolationThresholds::SUSPEND => $suspend, ViolationThresholds::END => $end] as $key => $setting)
                <x-record-tag :etag="RecordTags::forForm(request(), $form, $setting?->etag, $key)" :of="$key" />
                <input type="hidden" name="{{ SaveThresholds::DRAWN[$key] }}" value="{{ $drawn[$key] }}">
            @endforeach
            <x-field :form="$form" :faults="$faults" field="suspendAtPoints" label="Suspension at" type="number" width="short" :value="$drawn[ViolationThresholds::SUSPEND]" required min="1" max="100" step="1" hint="Points at which the board is asked to suspend the person." testid="suspendAtPoints">
                <x-slot:suffix><span class="input-group-text">points</span></x-slot:suffix>
            </x-field>
            <x-field :form="$form" :faults="$faults" field="endAtPoints" label="Ending the membership at" type="number" width="short" :value="$drawn[ViolationThresholds::END]" required min="1" max="100" step="1" hint="Points at which the board is asked to end the membership." testid="endAtPoints">
                <x-slot:suffix><span class="input-group-text">points</span></x-slot:suffix>
            </x-field>
        @endif
    </x-modal-page>
</x-layouts.admin>
