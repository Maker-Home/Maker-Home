{{--
    Review a violation that counts, a form's own page: the board's decision in its words, such as "Warned, no
    further act" or "Spoke with the person" (VIO-5). $violation is the violation as read, or null where $none
    says nothing of the person's counts, when the form has no field; $day the day it happened; $carried the page
    it was opened from, which the form carries and $back leads to. It goes with the violation's version tag; the
    violation's page and the Tally of the person's Violations tab open it in a modal, and it is a page of its
    own with script off. Review is drawn disabled where the person may not review violations.
--}}
@use('App\Http\Controllers\Admin\Violations\ReviewViolation')
@php($none ??= null)
<x-layouts.admin :title="ReviewViolation::TITLE" width="reading">
    <x-modal-page operation="reviewViolation" :title="ReviewViolation::TITLE" id="reviewViolation" testid="reviewViolationForm" save="Review"
                  :back="$back" :action="$violation === null ? null : route('admin.violations.reviewed', ['violationId' => $violation->id, ...$carried])"
                  :refusal="$none ?? $faults->refusalFor(ReviewViolation::FORM)" :save-disabled="$violation === null ? 'Nothing counts now.' : null"
                  :etag="$violation === null ? null : \App\Support\Admin\RecordTags::forForm(request(), ReviewViolation::FORM, $violation->etag)">
        @if ($violation !== null)
            <x-slot:line>On {{ $violation->violationType->name }}, {{ $day }}. A review on the newest violation that counts takes the person off the board's list, Violations to review.</x-slot:line>
            @foreach ($carried as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
            <x-field :form="ReviewViolation::FORM" :faults="$faults" field="words" label="Decision" type="textarea" required maxlength="2000" hint="Such as Warned, no further act. The person is not shown it." testid="reviewWords" />
        @endif
    </x-modal-page>
</x-layouts.admin>
