{{--
    The card a visitor joins a mailing list from (App\Http\Controllers\Public\Lists\JoinCard), in the look
    of the approved sketch's card beside the calendar: with one list open to the public, its name as the
    title and its description; with several, the choice List, one radio for each with its description and
    none chosen first, unless the page's address or the last press chose one. Then Email address and
    Subscribe, which redraws this card alone in place. Once the email that confirms was asked for, the card
    says only that. A refusal is drawn under the field it names, or under the address, in the server's
    words, and what was typed is put back here and nowhere else. $card is the JoinCard; $plain draws it
    beside the calendar, as against alone on its page.
--}}
@use('App\Http\Controllers\Public\Lists\JoinCard')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $faults = $card->faults;
    $refusal = $faults->refusalFor(JoinCard::FORM);
    $listFault = $faults->fieldFor(JoinCard::FORM, JoinCard::LIST);
    $addressFault = $faults->fieldFor(JoinCard::FORM, JoinCard::ADDRESS) ?? ($refusal !== null && $listFault === null ? $refusal->message : null);
    $entered = old(JoinCard::ADDRESS, '');
    $entered = is_scalar($entered) ? (string) $entered : '';
    $only = $card->only();
@endphp
<x-card :plain="$plain" :title="$card->title()" id="listJoinTitle" :level="$plain ? 3 : 2" part="{{ \App\Http\Controllers\Public\Lists\JoinCard::PART }}" testid="listJoinCard">
    @if ($card->sent)
        <p class="mb-0" role="status" data-testid="listJoinSent">{{ JoinCard::SENT }}</p>
    @else
        @if ($only !== null && $only->description !== '')
            <p>{{ $only->description }}</p>
        @endif
        <form method="post" action="{{ route('lists.subscribe') }}" data-mh-target="{{ \App\Http\Controllers\Public\Lists\JoinCard::PART }}" data-testid="listJoinForm">
            @csrf
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $card->key }}">
            <input type="hidden" name="{{ JoinCard::FROM }}" value="{{ $card->from }}">
            @if ($only !== null)
                <input type="hidden" name="{{ JoinCard::LIST }}" value="{{ $only->id }}">
            @else
                <x-choices class="mb-3" :name="JoinCard::LIST" id="listJoinList" label="List" stacked :hide-label="false" :value="$card->chosen" :error="$listFault" testid="listJoinChoice"
                           :choices="collect($card->lists)->mapWithKeys(static fn ($list): array => [$list->id => $list->name])->all()"
                           :hints="collect($card->lists)->filter(static fn ($list): bool => $list->description !== '')->mapWithKeys(static fn ($list): array => [$list->id => $list->description])->all()" />
            @endif
            <x-field :field="JoinCard::ADDRESS" id="listJoinAddress" label="Email address" type="email" width="long" :value="$entered" autocomplete="email" required :error="$addressFault" />
            <x-button :variant="$plain ? 'secondary' : 'primary'" :small="$plain" class="w-100">Subscribe</x-button>
        </form>
    @endif
</x-card>
