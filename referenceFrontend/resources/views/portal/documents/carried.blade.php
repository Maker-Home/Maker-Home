{{--
    The documents a course or a certification carries, as another record presents them to the reader
    (docs/design.md CNT-7): a class's page, a registration, a holding of a certification, and the
    instructor's card and the admin's attendance page. Each is a link to the document's own page in the
    portal (portal.documents.show) by its title, and a document that is a link is drawn as one
    (<x-external-link>): its title opens its address in a new tab, with the host beside it. Every document is one the server gave this reader, in its
    order: the page draws what it is given and guesses nothing. Nothing is drawn where there is none.

    Given $documents, the list of App\ApiClient\DocumentSummary; $testid, what names the list for the
    tests; and $layout: `list` (the default), one line for each, under the heading $heading where one is
    given, with a link "Sign it before the class" beside each the server names as still this reader's to
    sign ($toSign, App\Services\Events\EventToSign, by document id, with the page that signs it), or
    "Sign it" where the class has started ($started), and nothing beside one they have signed or one the
    server names nothing of; on an event's panel ($inPanel) the link opens in the modal and redraws the
    member's side and the documents (ShowEvent::SIGNED), and elsewhere it is a link to the page;
    `lines`, one small line for each, with no heading, as under a certification; or `inline`, one line of
    text, "Documents: {title}, {title}", for a page's head to place.
--}}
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
@endphp
@if ($documents !== [])
    @if ($layout === 'inline')
        <span data-testid="{{ $testid }}">Documents: @foreach ($documents as $document)@if (! $loop->first), @endif<x-external-link :title="$document->title" :address="$document->linkAddress" :testid="$testid.'Link'"><a href="{{ route('portal.documents.show', ['documentId' => $document->id]) }}" data-testid="{{ $testid }}Link">{{ $document->title }}</a></x-external-link>@endforeach</span>
    @elseif ($layout === 'lines')
        <div data-testid="{{ $testid }}">
            @foreach ($documents as $document)
                <div class="small"><x-external-link :title="$document->title" :address="$document->linkAddress" :testid="$testid.'Link'"><a href="{{ route('portal.documents.show', ['documentId' => $document->id]) }}" data-testid="{{ $testid }}Link">{{ $document->title }}</a></x-external-link></div>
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
                        <x-external-link :title="$document->title" :address="$document->linkAddress" :testid="$testid.'Link'"><a href="{{ route('portal.documents.show', ['documentId' => $document->id]) }}" data-testid="{{ $testid }}Link">{{ $document->title }}</a></x-external-link>
                        @if (isset($signs[$document->id]))
                            <span class="text-secondary">·</span>
                            @if ($inPanel)
                                <a href="{{ $signs[$document->id] }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Public\Events\ShowEvent::SIGNED }}" data-testid="{{ $testid }}Sign">{{ $started ? 'Sign it' : 'Sign it before the class' }}<span class="visually-hidden"> {{ $document->title }}</span></a>
                            @else
                                <a href="{{ $signs[$document->id] }}" data-testid="{{ $testid }}Sign">{{ $started ? 'Sign it' : 'Sign it before the class' }}<span class="visually-hidden"> {{ $document->title }}</span></a>
                            @endif
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
@endif
