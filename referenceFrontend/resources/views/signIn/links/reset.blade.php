{{--
    The request for a reset link (App\Http\Controllers\SignIn\Links\ShowReset): the address, put back after
    a refusal. The form asks for no shape of an address: what signs in is the server's to say.
--}}
@php
    $fault = $refusal?->fields['address'] ?? null;
    $entered = old('address', '');
@endphp
<x-layouts.public title="Choose a new password" width="reading">
    <div class="page-header d-print-none">
        <h1 class="page-title">Choose a new password</h1>
    </div>
    @if ($refusal !== null)
        @include('signIn.links.refusal', ['refusal' => $refusal])
    @endif
    <div class="card">
        <div class="card-body">
            <p>Give the address you sign in with. A link to choose a new password is sent to it.</p>
            <form method="post" action="{{ \App\Support\SignIn\LinkPaths::RESET }}" data-testid="resetForm" data-mh-page>
                @csrf
                <div class="mb-3">
                    <label class="form-label" for="resetAddress">Email address</label>
                    <input type="text" inputmode="email" @class(['form-control', 'is-invalid' => $fault !== null]) id="resetAddress" name="address"
                           value="{{ is_string($entered) ? $entered : '' }}" autocomplete="username" required
                           @if ($fault !== null) aria-invalid="true" aria-describedby="resetAddress-error" @endif>
                    @if ($fault !== null)
                        <div class="invalid-feedback" id="resetAddress-error">{{ $fault }}</div>
                    @endif
                </div>
                <button type="submit" class="btn btn-primary">Send me a reset link</button>
            </form>
            <p class="mt-3 mb-0"><a href="{{ \App\Support\SignIn\LinkPaths::SIGN_IN }}">Back to sign in</a></p>
        </div>
    </div>
</x-layouts.public>
