{{--
    The side column of the Billing section of one person's page (admin.money.billing.payer, which says what
    each card holds): the saved card. The summary of their money stands in the page's At a glance column
    (admin.people.summaryCard).
--}}
@use('App\Http\Controllers\Portal\Payments\PaymentWords')
<x-card title="Saved card" id="savedCardTitle" testid="savedCard">
    @if (is_string($methodsRefused))
        <x-empty testid="savedCardHidden">{{ $methodsRefused }}</x-empty>
    @elseif ($methodsRefused !== null)
        <x-refusal :refusal="$methodsRefused" />
    @elseif ($method === null)
        <p class="mb-0" data-testid="noSavedCard">No saved card.</p>
    @else
        <p class="mb-1 fw-bold" data-testid="savedCardHints">{{ PaymentWords::method($method->type, $method->brand, $method->lastFour) }}</p>
        <p class="mb-1 text-secondary" data-testid="savedCardCompany">Saved with {{ $method->plugin->name }}</p>
        @if ($method->expiryMonth !== null && $method->expiryYear !== null)
            <p class="mb-1 text-secondary">Expires {{ sprintf('%02d/%d', $method->expiryMonth, $method->expiryYear) }}</p>
        @endif
        @if ($method->runsOutBeforeNextRenewal)
            <p class="mb-0 text-warning" data-testid="savedCardRunsOut">Runs out before the next renewal.</p>
        @endif
    @endif
</x-card>
