{{--
    A document's or a link's description under its title, in the kit's muted small text (CNT-7, EVT-11),
    wherever a list draws one: the member's lists of documents and links (portal.documents.carried), a link of
    a session's or a program's rows (sessions.linkRow), and the admin's lists of documents. `description` is
    empty for none, and then nothing is drawn; `testid` names the line.

        <x-feature::documents.description :description="$document->description" testid="carriedDescription" />
--}}
@props(['description', 'testid'])
@if ($description !== '')
    <div class="text-secondary small" data-testid="{{ $testid }}">{{ $description }}</div>
@endif
