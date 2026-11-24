{{--
    Public checkout (App\Http\Controllers\Admin\Limits\ShowPublicCheckout): $state, how it stands as
    readCheckoutState answers it, with since when and why; "Pause checkout", a link to the form's own page
    (admin.limits.pauseForm) that opens it in a modal over this page, while no pause holds, and "Resume
    checkout", one press, while one does, each drawn disabled, with the kit's sentence, where the person may
    not make the call it makes; the pause's save and Resume redraw the head and the
    status in place (ShowPublicCheckout::PARTS), Resume with the version tag of $state (App\Support\Admin\RecordTags); then $alerts,
    the checkout guard's alerts a page at a time. On a phone the table stacks.
--}}
@use('App\ApiClient\CheckoutGuardSource')
@use('App\Support\Admin\CheckoutGuardWords')
<x-layouts.admin title="Public checkout">
    <div id="checkoutHead" data-mh-part>
        <x-page-header title="Public checkout">Whether visitors can pay on the public pages, and the declined payments the site is counting.
            <x-slot:actions>
                <a class="btn btn-outline-secondary" href="{{ route('admin.limits.index') }}">Limits</a>
                @if ($state->pausedAt === null)
                    <x-permitted-action operation="pausePublicCheckout" label="Pause checkout" testid="openPauseForm">
                        <a class="btn btn-danger" href="{{ route('admin.limits.pauseForm') }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Limits\ShowPublicCheckout::PARTS }}" data-testid="openPauseForm">Pause checkout</a>
                    </x-permitted-action>
                @else
                    <x-permitted-action operation="resumePublicCheckout" label="Resume checkout" testid="resumeForm">
                        <form method="post" action="{{ route('admin.limits.resume') }}" data-mh-target="{{ \App\Http\Controllers\Admin\Limits\ShowPublicCheckout::PARTS }}" data-testid="resumeForm">
                            @csrf
                            @method('DELETE')
                            <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), null, $state->etag)" />
                            <button type="submit" class="btn btn-primary">Resume checkout</button>
                        </form>
                    </x-permitted-action>
                @endif
            </x-slot:actions>
        </x-page-header>
    </div>
    <x-admin.flash />
    <x-card title="Status" id="checkoutStateTitle" part="checkoutState" testid="checkoutState" class="mb-3">
        <dl class="row mb-0">
            <dt class="col-5 col-md-3">Status</dt>
            <dd class="col-7 col-md-9" data-testid="checkoutStatus"><span class="badge {{ CheckoutGuardWords::stateBadge($state->state) }}">{{ CheckoutGuardWords::state($state->state) }}</span></dd>
            @if ($state->pausedAt !== null)
                <dt class="col-5 col-md-3">Since</dt>
                <dd class="col-7 col-md-9" data-testid="checkoutSince"><x-moment :at="$state->pausedAt" /></dd>
            @endif
            <dt class="col-5 col-md-3">Why</dt>
            <dd class="col-7 col-md-9 mb-0" data-testid="checkoutWhy">{{ CheckoutGuardWords::why($state) }}</dd>
        </dl>
    </x-card>
    <section id="checkoutAlertsList" data-mh-part class="card" aria-labelledby="checkoutAlertsTitle" data-testid="checkoutAlerts">
        <div class="card-header"><h2 class="card-title" id="checkoutAlertsTitle">Alerts</h2></div>
        @if ($alerts->items === [])
            <div class="card-body"><x-empty testid="noCheckoutAlerts">No alerts. No source has reached a limit.</x-empty></div>
        @else
            <x-table label="The checkout alerts" :headings="['Source', 'Who or what', 'Declines', 'Attempts', 'Limit', 'First', 'Last']">
                @foreach ($alerts->items as $alert)
                    <tr>
                        <td>{{ CheckoutGuardWords::source($alert->source) }}</td>
                        <td class="text-break">
                            @if ($alert->payer !== null)
                                <a href="{{ route('admin.people.show', ['personId' => $alert->payer->id]) }}">{{ $alert->payer->name }}</a>
                            @elseif ($alert->subject !== null && $alert->source === CheckoutGuardSource::Event)
                                <a href="{{ route('admin.events.show', ['eventId' => $alert->subject]) }}"><code>{{ $alert->subject }}</code></a>
                            @elseif ($alert->subject !== null)
                                <code>{{ $alert->subject }}</code>
                            @elseif (CheckoutGuardWords::fingerprintOnly($alert))
                                <span class="text-secondary">Not shown</span>
                            @else
                                <span class="text-secondary">—</span>
                            @endif
                        </td>
                        <td>{{ $alert->declines }}</td>
                        <td>{{ $alert->attempts }}</td>
                        <td>{{ CheckoutGuardWords::reached($alert->reached) }}</td>
                        <td><x-moment :at="$alert->firstAt" /></td>
                        <td><x-moment :at="$alert->lastAt" /></td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager target="checkoutAlertsList" :cursor="$alerts->nextCursor" label="Pages of the checkout alerts" footer />
    </section>
</x-layouts.admin>
