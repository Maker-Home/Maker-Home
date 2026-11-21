{{--
    A donation added to something paid (docs/design.md PAY-18), under the discount code on the member's side
    of an event's panel, on an event's held seats and on the join page: "Add a donation", then each donation
    item given once by its name, a small soft button for each set amount, and "Other amount", one field of
    an amount and Add, for a price with no amount of its own; where a donation is on, "No donation". Each is
    a form that acts in place (public/assets/parts.js): a choice sends to `action` with PUT, "No donation"
    with DELETE, and the answer redraws the parts `target` names, which hold the price, so what is paid
    follows. The choice the page knows is chosen is drawn pressed. Each form carries the line's hidden
    fields back, so the page is drawn again for the same people.

    `line` is App\Services\Purchases\DonationLinePart. Its refusal is the server's refusal of the last
    press, drawn under the line in the server's words, with the amount typed put back in the field it was
    typed in. `etag`, where given, is the version tag of the purchase as the page read it, which each form
    carries (App\Support\Admin\RecordTags). The part decides nothing: what a donation costs, and whether it may be given, are the server's.
--}}
@use('App\Services\Purchases\DonationLine')
@use('App\Support\Admin\IdempotencyKeys')
@props(['line', 'target', 'etag' => null])
@php
    $pressed = $line->refusal !== null ? old(DonationLine::PRICE_FIELD) : null;
    $typed = $line->refusal !== null ? old(DonationLine::AMOUNT_FIELD, '') : '';
    $typed = is_string($typed) ? $typed : '';
@endphp
<div class="mt-3" data-testid="donationLine">
    <p class="form-label mb-2">{{ DonationLine::TITLE }}</p>
    @foreach ($line->choices as $choice)
        <div class="mb-2" data-testid="donationItem">
            <p class="text-secondary mb-1">{{ $choice['name'] }}</p>
            <div class="d-flex flex-wrap align-items-end gap-2">
                @foreach ($choice['prices'] as $price)
                    @if ($price['words'] !== null)
                        <form method="post" action="{{ $line->action }}" data-mh-target="{{ $target }}" data-testid="donationChoice">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $line->key }}">
                            @if ($etag !== null)
                                <x-record-tag :etag="$etag" />
                            @endif
                            @foreach ($line->fields as $name => $value)
                                @foreach ((array) $value as $one)
                                    <input type="hidden" name="{{ is_array($value) ? $name.'[]' : $name }}" value="{{ $one }}">
                                @endforeach
                            @endforeach
                            <input type="hidden" name="{{ DonationLine::PRICE_FIELD }}" value="{{ $price['id'] }}">
                            <button type="submit" @class(['btn', 'btn-sm', 'mh-btn--soft', 'active' => $line->chosen === $price['id']]) aria-pressed="{{ $line->chosen === $price['id'] ? 'true' : 'false' }}">{{ $price['words'] }}</button>
                        </form>
                    @endif
                @endforeach
            </div>
            @foreach ($choice['prices'] as $price)
                @if ($price['words'] === null)
                    @php($fieldId = 'donationAmount-'.$price['id'])
                    @php($faulted = $line->refusal !== null && $pressed === $price['id'])
                    <form method="post" action="{{ $line->action }}" data-mh-target="{{ $target }}" class="mt-2" autocomplete="off" data-testid="donationOther">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $line->key }}">
                        @if ($etag !== null)
                            <x-record-tag :etag="$etag" />
                        @endif
                        @foreach ($line->fields as $name => $value)
                            @foreach ((array) $value as $one)
                                <input type="hidden" name="{{ is_array($value) ? $name.'[]' : $name }}" value="{{ $one }}">
                            @endforeach
                        @endforeach
                        <input type="hidden" name="{{ DonationLine::PRICE_FIELD }}" value="{{ $price['id'] }}">
                        <label class="form-label" for="{{ $fieldId }}">{{ DonationLine::OTHER }}</label>
                        <div class="d-flex align-items-center gap-2">
                            <input type="text" inputmode="decimal" @class(['form-control', 'is-invalid' => $faulted]) id="{{ $fieldId }}" name="{{ DonationLine::AMOUNT_FIELD }}"
                                   value="{{ $faulted ? $typed : '' }}" required @if ($faulted) aria-describedby="donationLineRefusal" @endif>
                            <button type="submit" @class(['btn', 'btn-sm', 'mh-btn--soft', 'active' => $line->chosen === $price['id']]) aria-pressed="{{ $line->chosen === $price['id'] ? 'true' : 'false' }}">Add</button>
                        </div>
                    </form>
                @endif
            @endforeach
        </div>
    @endforeach
    @if ($line->given)
        <form method="post" action="{{ $line->action }}" data-mh-target="{{ $target }}" data-testid="donationNone">
            @csrf
            @method('DELETE')
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $line->key }}">
            @if ($etag !== null)
                <x-record-tag :etag="$etag" />
            @endif
            @foreach ($line->fields as $name => $value)
                @foreach ((array) $value as $one)
                    <input type="hidden" name="{{ is_array($value) ? $name.'[]' : $name }}" value="{{ $one }}">
                @endforeach
            @endforeach
            <button type="submit" class="btn btn-sm btn-link p-0">{{ DonationLine::NONE }}</button>
        </form>
    @endif
    @if ($line->refusal !== null)
        <div class="mt-2" id="donationLineRefusal" data-testid="donationLineRefused"><x-refusal :refusal="$line->refusal" /></div>
    @endif
</div>
