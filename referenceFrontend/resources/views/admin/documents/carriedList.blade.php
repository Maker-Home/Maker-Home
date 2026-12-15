{{--
    The documents a program or a certification carries, in the card Documents of its page (CNT-7):
    $documents as the record's read gives them, in their order, each title a link to the document's admin
    page, where it is managed, with "Must be signed" beside one that must be, "Link" beside one that is a link
    and, beside one given as a PDF, PDF, which downloads its file (<x-download-link>); where it carries none, $empty, the page's sentence
    of what the card is for. A document's description, where it has one, is drawn under its title (CNT-7).
--}}
@if ($documents === [])
    <p class="text-secondary mb-0" data-testid="noDocuments">{{ $empty }}</p>
@else
    <ol class="mb-0" data-testid="documentList">
        @foreach ($documents as $carried)
            <li data-testid="carriedDocument">
                <a href="{{ route('admin.documents.show', ['documentId' => $carried->id]) }}">{{ $carried->title }}</a>
                @if ($carried->linkUrl !== null)
                    <span class="badge bg-secondary-lt ms-1" data-testid="carriedIsLink">Link</span>
                @endif
                @if (\App\Support\Portal\VersionPdf::ofCurrent($carried) !== null)
                    <x-download-link :href="\App\Support\Portal\VersionPdf::ofCurrent($carried)" testid="carriedDownload">PDF<span class="visually-hidden"> of {{ $carried->title }}</span></x-download-link>
                @endif
                @if ($carried->mustBeSigned)
                    <x-status tone="warning" class="ms-1" data-testid="mustBeSigned">Must be signed</x-status>
                @endif
                <x-feature::documents.description :description="$carried->description" testid="carriedDescription" />
            </li>
        @endforeach
    </ol>
@endif
