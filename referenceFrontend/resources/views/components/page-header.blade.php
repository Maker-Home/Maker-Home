{{--
    The head of a page: the way back (where there is one), the title, a line under it (the slot), and the
    page's own actions on the right, which lead, ahead of anything below. On a phone the actions wrap
    under the title. `titleId` gives the title an id, for a part that is named by it. `part` makes the head
    a part of its page that is redrawn in place (public/assets/parts.js): the head is drawn with that id
    and marked data-mh-part, as a page of a strip of tabs whose header differs between its tabs draws it
    as tabHead (<x-tabs>). `visuallyHidden` draws the title alone, heard by a screen reader and not seen,
    for a page whose first sight is its own content and that shows no head: the member's home, whose
    calendar leads, and the hardware's page that says it has nothing to show. Its attributes are then the
    title's.

        <x-page-header title="Home" visually-hidden data-testid="pageTitle" />
--}}
@props(['title', 'back' => null, 'backLabel' => 'Back', 'actions' => null, 'titleId' => null, 'part' => null, 'visuallyHidden' => false])
@if ($visuallyHidden)
<h1 {{ $attributes->class(['visually-hidden']) }}@if ($titleId !== null) id="{{ $titleId }}"@endif>{{ $title }}</h1>
@else
<div {{ $attributes->class(['mh-page-header']) }}@if ($part !== null) id="{{ $part }}" data-mh-part @endif>
    <div class="mh-page-header__text">
        @if ($back !== null)
            <a class="mh-page-header__back" href="{{ $back }}"><x-icon name="chevron-left" />{{ $backLabel }}</a>
        @endif
        <h1 class="page-title"@if ($titleId !== null) id="{{ $titleId }}"@endif>{{ $title }}</h1>
        @if (trim((string) $slot) !== '')
            <p class="mh-page-header__line">{{ $slot }}</p>
        @endif
    </div>
    @if ($actions !== null && trim((string) $actions) !== '')
        <div class="mh-page-header__actions">{{ $actions }}</div>
    @endif
</div>
@endif
