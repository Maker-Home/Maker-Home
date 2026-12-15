{{--
    The form that marks a listing posted by hand (App\Http\Controllers\Admin\Sessions\Listings\ShowMarkListing,
    EVT-38), a form's own page (<x-modal-page>) opened in the modal over the session's page: its title is
    $title, the press that opened it; its one field, "Address of the listing", optional; and Save. $session
    is the session as readSession answered it and $listing the listing, whose place the line names and whose due the
    form carries, for the words of what was done. The form carries the session's version tag
    (App\Support\Admin\RecordTags), a listing being a part of its session. A refusal is drawn at the top in the server's words, and
    at the field where it names it, with what was typed kept.
--}}
@use('App\Http\Controllers\Admin\Sessions\Listings\MarkListing')
@use('App\Support\Admin\Sessions\ListingWords')
@php
    $form = MarkListing::FORM;
    $at = ['sessionId' => $session->id, 'publisherId' => $listing->publisher->id];
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page operation="markSessionListingPosted" :title="$title" id="markListing" testid="markListingForm" save="Save" method="put"
                  :back="route('admin.sessions.show', ['sessionId' => $session->id, ...\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request())])" :action="route('admin.sessions.listings.markPosted', [...$at, ...\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request())])"
                  :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $session->etag)">
        <x-slot:line>{{ $session->title }}, at {{ $listing->publisher->name }}</x-slot:line>
        <input type="hidden" name="{{ MarkListing::DUE }}" value="{{ $listing->due instanceof \BackedEnum ? $listing->due->value : (string) $listing->due }}">
        <x-field :form="$form" :faults="$faults" field="url" :label="ListingWords::URL" type="url" width="long" :value="$listing->url ?? ''" />
    </x-modal-page>
</x-layouts.admin>
