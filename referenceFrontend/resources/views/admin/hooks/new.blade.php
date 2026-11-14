{{--
    The form for a new outgoing webhook subscription (App\Http\Controllers\Admin\Hooks\ShowNewWebhookSubscription).
--}}
<x-layouts.admin title="Add a subscription">
    <div class="page-header d-print-none">
        <div class="page-pretitle"><a href="{{ route('admin.webhooks') }}">Outgoing webhooks</a></div>
        <h1 class="page-title">Add a subscription</h1>
    </div>

    <x-admin.feedback :refusal="$refusal" />

    <section class="card" aria-labelledby="newSubscriptionTitle">
        <div class="card-header"><h2 class="card-title" id="newSubscriptionTitle">The new subscription</h2></div>
        <div class="card-body">
            <form method="post" action="{{ route('admin.webhooks.add') }}" data-testid="newSubscriptionForm" novalidate>
                @csrf
                @include('admin.hooks.hookChoices', ['address' => old('address', ''), 'chosen' => array_values(array_filter((array) old('hooks', []), is_string(...))), 'carries' => old('carriesPersonalData') === '1'])
                <p class="text-secondary">The signing secret is shown once, on the next page. Adding it asks you to prove it is you again.</p>
                <button type="submit" class="btn btn-primary">Add the subscription</button>
            </form>
        </div>
    </section>
</x-layouts.admin>
