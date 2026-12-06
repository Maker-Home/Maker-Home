{{--
    The head of a box that is drawn in the modal and on a page of its own: the box's title, its `h1` on a
    page of its own (`level`), with the id the box names as its title (`id`, written by the box as
    data-mh-modal-title-id and aria-labelledby), and under it what the slot gives, the line that says what
    the box is for (`.mh-modal__line`). <x-modal-page> draws its head with it, and so does a box that
    stays in the modal or holds no form (data-mh-modal-stays, a search to pick a person, a box that only
    reads), which writes its own `.mh-modal-page` section.
--}}
@props(['title', 'id', 'level' => 1])
<header class="mh-modal__header">
    <h{{ (int) $level }} class="mh-modal__title" id="{{ $id }}">{{ $title }}</h{{ (int) $level }}>
    {{ $slot }}
</header>
