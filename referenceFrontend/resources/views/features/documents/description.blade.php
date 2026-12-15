{{--
    A document's or a link's description beside its title, in the kit's muted small text (CNT-7, EVT-11),
    wherever a list draws one: it follows the title on its line, and where it does not fit it wraps on under
    the title, as running text does. It is drawn: the member's lists of documents and links (portal.documents.carried), a link of
    a session's or a program's rows (sessions.linkRow), and the admin's lists of documents. `description` is
    empty for none, and then nothing is drawn; `testid` names the line.

        <x-feature::documents.description :description="$document->description" testid="carriedDescription" />
--}}
@props(['description', 'testid'])
@if ($description !== '')
    <span class="text-secondary small ms-2" data-testid="{{ $testid }}">{{ $description }}</span>
@endif
