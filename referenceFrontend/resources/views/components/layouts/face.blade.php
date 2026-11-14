{{--
    The layout of a page every face shares (the pages that answer the dialog that confirms it is you): the admin layout, the portal's or
    the public one, chosen by the path of the form or page the page serves (App\Support\Admin\Face), so a
    member with no role is never shown the admin menu (POR-16). Where it serves none, the public layout.
    `width` is the page's word for its width (App\Enums\PageWidth), passed on to the layout.
--}}
@props(['title', 'face', 'scripts' => null, 'width' => 'full'])
@if ($face === \App\Support\Admin\Face::Admin)
    <x-layouts.admin :title="$title" :scripts="$scripts" :width="$width">{{ $slot }}</x-layouts.admin>
@elseif ($face === \App\Support\Admin\Face::Portal)
    <x-layouts.portal :title="$title" :scripts="$scripts" :width="$width">{{ $slot }}</x-layouts.portal>
@else
    <x-layouts.public :title="$title" :scripts="$scripts" :width="$width">{{ $slot }}</x-layouts.public>
@endif
