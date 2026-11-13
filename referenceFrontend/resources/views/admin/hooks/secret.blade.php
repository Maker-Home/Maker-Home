{{--
    A subscription's signing secret, shown this once (App\Http\Controllers\Admin\Hooks\AddWebhookSubscription,
    ChangeWebhookSubscription): it is in this page alone, which is not stored along the way.
--}}
<x-layouts.admin :title="$heading">
    <div class="page-header d-print-none">
        <div class="page-pretitle"><a href="{{ route('admin.webhooks') }}">Outgoing webhooks</a></div>
        <h1 class="page-title">{{ $heading }}</h1>
    </div>

    <section class="card" aria-labelledby="secretTitle">
        <div class="card-header"><h2 class="card-title" id="secretTitle">The signing secret</h2></div>
        <div class="card-body">
            <div class="alert alert-warning" role="status">This is the only time the secret is shown. Copy it to the system at {{ $subscription->address }} now: each delivery is signed with it.</div>
            <label class="form-label" for="signingSecret">Signing secret</label>
            <input type="text" class="form-control font-monospace" id="signingSecret" value="{{ $signingSecret }}" readonly data-testid="signingSecret">
        </div>
        <div class="card-footer">
            <a class="btn btn-primary" href="{{ route('admin.webhooks.show', ['webhookSubscriptionId' => $subscription->id]) }}">I have copied it</a>
        </div>
    </section>
</x-layouts.admin>
