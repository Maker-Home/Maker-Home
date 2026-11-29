{{--
    A subscription's signing secret, shown this once (App\Http\Controllers\Admin\Hooks\AddWebhookSubscription,
    ChangeWebhookSubscription): it is in this page alone, the answer to the press that sent the form, which is
    not stored along the way (App\Http\Middleware\MarkCacheControl) and holds no part a modal or a press could
    take. $again, where reloading the page would send the form again and add another webhook, says so beside
    "the only time"; null where a reload makes nothing. "I have copied it" leads to the subscription's page,
    $copied, which keeps where the page was opened from.
--}}
<x-layouts.admin :title="$heading" width="reading">
    <x-page-header :title="$heading" :back="route('admin.webhooks')" back-label="Outgoing webhooks" />

    <x-card title="The signing secret" id="secretTitle">
        <x-alert tone="warning">This is the only time the secret is shown.@if ($again !== null) {{ $again }}@endif Copy it into the system at {{ $subscription->address }} now. That system uses it to check that each message really came from here.</x-alert>
        <label class="form-label" for="signingSecret">Signing secret</label>
        <input type="text" class="form-control font-monospace mb-3" id="signingSecret" value="{{ $signingSecret }}" readonly autocomplete="off" spellcheck="false" data-testid="signingSecret">
        <x-button variant="primary" :href="$copied" testid="copiedSecret">I have copied it</x-button>
    </x-card>
</x-layouts.admin>
