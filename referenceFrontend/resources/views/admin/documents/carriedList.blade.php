{{--
    The documents a course or a certification carries, in the card Documents of its page (CNT-7):
    $documents as the record's read gives them, in their order, each title a link to the document's admin
    page, with "Must be signed" beside one that must be; "No document." where it carries none.
--}}
@if ($documents === [])
    <p class="text-secondary mb-0" data-testid="noDocuments">No document.</p>
@else
    <ol class="mb-0" data-testid="documentList">
        @foreach ($documents as $carried)
            <li data-testid="carriedDocument">
                <a href="{{ route('admin.documents.show', ['documentId' => $carried->id]) }}">{{ $carried->title }}</a>
                @if ($carried->signing)
                    <span class="badge bg-warning-lt ms-1" data-testid="mustBeSigned">Must be signed</span>
                @endif
            </li>
        @endforeach
    </ol>
@endif
