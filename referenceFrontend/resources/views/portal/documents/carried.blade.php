{{--
    The documents a program or a certification carries, as another record presents them to the reader
    (docs/design.md CNT-7): a class's page, a registration, a holding of a certification, and the
    instructor's card and the admin's attendance page. Each is a link to the document's own page in the
    portal (portal.documents.show) by its title, a document that is a link is drawn as one: its title opens
    its address in a new tab, with the host beside it, and one given as a PDF links straight to its file,
    downloaded (<x-document-link>). Every document is one the server gave this reader, in its
    order: the page draws what it is given and guesses nothing. Nothing is drawn where there is none.

    Given $documents, the list of App\ApiClient\DocumentSummary; $testid, what names the list for the
    tests; and $layout: `list` (the default), one line for each, under the heading $heading where one is
    given, with a link "Sign it before the class" beside each the server names as still this reader's to
    sign ($toSign, App\Services\Sessions\SessionDocumentsToSign, by document id, with the page that signs it), or
    "Sign it" where the class has started ($started), and nothing beside one they have signed or one the
    server names nothing of; on a session's panel ($inPanel) the link opens in the modal and redraws the
    member's side and the documents (ShowSession::SIGNED), and elsewhere it is a link to the page;
    `lines`, one small line for each, with no heading, as under a certification; or `inline`, one line of
    text, "Documents: {title}, {title}", for a page's head to place. A heading of "Documents", and the inline
    line's first word, say what the list holds: Documents, Links, or Documents and links.

    $links, where the place is a class's, are the links the class lists of its own (App\ApiClient\SessionLink,
    EVT-11), as the server gave them to this reader: each drawn after the program's documents, in the same
    list and the same way, by its title opening its address in a new tab with the host beside it
    (<x-external-link>), each named `{$testid}ClassLink`. Null or empty where the server gave none, as to a
    reader not registered, and then nothing of them is drawn: a class with neither draws nothing at all.

    $programLinks, where the place is a class's, are the links its program lists of its own
    (App\ApiClient\ProgramLink, EVT-11), given to whoever is given the class's links: each drawn after the
    program's documents and before the class's own links, the same way, each named `{$testid}ProgramLink`.
    Null or empty where the server gave none.

    In `list` and `lines`, a document's or a link's description, where it has one, is drawn under its title in
    the kit's muted small text, named `{$testid}Description` (CNT-7, EVT-11); the `inline` line draws titles alone.

    The Documents and links page (portal.documents.index) draws each area's items through it, its documents with
    $links holding the program's and the sessions' links of that area together, by title.
--}}
@use('App\Support\Portal\VersionPdf')
@php
    $layout ??= 'list';
    $heading ??= null;
    $toSign ??= [];
    $started ??= false;
    $inPanel ??= false;
    $signs = [];
    foreach ($toSign as $sign) {
        $signs[$sign['documentId']] ??= $sign['href'];
    }
    $documents ??= [];
    $links ??= [];
    $programLinks ??= [];
    $anyLinks = $programLinks !== [] || $links !== [];
    $words = $documents === [] ? 'Links' : ($anyLinks ? 'Documents and links' : 'Documents');
    if ($heading === 'Documents') {
        $heading = $words;
    }
@endphp
@if ($documents !== [] || $programLinks !== [] || $links !== [])
    @if ($layout === 'inline')
        <span data-testid="{{ $testid }}">{{ $words }}: @foreach ([...$documents, ...$programLinks, ...$links] as $item)@php($programLink = $item instanceof \App\ApiClient\ProgramLink)@php($classLink = $programLink || $item instanceof \App\ApiClient\SessionLink)@if (! $loop->first), @endif<x-document-link :title="$item->title" :address="$classLink ? $item->url : $item->linkUrl" :pdf="$classLink ? null : VersionPdf::ofCurrent($item)" :testid="$testid.($programLink ? 'ProgramLink' : ($classLink ? 'ClassLink' : 'Link'))">@unless ($classLink)<a href="{{ route('portal.documents.show', ['documentId' => $item->id]) }}" data-testid="{{ $testid }}Link">{{ $item->title }}</a>@endunless</x-document-link>@endforeach</span>
    @elseif ($layout === 'lines')
        <div data-testid="{{ $testid }}">
            @foreach ($documents as $document)
                <div class="small"><x-document-link :title="$document->title" :address="$document->linkUrl" :pdf="VersionPdf::ofCurrent($document)" :testid="$testid.'Link'"><a href="{{ route('portal.documents.show', ['documentId' => $document->id]) }}" data-testid="{{ $testid }}Link">{{ $document->title }}</a></x-document-link></div>
                <x-feature::documents.description :description="$document->description" :testid="$testid.'Description'" />
            @endforeach
            @foreach ($programLinks as $link)
                <div class="small"><x-external-link :title="$link->title" :address="$link->url" :testid="$testid.'ProgramLink'" /></div>
                <x-feature::documents.description :description="$link->description" :testid="$testid.'Description'" />
            @endforeach
            @foreach ($links as $link)
                <div class="small"><x-external-link :title="$link->title" :address="$link->url" :testid="$testid.'ClassLink'" /></div>
                <x-feature::documents.description :description="$link->description" :testid="$testid.'Description'" />
            @endforeach
        </div>
    @else
        <div class="mb-3" data-testid="{{ $testid }}">
            @if ($heading !== null)
                <p class="fw-medium mb-1">{{ $heading }}</p>
            @endif
            <ul class="list-unstyled mb-0">
                @foreach ($documents as $document)
                    <li data-testid="{{ $testid }}Item">
                        <x-document-link :title="$document->title" :address="$document->linkUrl" :pdf="VersionPdf::ofCurrent($document)" :testid="$testid.'Link'"><a href="{{ route('portal.documents.show', ['documentId' => $document->id]) }}" data-testid="{{ $testid }}Link">{{ $document->title }}</a></x-document-link>
                        @if (isset($signs[$document->id]))
                            <span class="text-secondary">·</span>
                            @if ($inPanel)
                                <a href="{{ $signs[$document->id] }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Public\Sessions\ShowSession::SIGNED }}" data-testid="{{ $testid }}Sign">{{ $started ? 'Sign it' : 'Sign it before the class' }}<span class="visually-hidden"> {{ $document->title }}</span></a>
                            @else
                                <a href="{{ $signs[$document->id] }}" data-testid="{{ $testid }}Sign">{{ $started ? 'Sign it' : 'Sign it before the class' }}<span class="visually-hidden"> {{ $document->title }}</span></a>
                            @endif
                        @endif
                        <x-feature::documents.description :description="$document->description" :testid="$testid.'Description'" />
                    </li>
                @endforeach
                @foreach ($programLinks as $link)
                    <li data-testid="{{ $testid }}Item"><x-external-link :title="$link->title" :address="$link->url" :testid="$testid.'ProgramLink'" /><x-feature::documents.description :description="$link->description" :testid="$testid.'Description'" /></li>
                @endforeach
                @foreach ($links as $link)
                    <li data-testid="{{ $testid }}Item"><x-external-link :title="$link->title" :address="$link->url" :testid="$testid.'ClassLink'" /><x-feature::documents.description :description="$link->description" :testid="$testid.'Description'" /></li>
                @endforeach
            </ul>
        </div>
    @endif
@endif
