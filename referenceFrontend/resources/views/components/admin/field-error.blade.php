{{--
    What the API said is wrong with one field, under the field, from the refusal the last action brought
    back. The field names it with aria-describedby="{{ id }}" and carries is-invalid while it is at fault.
--}}
@props(['field', 'id'])
@php($refused = session(\App\Services\Admin\AdminAnswers::REFUSAL))
@if ($refused instanceof \App\Support\Api\ShownRefusal && $refused->concerns($field))
    <div class="invalid-feedback d-block" id="{{ $id }}">{{ $refused->fields[$field] }}</div>
@endif
