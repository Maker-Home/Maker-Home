{{--
    The form that declines an instructor's request (App\Http\Controllers\Admin\Events\ShowDeclineChangeRequest,
    EVT-11), a form's own page (<x-modal-page>): Reason, which the instructor is told, and Decline. A
    refusal is drawn at the top in the server's words and at the reason where it names it, with what was
    typed kept. $idempotencyKey is the key the form sends.
--}}
@use('App\Http\Controllers\Admin\Events\DeclineChangeRequest')
@use('App\Http\Controllers\Admin\Events\ShowDeclineChangeRequest')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = DeclineChangeRequest::FORM;
    $at = ['eventId' => $asked->event->id, 'eventChangeRequestId' => $asked->id];
@endphp
<x-layouts.admin :title="ShowDeclineChangeRequest::TITLE" width="reading">
    <x-modal-page :title="ShowDeclineChangeRequest::TITLE" id="declineChangeRequest" testid="declineForm" save="Decline"
                  :back="route('admin.events.changeRequests.show', $at)" :action="route('admin.events.changeRequests.decline.send', $at)"
                  :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $asked->etag)">
        <x-slot:line>{{ $asked->event->title }}</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @include('admin.shared.field', ['form' => $form, 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason', 'type' => 'textarea', 'required' => true])
    </x-modal-page>
</x-layouts.admin>
