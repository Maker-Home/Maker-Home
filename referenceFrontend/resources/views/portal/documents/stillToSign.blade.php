{{--
    The one line a registered person reads while anything of a class is still theirs to sign
    (docs/design.md AGR-5, CNT-7): "Still to sign:" and each document's title with its Sign it link, in the
    server's order, as the server names them (`yours.toSign`, App\Services\Sessions\SessionDocumentsToSign). Nothing is
    drawn where nothing is left. It says what the server answers: it sends nothing and messages nobody.

    Given $toSign, each with its `title` and `href`; $signWords, the link's words, "Sign it" unless given
    ("Sign for {child}" on a guardian's page); $testid, what names the line for the tests; and
    $inPanel, true on a session's panel, where the link opens in the modal and redraws the member's side
    and the documents when it closes (ShowSession::SIGNED), and otherwise false, for a link to the page.
--}}
@php
    $inPanel ??= false;
    $signWords ??= 'Sign it';
@endphp
@if ($toSign !== [])
    <p class="mb-2" data-testid="{{ $testid }}">Still to sign:
        @foreach ($toSign as $sign)
            <span class="text-nowrap" data-testid="{{ $testid }}Item">{{ $sign['title'] }}
                @if ($inPanel)
                    <a href="{{ $sign['href'] }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Public\Sessions\ShowSession::SIGNED }}">{{ $signWords }}<span class="visually-hidden"> {{ $sign['title'] }}</span></a>@if (! $loop->last),@endif
                @else
                    <a href="{{ $sign['href'] }}">{{ $signWords }}<span class="visually-hidden"> {{ $sign['title'] }}</span></a>@if (! $loop->last),@endif
                @endif
            </span>
        @endforeach
    </p>
@endif
