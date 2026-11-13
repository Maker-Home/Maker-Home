{{--
    The outgoing webhook subscriptions (App\Http\Controllers\Admin\Hooks\ShowWebhookSubscriptions), a
    page at a time, with a new one offered to a person who may manage them.
--}}
<x-layouts.admin title="Outgoing webhooks">
    <div class="page-header d-print-none">
        <div class="row align-items-center g-2">
            <div class="col">
                <h1 class="page-title">Outgoing webhooks</h1>
                <p class="text-secondary mb-0">Outside addresses that are sent the hooks they chose.</p>
            </div>
            @if ($mayManage)
                <div class="col-auto">
                    <a class="btn btn-primary" href="{{ route('admin.webhooks.new') }}">Add a subscription</a>
                </div>
            @endif
        </div>
    </div>

    <x-admin.feedback :refusal="$refusal" :notice="$notice" />

    <section class="card" aria-labelledby="subscriptionsTitle">
        <div class="card-header"><h2 class="card-title" id="subscriptionsTitle">Subscriptions</h2></div>
        @if ($subscriptions === [])
            <div class="card-body"><p class="mb-0" data-testid="noSubscriptions">No address is subscribed.</p></div>
        @else
            <div class="table-responsive" tabindex="0" role="region" aria-label="The subscriptions, which scroll sideways on a narrow screen">
                <table class="table card-table table-vcenter" data-testid="subscriptions">
                    <thead>
                        <tr>
                            <th scope="col">Address</th>
                            <th scope="col">Hooks</th>
                            <th scope="col">Personal data</th>
                            <th scope="col">Last delivered</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($subscriptions as $subscription)
                            <tr data-testid="subscription">
                                <td><a href="{{ route('admin.webhooks.show', ['webhookSubscriptionId' => $subscription->id]) }}">{{ $subscription->address }}</a></td>
                                <td>{{ count($subscription->hooks) }}</td>
                                <td>
                                    @if ($subscription->carriesPersonalData)
                                        <span class="badge bg-warning-lt">Carries personal data</span>
                                    @else
                                        Ids and changed fields only
                                    @endif
                                </td>
                                <td><x-admin.moment :at="$subscription->lastDeliveredAt" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <div class="card-footer">
            <x-admin.pager :first="$firstPage" :next="$nextPage" label="Pages of the subscriptions" />
        </div>
    </section>
</x-layouts.admin>
