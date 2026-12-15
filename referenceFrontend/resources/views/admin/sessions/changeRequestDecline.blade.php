{{--
    The form that declines an instructor's request (App\Http\Controllers\Admin\Sessions\ShowDeclineChangeRequest,
    EVT-11), a form's own page (<x-modal-page>): Reason, which the instructor is told, and Decline. A
    refusal is drawn at the top in the server's words and at the reason where it names it, with what was
    typed kept. $idempotencyKey is the key the form sends. Its way back and its sending keep the address the
    request's page was opened from, so the page it comes back to still steps.
--}}
@use('App\Http\Controllers\Admin\Sessions\DeclineChangeRequest')
@use('App\Http\Controllers\Admin\Sessions\ShowDeclineChangeRequest')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = DeclineChangeRequest::FORM;
    $at = ['sessionId' => $asked->session->id, 'sessionChangeRequestId' => $asked->id, ...\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request())];
@endphp
<x-layouts.admin :title="ShowDeclineChangeRequest::TITLE" width="reading">
    <x-modal-page operation="declineSessionChangeRequest" :title="ShowDeclineChangeRequest::TITLE" id="declineChangeRequest" testid="declineForm" save="Decline"
                  :back="route('admin.sessions.changeRequests.show', $at)" :action="route('admin.sessions.changeRequests.decline.send', $at)"
                  :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $asked->etag)">
        <x-slot:line>{{ $asked->session->name }}</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <x-field :form="$form" :faults="$faults" field="reason" label="Reason" type="textarea" required />
    </x-modal-page>
</x-layouts.admin>
