{{--
    The request for a sign-in link (App\Http\Controllers\SignIn\Links\ShowLinkRequest): the address, put back
    after a refusal, and Send me a sign-in link. The form asks for no shape of an address: what signs in is
    the server's to say. A refusal is drawn above the form in the server's words, each sentence once. While
    a challenge plugin is on, the form draws the check (<x-feature::signIn.check>) and the button waits for it.
--}}
@php
    $check = app(\App\Services\SignIn\SignInChallenges::class)->forPage(request());
    $fieldWords = $refusal === null ? [] : array_values(array_unique(array_filter($refusal->fields, static fn (string $words): bool => $words !== $refusal->message)));
@endphp
<x-layouts.public title="Email me a sign-in link" width="reading">
    <x-page-header title="Email me a sign-in link" />
    @if ($refusal !== null)
        <x-alert tone="danger" data-testid="signInLinkError" data-code="{{ $refusal->code }}">
            <h2 class="alert-title h4">{{ $refusal->message }}</h2>
            @if ($fieldWords !== [])
                <ul class="mb-0">
                    @foreach ($fieldWords as $fieldMessage)
                        <li>{{ $fieldMessage }}</li>
                    @endforeach
                </ul>
            @endif
        </x-alert>
    @endif
    <div class="card">
        <div class="card-body">
            <p>Give the address you sign in with. A link that signs you in is sent to it.</p>
            <form method="post" action="{{ route('signIn.linkRequest', [], false) }}" data-testid="linkRequestForm" data-mh-page>
                @csrf
                <input type="hidden" name="type" value="signIn">
                <x-field id="linkUrl" field="address" label="Email address" width="long" :value="$address" required autocomplete="username" autocapitalize="none" spellcheck="false" />
                <x-feature::signIn.check :check="$check" press="Send me a sign-in link" />
                <x-button variant="primary" class="w-100" :disabled="$check->asked" :data-mh-challenge-send="$check->challenge?->challengeId">Send me a sign-in link</x-button>
            </form>
            <p class="mt-3 mb-0"><a href="{{ \App\Support\SignIn\LinkPaths::SIGN_IN }}">Back to sign in</a></p>
        </div>
    </div>
</x-layouts.public>
