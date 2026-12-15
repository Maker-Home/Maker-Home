{{--
    A class's section Instructor pay, as the session's page draws it (docs/design.md INS-3), where $pay is
    given (App\Http\Controllers\Admin\InstructorPay\InstructorPayGroup::ofEvent()): for a class whose
    attendance is submitted only where none was set then, to be set once. From the program first, then the
    fields (admin.instructorPay.fields), sent by its own call only where they changed, and drawn disabled with
    the kit's sentence for a person who may not set the pay. For a session of a run ($runRanges, the ranges its
    read answered) it is offered for This session alone: while another choice is chosen it says so, and its
    fields are off where the form was sent back with another range ($otherRange); which of the two stands
    follows the choice, drawn as $rangeNow (<x-fits>). $form is the form's name.
--}}
@use('App\ApiClient\SessionRange')
@use('App\Http\Controllers\Admin\InstructorPay\PayArrangementWords')
<div data-testid="eventEditPay">
    @if ($runRanges !== null)
        <x-fits as="fieldset" class="mb-3" :disabled="true" :when="'range:'.SessionRange::ThisAndFollowing->value.' '.SessionRange::AllSessions->value" :current="$rangeNow" data-testid="instructorPayForRange">
            <legend class="form-label">Instructor pay</legend>
            <p class="form-hint mt-0 mb-0">{{ PayArrangementWords::THIS_EVENT_ONLY }}</p>
        </x-fits>
    @endif
    @include('admin.instructorPay.fields', ['form' => $form, 'pay' => $pay, 'off' => $otherRange, 'shownWhen' => $runRanges !== null ? 'range:'.SessionRange::ThisSession->value : null, 'shownCurrent' => $rangeNow])
</div>
