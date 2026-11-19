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
                <fieldset class="mb-3" @if ($listFault !== null) aria-describedby="listJoinList-error" @endif>
                    <legend class="form-label">List</legend>
                    @foreach ($card->lists as $list)
                        <label class="form-check" data-testid="listJoinChoice">
                            <input class="form-check-input" type="radio" name="{{ JoinCard::LIST }}" value="{{ $list->id }}" @checked($card->chosen === $list->id)>
                            <span class="form-check-label">{{ $list->name }}</span>
                            @if ($list->description !== '')
                                <span class="form-check-description">{{ $list->description }}</span>
                            @endif
                        </label>
                    @endforeach
                    @if ($listFault !== null)
                        <div class="invalid-feedback d-block" id="listJoinList-error">{{ $listFault }}</div>
                    @endif
                </fieldset>
            @endif
            <div class="mb-3">
                <label class="form-label" for="listJoinAddress">Email address</label>
                <input type="email" @class(['form-control', 'is-invalid' => $addressFault !== null]) id="listJoinAddress" name="{{ JoinCard::ADDRESS }}"
                       value="{{ $entered }}" autocomplete="email" required
                       @if ($addressFault !== null) aria-invalid="true" aria-describedby="listJoinAddress-error" @endif>
                @if ($addressFault !== null)
                    <div class="invalid-feedback" id="listJoinAddress-error" data-testid="listJoinRefused">{{ $addressFault }}</div>
                @endif
            </div>
            <button type="submit" @class(['btn', 'w-100', 'btn-sm' => $plain, 'btn-primary' => ! $plain])>Subscribe</button>
        </form>
    @endif
</x-card>
