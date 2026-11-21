{{--
    The form that takes a tool or an area out of service (App\Http\Controllers\Admin\Places\ShowMarkPlace,
    ACC-12, R598): the reason, one line that a reader there shows to whoever scans, starting from the reason
    it has where it is out of service already. It carries the place's version tag as it was read
    (App\Support\Admin\RecordTags). It is a form's own page (<x-modal-page>): the list and its
    page open it in a modal, and it is a page of its own with script off.
--}}
@use('App\Http\Controllers\Admin\Places\MarkPlace')
@use('App\Support\Admin\PlaceWords')
@php($routes = PlaceWords::routes($place->type))
<x-layouts.admin title="Take out of service" width="reading">
    <x-modal-page :title="'Take '.$place->name.' out of service'" id="outOfService" testid="outOfServiceForm" save="Take it out of service" method="put"
                  :back="route($routes.'show', ['placeId' => $place->id])" :action="route($routes.'mark', ['placeId' => $place->id])"
                  :refusal="$faults->refusalFor(MarkPlace::FORM)" :etag="\App\Support\Admin\RecordTags::forForm(request(), MarkPlace::FORM, $place->etag)">
        <x-slot:line>Every scan here is refused until it is returned to service. A reader here shows the reason.</x-slot:line>
        @include('admin.shared.field', ['form' => MarkPlace::FORM, 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason', 'required' => true, 'autocomplete' => 'off', 'value' => $place->outOfServiceReason, 'hint' => 'One short line, such as Blade being replaced.'])
    </x-modal-page>
</x-layouts.admin>
