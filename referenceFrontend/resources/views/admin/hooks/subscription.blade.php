{{--
    One outgoing webhook subscription (App\Http\Controllers\Admin\Hooks\ShowWebhookSubscription), with
    its form and the confirm that removes it for a person who may manage subscriptions.
--}}
@php
    $hookNames = array_map(static fn (\App\ApiClient\HookName|string $hook): string => is_string($hook) ? $hook : $hook->value, $subscription->hooks);
@endphp
<x-layouts.admin title="Outgoing webhook">
    <div class="page-header d-print-none">
        <div class="row align-items-center g-2">
            <div class="col">
                <div class="page-pretitle"><a href="{{ route('admin.webhooks') }}">Outgoing webhooks</a></div>
                <h1 class="page-title">{{ $subscription->address }}</h1>
            </div>
            @if ($mayReadDeliveries)
                <div class="col-auto">
                    <a class="btn btn-outline-primary" href="{{ route('admin.webhookDeliveries', ['webhookSubscriptionId' => $subscription->id]) }}">Its deliveries</a>
                </div>
            @endif
        </div>
    </div>

    <x-admin.feedback :refusal="$refusal" :notice="$notice" />

    <div class="row row-cards">
        <div class="col-12 col-lg-5">
            <section class="card" aria-labelledby="aboutTitle">
                <div class="card-header"><h2 class="card-title" id="aboutTitle">What it is sent</h2></div>
                <div class="card-body">
                    <dl class="row mb-0" data-testid="subscriptionFacts">
                        <dt class="col-sm-5">Hooks</dt>
                        <dd class="col-sm-7">{{ implode(', ', $hookNames) }}</dd>
                        <dt class="col-sm-5">Personal data</dt>
                        <dd class="col-sm-7">{{ $subscription->carriesPersonalData ? 'Carries personal data' : 'Ids and changed fields only' }}</dd>
                        <dt class="col-sm-5">Added</dt>
                        <dd class="col-sm-7"><x-moment :at="$subscription->createdAt" /></dd>
                        <dt class="col-sm-5">Changed</dt>
                        <dd class="col-sm-7"><x-moment :at="$subscription->updatedAt" /></dd>
                        <dt class="col-sm-5">Last delivered</dt>
                        <dd class="col-sm-7"><x-moment :at="$subscription->lastDeliveredAt" /></dd>
                    </dl>
                </div>
            </section>
        </div>
        @if ($mayManage)
            <div class="col-12 col-lg-7">
                <section class="card" aria-labelledby="changeTitle">
                    <div class="card-header"><h2 class="card-title" id="changeTitle">Change it</h2></div>
                    <div class="card-body">
                        <form method="post" action="{{ route('admin.webhooks.change', ['webhookSubscriptionId' => $subscription->id]) }}" data-testid="changeSubscriptionForm" novalidate>
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="drawn[address]" value="{{ $subscription->address }}">
                            <input type="hidden" name="drawn[hooks]" value="{{ implode(' ', $hookNames) }}">
                            <input type="hidden" name="drawn[carriesPersonalData]" value="{{ $subscription->carriesPersonalData ? '1' : '0' }}">
                            @include('admin.hooks.hookChoices', ['address' => old('address', $subscription->address), 'chosen' => array_values(array_filter((array) old('hooks', $hookNames), is_string(...))), 'carries' => old('carriesPersonalData', $subscription->carriesPersonalData ? '1' : '0') === '1'])
                            <p class="text-secondary">A new address gets a new signing secret, shown once. Saving asks you to prove it is you again.</p>
                            <div class="btn-list">
                                <button type="submit" class="btn btn-primary">Save the subscription</button>
                                <button type="button" class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#removeModal">Remove it</button>
                            </div>
                        </form>
                    </div>
                </section>
            </div>
        @endif
    </div>

    @if ($mayManage)
        <div class="modal modal-blur fade" id="removeModal" tabindex="-1" aria-labelledby="removeModalTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered" role="document">
                <form class="modal-content" method="post" action="{{ route('admin.webhooks.remove', ['webhookSubscriptionId' => $subscription->id]) }}" data-testid="removeSubscriptionForm">
                    @csrf
                    @method('DELETE')
                    <div class="modal-header">
                        <h2 class="modal-title h3" id="removeModalTitle">Remove this subscription?</h2>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">Nothing more is delivered to {{ $subscription->address }}.</div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Keep it</button>
                        <button type="submit" class="btn btn-danger">Remove</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</x-layouts.admin>
