{{--
    A subscription's signing secret, shown this once (App\Http\Controllers\Admin\Hooks\AddWebhookSubscription,
    ChangeWebhookSubscription): it is in this page alone, which is not stored along the way.
--}}
<x-layouts.admin :title="$heading" width="reading">
    <x-page-header :title="$heading" :back="route('admin.webhooks')" back-label="Outgoing webhooks" />

    <x-card title="The signing secret" id="secretTitle">
        <div class="alert alert-warning" role="status">This is the only time the secret is shown. Copy it into the system at {{ $subscription->address }} now. That system uses it to check that each message really came from here.</div>
        <label class="form-label" for="signingSecret">Signing secret</label>
        <input type="text" class="form-control font-monospace mb-3" id="signingSecret" value="{{ $signingSecret }}" readonly data-testid="signingSecret">
        <x-button variant="primary" :href="route('admin.webhooks.show', ['webhookSubscriptionId' => $subscription->id])">I have copied it</x-button>
    </x-card>
</x-layouts.admin>
