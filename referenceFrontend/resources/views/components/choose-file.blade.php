{{--
    The file chooser of an Add on a card of attached records (`docs/reference/frontend.md`, A record's page: a thing that is
    a record of its own is added on its card; where there is nothing to fill in but the file, Add acts at
    once). It is a <template>, drawn beside the Add it serves, holding what the press sends: the session's
    token, the idempotency key ($key) and the file field ($field), a picture field where $picture is given
    (App\Enums\PictureField, public/assets/camera.js), which takes $accept. Its Add is a link to the form's
    own page that carries `data-mh-choose-file` naming this template's id, so with script off Add opens that
    page, and with script public/assets/chooseFile.js, which the page loads, opens the file chooser at once
    and sends the file chosen to $action as soon as it is chosen, in place, to the parts Add names. Nothing
    of it is a form on the card: the script makes the form when a file is chosen.
--}}
@props(['id', 'action', 'field', 'key', 'picture' => null, 'accept' => null])
@use('App\Support\Admin\IdempotencyKeys')
<template id="{{ $id }}" data-mh-action="{{ $action }}">
    @csrf
    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
    <input type="file" name="{{ $field }}"@if ($accept !== null) accept="{{ $accept }}"@endif @if ($picture instanceof \App\Enums\PictureField) data-mh-picture data-mh-picture-bytes="{{ $picture->mostBytes() }}" data-mh-picture-side="{{ $picture->longestSide() }}"{!! $picture->reencodes() ? ' data-mh-picture-reencode' : '' !!}@endif>
</template>
