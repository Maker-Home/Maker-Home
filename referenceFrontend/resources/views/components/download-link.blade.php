{{--
    A link that downloads a file, the kit's one way of drawing one: the link, with the `download` attribute
    and the kit's download icon before its words (the slot), then the file's type, `type`, as "PDF", where
    one is given. `href` is the frontend's address of the file and `testid` names the link for the tests.

        <x-download-link :href="$address" type="PDF" testid="pageLink">{{ $document->title }}</x-download-link>
--}}
@props(['href', 'type' => null, 'testid' => null])
<a href="{{ $href }}"@if ($testid !== null) data-testid="{{ $testid }}"@endif download><x-icon name="download" /> {{ $slot }}</a>@if ($type !== null) <span class="text-secondary small" data-testid="downloadType">{{ $type }}</span>@endif
