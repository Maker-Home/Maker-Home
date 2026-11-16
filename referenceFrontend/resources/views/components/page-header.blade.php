{{--
    The head of a page: the way back (where there is one), the title, a line under it (the slot), and the
    page's own actions on the right, which lead, ahead of anything below. On a phone the actions wrap
    under the title. `titleId` gives the title an id, for a part that is named by it.
--}}
@props(['title', 'back' => null, 'backLabel' => 'Back', 'actions' => null, 'titleId' => null])
<div {{ $attributes->class(['mh-page-header']) }}>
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
