{{--
    The version a form was drawn from (App\Support\Admin\RecordTags, API-26): the hidden field that carries
    the `etag` of the record the form changes, as the view read it, which the controller sends back in
    If-Match. `etag` is the tag App\Support\Admin\RecordTags::forForm() gave for the form; empty for a
    record the person was given no tag of. <x-modal-page> and <x-confirm-action> draw it beside the forgery
    token where they are given an `etag`; any other form that changes a record draws it itself. A form that
    saves several records draws one for each, given `of`, the record's id. `form` names the form it belongs
    to where it stands outside it, as a tag drawn with the rows a search answered.
--}}
@props(['etag', 'of' => null, 'form' => null])
<input type="hidden" name="{{ \App\Support\Admin\RecordTags::FIELD }}{{ $of === null ? '' : '['.$of.']' }}" value="{{ $etag ?? '' }}"@if ($form !== null) form="{{ $form }}"@endif>
