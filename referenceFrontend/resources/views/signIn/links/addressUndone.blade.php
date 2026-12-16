{{--
    What the link's page says once the old sign-in address is back (App\Http\Controllers\SignIn\Links\ShowUndoAddress). The undo
    forgets the password and removes any second factor added since the change, since whoever moved the
    address may have set them, so it offers the link that sets a new password.
--}}
<x-layouts.public title="Your sign-in address is back" width="reading">
    <x-page-header title="Your sign-in address is back" />
    <div class="card">
        <div class="card-body">
            <p data-testid="addressUndone">This address is your sign-in address again, and every device that was signed in is signed out.</p>
            <p>Your password no longer signs you in, and any second factor added since the change was removed. Choose a new password now.</p>
            <x-button variant="primary" :href="\App\Support\SignIn\LinkPaths::RESET" data-testid="resetLink">Choose a new password</x-button>
        </div>
    </div>
</x-layouts.public>
