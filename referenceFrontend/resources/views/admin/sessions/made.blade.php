{{-- A personal token just made (App\Http\Controllers\Admin\Sessions\MakePersonalToken): shown on this page and on no other. --}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
<x-layouts.admin title="The token was created" width="reading">
    <x-page-header title="The token was created" :back="route('admin.sessions.index')" back-label="Your sign-ins" />
    <x-card :title="$made->personalToken->name" id="tokenSecretTitle" data-testid="shownOnce">
        <div class="alert alert-warning" role="status">Copy the token now. It is shown only this once. It expires {{ $moments->show($made->personalToken->expiresAt, 'never') }}.</div>
        <label class="form-label" for="shownToken">The token</label>
        <input type="text" class="form-control font-monospace mb-3" id="shownToken" value="{{ $made->token }}" readonly autocomplete="off" spellcheck="false">
        <x-button variant="primary" :href="route('admin.sessions.index')">I have copied it</x-button>
    </x-card>
</x-layouts.admin>
