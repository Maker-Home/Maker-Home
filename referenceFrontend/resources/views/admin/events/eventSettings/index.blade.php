{{--
    The Event settings page (App\Http\Controllers\Admin\Events\EventSettings\ShowEventSettings, ADM-21, EVT-7,
    EVT-47): $settings the four settings of the terms as readSetting answered them, by the form's field
    (App\Http\Controllers\Admin\Events\EventTermsDefaults::SETTINGS), $values each one's whole number, null
    where it holds none, $reviews the setting whether a course's classes ask their attendees for a review
    (EventTermsDefaults::REVIEWS), and $maySet whether the person may change settings (setSetting).

    Its first card, Registration and cancellation, is the table the forms of a course, a class and an event draw
    (<x-field-table>), headed Before the class starts and Until: Registration closes, Switch pricing level and
    Cancel for a full refund, each a time before the start (<x-time-before>), and Cancellation fee after
    deadline, a percent. Each is required but Switch pricing level, drawn empty with "Not allowed" while its
    setting holds -1 (EventTermsDefaults::NO_CHANGE), which empty saves. The form carries each setting's tag as this read gave it and each value as drawn, so its
    Save (App\Http\Controllers\Admin\Events\EventSettings\SaveEventTerms) sends only the settings typed
    otherwise, and redraws this card (#eventTerms). A save refused is drawn above the card's table in the
    server's words, with what was typed kept, and after a later setting was refused where an
    earlier one saved, the line that says so.

    Its second card, Reviews, holds the switch Ask attendees for a review, after a hidden `0`, with the
    setting's tag and the value it was drawn with, and a Save of its own
    (App\Http\Controllers\Admin\Events\EventSettings\SaveEventReviews) that sends it where it was switched
    otherwise and redraws this card (#eventReviews), a refusal drawn above it in the server's words.

    Without the permission to change settings every field and Save is drawn disabled, the fields with the
    kit's sentence and Save with the words of the settings' pages.
--}}
@use('App\Http\Controllers\Admin\Events\EventSettings\SaveEventReviews')
@use('App\Http\Controllers\Admin\Events\EventSettings\SaveEventTerms')
@use('App\Http\Controllers\Admin\Events\EventSettings\ShowEventSettings')
@use('App\Http\Controllers\Admin\Events\EventTermsDefaults')
@use('App\Support\Admin\Events\TermsForm')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Admin\SeveralCallSave')
@php
    $form = SaveEventTerms::FORM;
    $denied = ShowEventSettings::NO_PERMISSION;
    $othersSaved = SeveralCallSave::othersSaved(app(\App\Services\Admin\AdminFeedback::class));
    $fee = $values[TermsForm::FEE];
    $reviewsForm = SaveEventReviews::FORM;
    $reviewsAsked = $reviews->value === true;
    $change = $values[TermsForm::CHANGE] !== null && $values[TermsForm::CHANGE] > EventTermsDefaults::NO_CHANGE ? $values[TermsForm::CHANGE] : null;
@endphp
<x-layouts.admin :title="ShowEventSettings::TITLE">
    <x-page-header :title="ShowEventSettings::TITLE">
        What every course and event follows unless its own page sets otherwise.
    </x-page-header>
    <x-card title="Registration and cancellation" id="eventTermsTitle" part="eventTerms" testid="eventTerms">
        @if ($othersSaved !== null)
            <x-alert tone="info" data-testid="othersSaved">{{ $othersSaved }}</x-alert>
        @endif
        @if ($faults->refusalFor($form) !== null)
            <x-refusal :refusal="$faults->refusalFor($form)" />
        @endif
        <form method="post" action="{{ route('admin.eventSettings.terms') }}" data-mh-target="{{ \App\Http\Controllers\Admin\Events\EventSettings\ShowEventSettings::TERMS }}">
            @csrf
            @foreach (EventTermsDefaults::SETTINGS as $field => $key)
                <x-record-tag :etag="RecordTags::forForm(request(), $form, $settings[$field]->etag, $key)" :of="$key" />
                <input type="hidden" name="{{ SaveEventTerms::DRAWN }}[{{ $field }}]" value="{{ $values[$field] === null ? '' : (string) $values[$field] }}">
            @endforeach
            <x-field-table label="Registration and cancellation" hide-label :headings="['Before the class starts', 'Until']"
                           :no-permission="! $maySet" testid="eventTermsFields">
                <x-field-table.row label="Registration closes" testid="eventTermsClosesRow">
                    <x-time-before :form="$form" :faults="$faults" :field="TermsForm::CLOSES" label="Registration closes" :hours="$values[TermsForm::CLOSES]" after="before" hide-label testid="eventTermsCloses" />
                </x-field-table.row>
                <x-field-table.row label="Switch pricing level" testid="eventTermsChangeRow">
                    <x-time-before :form="$form" :faults="$faults" :field="TermsForm::CHANGE" label="Switch pricing level" :hours="$change" placeholder="—" :hint="$change === null ? 'Not allowed' : null" after="before" hide-label testid="eventTermsChange" />
                </x-field-table.row>
                <x-field-table.row label="Cancel for a full refund" testid="eventTermsCancelRow">
                    <x-time-before :form="$form" :faults="$faults" :field="TermsForm::CANCEL" label="Cancel for a full refund" :hours="$values[TermsForm::CANCEL]" after="before" hide-label testid="eventTermsCancel" />
                </x-field-table.row>
                <x-field-table.row label="Cancellation fee after deadline" testid="eventTermsFeeRow">
                    <x-field :form="$form" :faults="$faults" :field="TermsForm::FEE" label="Cancellation fee after deadline" type="number" width="short" min="0" max="100"
                             :value="$fee === null ? '' : (string) $fee" hide-label testid="eventTermsFee">
                        <x-slot:suffix><span class="input-group-text">%</span></x-slot:suffix>
                    </x-field>
                </x-field-table.row>
            </x-field-table>
            <x-permitted-action operation="setSetting" label="Save" testid="saveEventTerms" :words="$denied">
                <x-button variant="primary" testid="saveEventTerms">Save</x-button>
            </x-permitted-action>
        </form>
    </x-card>
    <x-card title="Reviews" id="eventReviewsTitle" part="eventReviews" testid="eventReviews">
        @if ($faults->refusalFor($reviewsForm) !== null)
            <x-refusal :refusal="$faults->refusalFor($reviewsForm)" />
        @endif
        <form method="post" action="{{ route('admin.eventSettings.reviews') }}" data-mh-target="{{ \App\Http\Controllers\Admin\Events\EventSettings\ShowEventSettings::REVIEWS }}">
            @csrf
            <x-record-tag :etag="RecordTags::forForm(request(), $reviewsForm, $reviews->etag)" />
            <input type="hidden" name="{{ SaveEventReviews::DRAWN }}" value="{{ $reviewsAsked ? '1' : '0' }}">
            <input type="hidden" name="{{ SaveEventReviews::ASKED }}" value="0">
            <x-field :form="$reviewsForm" :faults="$faults" :field="SaveEventReviews::ASKED" label="Ask attendees for a review" type="switch" value="1" :checked="$reviewsAsked"
                     hint="When attendance is handed in, each person checked in is asked for a review by their chosen channels." :no-permission="! $maySet" testid="eventReviewsAsked" />
            <x-permitted-action operation="setSetting" label="Save" testid="saveEventReviews" :words="$denied">
                <x-button variant="primary" testid="saveEventReviews">Save</x-button>
            </x-permitted-action>
        </form>
    </x-card>
</x-layouts.admin>
