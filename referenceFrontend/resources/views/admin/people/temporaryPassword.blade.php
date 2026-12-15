{{--
    A temporary password just set for a person (App\Http\Controllers\Admin\SignInSessions\SetTemporaryPassword,
    docs/design.md SEC-69), in the style of a key just made (admin.keys.made): the password as text, when it
    ends, and what happens next. It is shown on this page and on no other, and nothing keeps it. This is
    always a whole page, the answer to the press that sent the form, never stored
    (App\Http\Middleware\MarkCacheControl), and never a part or a modal's page, so it cannot be opened again.
    Reloading it would send the press again and make another password, which ends this one, and the page
    says so. $name is the person's name where the read gave it; $backTo leads back to their page.
--}}
<x-layouts.admin title="Temporary password" width="reading">
    <x-page-header title="Temporary password">{{ $name }}</x-page-header>
    <section class="card" aria-labelledby="secretTitle" data-testid="shownOnce">
        <div class="card-header"><h2 class="card-title" id="secretTitle">Give the password to the person now</h2></div>
        <div class="card-body">
            <x-alert tone="warning">It is shown this once and never again. Don't reload this page: that makes another password, and this one stops working.</x-alert>
            <x-field field="temporaryPassword" id="shownPassword" label="Temporary password" :value="$made->password" width="medium" class="font-monospace" readonly autocomplete="off" spellcheck="false" testid="shownPassword" />
            <p data-testid="passwordEnds">It works until <x-moment :at="$made->expiresAt" /></p>
            <p class="mb-0">They sign in with their email address and this password, and then choose a new password before anything else. They were signed out everywhere, and told on every channel they have.</p>
        </div>
        <div class="card-footer">
            <x-button variant="primary" :href="$backTo">Back to the person</x-button>
        </div>
    </section>
</x-layouts.admin>
