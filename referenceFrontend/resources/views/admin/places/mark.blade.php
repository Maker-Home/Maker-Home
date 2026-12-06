{{--
    The form that stops access at a tool or an area, the mark the design calls out of service (App\Http\Controllers\Admin\Places\ShowMarkPlace,
    ACC-12, R598): the reason, one line that a reader there shows to whoever scans, starting from the reason
    it has where it is out of service already. It carries the place's version tag as it was read
    (App\Support\Admin\RecordTags). It is a form's own page (<x-modal-page>): the list and its
    page open it in a modal, and it is a page of its own with script off.
--}}
@use('App\Http\Controllers\Admin\Places\MarkPlace')
@use('App\Support\Admin\PlaceWords')
@php($routes = PlaceWords::routes($place->type))
<x-layouts.admin title="Stop access" width="reading">
    <x-modal-page :operation="\App\Services\Admin\Places::operation('takeOutOfService', $place->type)" :title="'Stop access at '.$place->name" id="outOfService" testid="outOfServiceForm" save="Stop access" method="put"
                  :back="route($routes.'show', ['placeId' => $place->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])" :action="route($routes.'mark', ['placeId' => $place->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])"
                  :refusal="$faults->refusalFor(MarkPlace::FORM)" :etag="\App\Support\Admin\RecordTags::forForm(request(), MarkPlace::FORM, $place->etag)">
        <x-slot:line>Every scan here is refused until access is allowed again. A reader here shows the reason.</x-slot:line>
        <x-field :form="MarkPlace::FORM" :faults="$faults" field="reason" label="Reason" :value="$place->outOfServiceReason" required hint="One short line, such as Blade being replaced." autocomplete="off" />
    </x-modal-page>
</x-layouts.admin>
