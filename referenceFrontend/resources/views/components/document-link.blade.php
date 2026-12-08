{{--
    A document as a list or another record links it (docs/design.md CNT-7), the one way every page draws a
    document's link for a reader. `title` is the document's title. A document whose version is given as a
    PDF, `pdf` the frontend's address of that file (App\Support\Portal\VersionPdf::ofCurrent()), links
    straight to the file, downloaded, with its type, "PDF" (<x-download-link>), so the reader never opens a
    page that has no text. A document that is a link,
    `address`, is drawn by <x-external-link>. Any other is drawn as its slot, the link to the document's own
    page, or as its title where the slot is empty. `testid` names the link for the tests.

        <x-document-link :title="$document->title" :address="$document->linkAddress" :pdf="VersionPdf::ofCurrent($document)" testid="pageLink"><a href="...">{{ $document->title }}</a></x-document-link>
--}}
@props(['title', 'address' => null, 'pdf' => null, 'testid' => null])
@if ($pdf !== null)
<x-download-link :href="$pdf" type="PDF" :testid="$testid">{{ $title }}</x-download-link>@else<x-external-link :title="$title" :address="$address" :testid="$testid">{{ $slot }}</x-external-link>@endif
