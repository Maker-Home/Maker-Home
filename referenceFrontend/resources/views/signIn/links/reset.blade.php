{{--
    The request for a reset link (App\Http\Controllers\SignIn\Links\ShowReset): the address, put back after
    a refusal. The form asks for no shape of an address: what signs in is the server's to say. While a
    challenge plugin is on, the form draws the check (<x-feature::signIn.check>) and the button waits for it.
--}}
@php
    $check = app(\App\Services\SignIn\SignInChallenges::class)->forPage(request());
    $fault = $refusal?->fields['address'] ?? null;
    $entered = old('address', '');
@endphp
<x-layouts.public title="Choose a new password" width="reading">
    <x-page-header title="Choose a new password" />
    @if ($refusal !== null)
        @include('signIn.links.refusal', ['refusal' => $refusal])
    @endif
    <div class="card">
        <div class="card-body">
            <p>Give the address you sign in with. A link to choose a new password is sent to it.</p>
            <form method="post" action="{{ route('signIn.reset.send', [], false) }}" data-testid="resetForm" data-mh-page>
                @csrf
                <x-field id="resetAddress" field="address" label="Email address" width="long" :value="is_string($entered) ? $entered : ''" inputmode="email" autocomplete="username" required :error="$fault" />
                <x-feature::signIn.check :check="$check" press="Send me a reset link" />
                <x-button variant="primary" :disabled="$check->asked" :data-mh-challenge-send="$check->challenge?->challengeId">Send me a reset link</x-button>
            </form>
            <p class="mt-3 mb-0"><a href="{{ \App\Support\SignIn\LinkPaths::SIGN_IN }}">Back to sign in</a></p>
        </div>
    </div>
</x-layouts.public>
