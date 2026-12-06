{{--
    The form that marks a listing posted by hand (App\Http\Controllers\Admin\Events\Listings\ShowMarkListing,
    EVT-38), a form's own page (<x-modal-page>) opened in the modal over the event's page: its title is
    $title, the press that opened it; its one field, "Address of the listing", optional; and Save. $event
    is the event as readEvent answered it and $listing the listing, whose place the line names and whose due the
    form carries, for the words of what was done. The form carries the event's version tag
    (App\Support\Admin\RecordTags), a listing being a part of its event. A refusal is drawn at the top in the server's words, and
    at the field where it names it, with what was typed kept.
--}}
@use('App\Http\Controllers\Admin\Events\Listings\MarkListing')
@use('App\Support\Admin\Events\ListingWords')
@php
    $form = MarkListing::FORM;
    $at = ['eventId' => $event->id, 'publisherId' => $listing->publisher->id];
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page operation="markEventListingPosted" :title="$title" id="markListing" testid="markListingForm" save="Save" method="put"
                  :back="route('admin.events.show', ['eventId' => $event->id, ...\App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request())])" :action="route('admin.events.listings.markPosted', [...$at, ...\App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request())])"
                  :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $event->etag)">
        <x-slot:line>{{ $event->title }}, at {{ $listing->publisher->name }}</x-slot:line>
        <input type="hidden" name="{{ MarkListing::DUE }}" value="{{ $listing->due instanceof \BackedEnum ? $listing->due->value : (string) $listing->due }}">
        <x-field :form="$form" :faults="$faults" field="address" :label="ListingWords::ADDRESS" type="url" width="long" :value="$listing->address ?? ''" />
    </x-modal-page>
</x-layouts.admin>
