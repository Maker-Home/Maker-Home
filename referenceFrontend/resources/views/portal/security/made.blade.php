{{--
    A personal token just made (App\Http\Controllers\Portal\Security\MakePersonalToken): shown on this page
    and on no other, at a reading width. Its way back leads to the personal tokens, on the page of where
    the person is signed in.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
<x-layouts.portal title="The token was made" width="reading">
    <x-page-header title="The token was made" />
    <section class="card" aria-labelledby="tokenSecretTitle" data-testid="shownOnce">
        <div class="card-header"><h2 class="card-title" id="tokenSecretTitle">{{ $made->personalToken->name }}</h2></div>
        <div class="card-body">
            <div class="alert alert-warning" role="status">Copy the token now. It is shown this once and never again. It ends {{ $moments->show($made->personalToken->expiresAt) }}.</div>
            <label class="form-label" for="shownToken">The token</label>
            <input type="text" class="form-control font-monospace" id="shownToken" value="{{ $made->token }}" readonly autocomplete="off" spellcheck="false">
            <p class="mt-3 mb-0"><a href="{{ route('portal.security') }}#tokensTitle">Back to your personal tokens</a></p>
        </div>
    </section>
</x-layouts.portal>
