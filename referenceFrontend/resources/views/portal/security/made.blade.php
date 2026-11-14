{{--
    A personal token just made (App\Http\Controllers\Portal\Security\MakePersonalToken): shown on this page
    and on no other.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
<x-layouts.portal title="The token was made">
    <div class="page-header d-print-none">
        <h1 class="page-title">The token was made</h1>
    </div>
    <section class="card" aria-labelledby="tokenSecretTitle" data-testid="shownOnce">
        <div class="card-header"><h2 class="card-title" id="tokenSecretTitle">{{ $made->personalToken?->name ?? 'Your new token' }}</h2></div>
        <div class="card-body">
            <div class="alert alert-warning" role="status">Copy the token now. It is shown this once and never again.@if ($made->personalToken !== null) It ends {{ $moments->show($made->personalToken->expiresAt) }}.@endif</div>
            <label class="form-label" for="shownToken">The token</label>
            <input type="text" class="form-control font-monospace" id="shownToken" value="{{ $made->token }}" readonly autocomplete="off" spellcheck="false">
            <p class="mt-3 mb-0"><a href="{{ route('portal.security') }}">Back to security</a></p>
        </div>
    </section>
</x-layouts.portal>
