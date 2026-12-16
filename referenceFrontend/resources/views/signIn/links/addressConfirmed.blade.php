{{--
    What the link's page says once a new sign-in address is confirmed (App\Http\Controllers\SignIn\Links\ShowConfirmAddress).
--}}
<x-layouts.public title="Address confirmed" width="reading">
    <x-page-header title="Address confirmed" />
    <div class="card">
        <div class="card-body">
            <p data-testid="addressConfirmed">Thank you. The address is confirmed. A notification is sent to the address it replaces.</p>
            <x-button variant="primary" :href="\App\Support\SignIn\LinkPaths::SIGN_IN">Sign in</x-button>
        </div>
    </div>
</x-layouts.public>
