{{--
    The form for a new outgoing webhook subscription (App\Http\Controllers\Admin\Hooks\ShowNewWebhookSubscription).
    It is a page of its own at reading width and not a modal: what it answers is the page that shows the
    signing secret once, which belongs in a page of its own: the form is marked shown once
    (data-mh-shown-once), so it is always sent as a page.
--}}
<x-layouts.admin title="Add an outgoing webhook" width="reading">
    <x-page-header title="Add an outgoing webhook" :back="route('admin.webhooks')" back-label="Outgoing webhooks" />

    <x-admin.feedback :refusal="$refusal" />

    <x-card title="The new webhook" id="newSubscriptionTitle">
        <form method="post" action="{{ route('admin.webhooks.add') }}" data-mh-shown-once data-testid="newSubscriptionForm" novalidate>
            @csrf
            @include('admin.hooks.hookChoices', ['address' => old('address', ''), 'chosen' => array_values(array_filter((array) old('hooks', []), is_string(...))), 'carries' => old('carriesPersonalData') === '1'])
            <p class="text-secondary">The signing secret is shown once, on the next page. You may be asked to confirm it is you.</p>
            <div class="btn-list">
                <a class="btn btn-link" href="{{ route('admin.webhooks') }}">Cancel</a>
                <button type="submit" class="btn btn-primary">Add the webhook</button>
            </div>
        </form>
    </x-card>
</x-layouts.admin>
