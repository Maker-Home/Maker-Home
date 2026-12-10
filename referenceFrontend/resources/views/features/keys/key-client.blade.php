{{--
    Whether an integration key passes on sign-ins, as the API answers it (`firstParty` and `clientId`,
    docs/design.md API-13, API-17), and the client it serves: by name and linked where $name is given,
    by its id where the caller may not list the clients or the client is gone. A key that serves no client
    and holds no mark reads $none. Nothing is worked out here but the words.
--}}
@props(['key', 'name' => null, 'none' => ''])
@if ($key->firstParty || $key->clientId !== null)
    <span data-testid="keyClient">
        @if ($key->firstParty)
            <x-status tone="warning" data-testid="keySignsPeopleIn">Signs people in</x-status>
        @endif
        @if ($key->clientId !== null)
            for
            @if ($name !== null)
                <a class="text-decoration-underline" href="{{ route('admin.clients.show', ['clientId' => $key->clientId]) }}">{{ $name }}</a>
            @else
                the client <code>{{ $key->clientId }}</code>
            @endif
        @endif
    </span>
@else
    {{ $none }}
@endif
