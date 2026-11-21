{{--
    Keep it (App\Http\Controllers\Portal\Store\ShowKeepRecurringItem, SVC-8, SVC-11): a recurring item of the
    member's that was included with their plan and is no longer, which the card Recurring opens in the modal.
    $holding is the recurring item as readRecurringItem answers it, and $renewal what the server says
    renewing it now would charge the member, or null where it answers none. With one, the item, its unit and
    the days it would be kept, and one press: Keep it for the amount the server answers, with the saved card
    it goes to ($method), or Keep it where it charges nothing. The form sends $keepKey once, the amount drawn
    ($shown), the page the card was drawn on ($from) and the recurring item's version tag as it was read
    (App\Support\Admin\RecordTags), and its refusal is drawn at the top, in the server's
    words. Where it would charge and no card is saved, Save a card, with the ways to pay offered for saving one
    where there is more than one ($saveChoice, <x-pay-with>), goes to the checkout page, which comes back
    to that page ($methodsRefused, where the list was refused, in its place). With none, the press is drawn
    disabled with a sentence that says who can keep it ($none), and Close. It is a form's own page (<x-modal-page>), a page of its own with script off.
--}}
@use('App\Http\Controllers\Portal\Payments\PaymentWords')
@use('App\Http\Controllers\Portal\Store\KeepRecurringItem')
@use('App\Http\Controllers\Portal\Store\RecurringPage')
@use('App\Http\Controllers\Portal\Store\ShowKeepRecurringItem')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MembershipWords')
@php
    $what = $holding->item->name.($holding->unit !== null ? ' '.$holding->unit->number : '');
@endphp
<x-layouts.portal :title="ShowKeepRecurringItem::TITLE" width="reading">
    @php($pays = $renewal !== null && $renewal->charges && $renewal->amountDue->amount > 0)
    @if ($renewal !== null && (! $pays || $method !== null))
        <x-modal-page :title="$holding->item->name" id="keepRecurring" testid="keepForm" :save="$pays ? 'Keep it for '.MembershipWords::money($renewal->amountDue) : 'Keep it'"
                      :back="$back" :action="route('portal.store.keepIt', ['recurringItemId' => $holding->id])" :refusal="$faults->refusalFor(KeepRecurringItem::FORM)"
                      :etag="\App\Support\Admin\RecordTags::forForm(request(), KeepRecurringItem::FORM, $holding->etag)">
            <p class="mb-0" data-testid="keepDays">Keep {{ $what }} from {{ MembershipWords::day($renewal->startsOn) }} to {{ MembershipWords::day($renewal->endsOn) }}.</p>
            @if ($renewal->creditApplied->amount > 0)
                <p class="d-flex justify-content-between mt-2 mb-1" data-testid="keepTotal"><span>Total</span><span>{{ MembershipWords::money($renewal->total) }}</span></p>
                <x-credit-off :credit="$renewal->creditApplied" :due="$renewal->amountDue" testid="keep" class="mb-0" />
            @endif
            @if ($pays)
                <p class="text-secondary small mt-2 mb-0" data-testid="keepCard">Charged to your {{ PaymentWords::method($method->type, $method->brand, $method->lastFour) }}.</p>
            @endif
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $keepKey }}">
            <input type="hidden" name="{{ ShowKeepRecurringItem::SHOWN }}" value="{{ $shown }}">
            <input type="hidden" name="{{ RecurringPage::FIELD }}" value="{{ $from->value }}">
        </x-modal-page>
    @else
        <section class="mh-modal-page" data-mh-modal-body data-mh-modal-title="{{ $holding->item->name }}" data-mh-modal-title-id="keepRecurringTitle" aria-labelledby="keepRecurringTitle" data-testid="keepNone">
            <header class="mh-modal__header">
                <h1 class="mh-modal__title" id="keepRecurringTitle">{{ $holding->item->name }}</h1>
            </header>
            @if ($faults->refusalFor(KeepRecurringItem::FORM) !== null)
                <div class="mh-modal__refusal" data-mh-modal-refusal tabindex="-1"><x-refusal :refusal="$faults->refusalFor(KeepRecurringItem::FORM)" /></div>
            @endif
            @if ($renewal === null)
                <p data-testid="keepNoneWords">{{ $none }}</p>
                <footer class="mh-modal__actions">
                    <a class="btn btn-link" href="{{ $back }}" data-mh-modal-close>Close</a>
                    <x-permitted-action :when="false" label="Keep it" testid="keepSubmit" :words="$none" />
                </footer>
            @elseif ($methodsRefused !== null)
                <x-refusal :refusal="$methodsRefused" />
                <footer class="mh-modal__actions">
                    <a class="btn btn-link" href="{{ $back }}" data-mh-modal-close>Close</a>
                </footer>
            @else
                <p data-testid="keepDays">Keep {{ $what }} from {{ MembershipWords::day($renewal->startsOn) }} to {{ MembershipWords::day($renewal->endsOn) }} for {{ MembershipWords::money($renewal->amountDue) }}.</p>
                <p data-testid="keepNoCard">You have no saved card. Save one, then come back here.</p>
                <form method="post" action="{{ route('portal.store.keepSaveMethod', ['recurringItemId' => $holding->id]) }}" data-mh-page data-testid="keepSaveCardForm">
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $keepKey }}">
                    <input type="hidden" name="{{ RecurringPage::FIELD }}" value="{{ $from->value }}">
                    <x-pay-with :choice="$saveChoice" />
                    <footer class="mh-modal__actions">
                        <a class="btn btn-link" href="{{ $back }}" data-mh-modal-close>Cancel</a>
                        <button type="submit" class="btn btn-primary">Save a card</button>
                    </footer>
                </form>
            @endif
        </section>
    @endif
</x-layouts.portal>
