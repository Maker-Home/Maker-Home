{{--
    The page a pay link opens (App\Http\Controllers\Public\Links\ShowPayLink): what is owed on that one
    case and for what, each of its lines ($lines, every page of them), and one button that pays it in the payment company's fields, saving the card for
    renewals, with the check (<x-feature::signIn.challenge>) in its form while payments ask one, and the ways to pay offered
    for recurring charges where there is more than one ($payChoice, <x-feature::billing.pay-with>). While payments cannot be
    taken, or ask a check this page cannot draw, it says so and draws no button. Where the browser holds no token for the case, or the link has stopped, it says to open the
    link from the message again, or to sign in.
--}}
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyAmount')
@use('App\Http\Controllers\Public\Links\ShowPayLink')
<x-layouts.public :title="ShowPayLink::TITLE" width="reading">
    <x-page-header :title="ShowPayLink::TITLE" />
    @if ($faults->refusalFor(ShowPayLink::FORM) !== null)
        <x-refusal :refusal="$faults->refusalFor(ShowPayLink::FORM)" />
    @endif
    <x-card title="What is owed" id="payLinkTitle" testid="payLink">
        @if ($case === null)
            @if ($readRefusal !== null)
                <x-refusal :refusal="$readRefusal" />
            @endif
            <p data-testid="payLinkOpenAgain">This page needs the link from your message. Open that link again, or sign in and pay on your Billing page.</p>
            <x-button variant="primary" :href="route('signIn.start', ['returnTo' => '/portal/payments'])">Sign in</x-button>
        @elseif (! $owes)
            <p class="mb-0" data-testid="payLinkNothingOwed">Nothing is owed on this any more. Thank you.</p>
        @else
            <ul class="list-unstyled" data-testid="payLinkLines">
                @foreach ($lines as $line)
                    <li class="d-flex justify-content-between"><span>{{ $line->words }}</span><span>{{ MoneyAmount::shown($line->owed->amount, $line->owed->currency) }}</span></li>
                @endforeach
            </ul>
            <p class="fw-bold d-flex justify-content-between"><span>Owed</span><span data-testid="payLinkOwed">{{ MoneyAmount::shown($case->owed->amount, $case->owed->currency) }}</span></p>
            @if ($guardRefusal !== null)
                <x-refusal :refusal="$guardRefusal" />
            @elseif ($guardWords !== null)
                <p class="mb-0" data-testid="payLinkGuard">{{ $guardWords }}</p>
            @else
                <form method="post" action="{{ route('payLink.checkouts', ['recoveryCaseId' => $case->id], false) }}" autocomplete="off" data-testid="payLinkForm" data-mh-page>
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                    @if ($challenge !== null)
                        <x-feature::signIn.challenge :challenge="$challenge" />
                    @endif
                    <x-feature::billing.pay-with :choice="$payChoice" />
                    <p class="form-hint">You type the card on the next page. It is then saved, and your renewals are charged to it.</p>
                    <x-button variant="primary" testid="payLinkPay" class="w-100" :disabled="$challenge !== null" :data-mh-challenge-send="$challenge?->challengeId">Pay {{ MoneyAmount::shown($case->owed->amount, $case->owed->currency) }}</x-button>
                </form>
            @endif
        @endif
    </x-card>
</x-layouts.public>
