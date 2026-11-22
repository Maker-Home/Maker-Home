{{--
    The form that lifts a closure (App\Http\Controllers\Admin\Closures\ShowLiftClosure, EVT-27): the
    reopening announcement's fields (admin.announcements.fields) with Ends alone of its moments, as $typed
    holds them, and each transport in $transports, or $transportsRefused. A refusal names the
    announcement's fields as `announcement.title`, and is marked on the field it names. It carries
    $idempotencyKey and the closure's version tag ($etag), which its confirm carries on to the press that
    lifts it. A form's own page (<x-modal-page>), which the closure's page opens in a modal.
--}}
@use('App\Http\Controllers\Admin\Closures\LiftClosure')
@use('App\Services\Admin\Closures\ClosurePages')
@use('App\Support\Admin\IdempotencyKeys')
@php($form = LiftClosure::FORM)
<x-layouts.admin title="Lift the closure" width="reading">
    <x-modal-page title="Lift the closure" id="liftClosure" testid="liftForm" save="Lift the closure"
                  :back="route('admin.closures.show', ['closureId' => $closureId])" :action="route('admin.closures.reviewReopening', ['closureId' => $closureId])"
                  :refusal="$faults->refusalFor($form)" :etag="$etag">
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @include('admin.announcements.fields', ['form' => $form, 'faultPrefix' => ClosurePages::ANNOUNCEMENT, 'typed' => $typed, 'period' => 'ends', 'endsAt' => $typed->endsAt,
            'website' => $typed->websiteVisibility, 'transports' => $transports, 'transportsRefused' => $transportsRefused])
    </x-modal-page>
</x-layouts.admin>
