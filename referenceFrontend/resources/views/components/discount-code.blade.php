{{--
    A discount code typed on a purchase's own page (docs/design.md PAY-17, R622), on the join page and on
    an event's held seats. Not applied: the field "Discount code", one line of at most 40 characters that
    the browser neither fills nor keeps, and a small soft button, "Apply". Applied: "Discount code applied"
    and a small soft button, "Remove". Each is a form that acts in place (public/assets/parts.js): it sends
    to `action`, a PUT or a DELETE, and its answer redraws the parts `target` names, which hold the price,
    so what is paid follows. `key` is the form's idempotency key.

    `refusal` is the server's refusal of the last press, drawn under the field in the server's words, and
    the field then holds what was typed; a refusal whose outcome is not known says it may have gone
    through, since the parts drawn again show how the price stands. `startAgain`, where given, is the
    page's way to start again, drawn beside a refusal that says the purchase has expired. `done` is what
    the last press did, said as the notice. `fields`, where given, are hidden fields each of its forms
    carries back, by name, so the page is drawn again for the same people. `etag`, where given, is the version
    tag of the purchase as the page read it, which each form carries (App\Support\Admin\RecordTags). The part decides nothing: whether a code is good, what it
    takes off and why one is refused are the server's.
--}}
@use('App\ApiClient\RefusalCode')
@use('App\Services\Purchases\DiscountCodeWords')
@use('App\Support\Admin\IdempotencyKeys')
@props(['action', 'applied', 'target', 'key', 'refusal' => null, 'done' => null, 'startAgain' => null, 'fields' => [], 'etag' => null])
@php
    $typed = $refusal !== null && ! $applied ? old(DiscountCodeWords::FIELD, '') : '';
    $typed = is_string($typed) ? $typed : '';
@endphp
<div class="mt-3" data-testid="discountCode">
    @if ($done !== null)
        <div class="alert alert-success" role="status" data-mh-notice data-testid="discountCodeDone">{{ $done }}</div>
    @endif
    @if ($applied)
        <form method="post" action="{{ $action }}" data-mh-target="{{ $target }}" data-testid="discountCodeRemove">
            @csrf
            @method('DELETE')
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
            @if ($etag !== null)
                <x-record-tag :etag="$etag" />
            @endif
            @foreach ($fields as $name => $value)
                @foreach ((array) $value as $one)
                    <input type="hidden" name="{{ is_array($value) ? $name.'[]' : $name }}" value="{{ $one }}">
                @endforeach
            @endforeach
            <div class="d-flex justify-content-between align-items-center gap-2">
                <span data-testid="discountCodeApplied">Discount code applied</span>
                <button type="submit" class="btn mh-btn--soft btn-sm">Remove</button>
            </div>
        </form>
    @else
        <form method="post" action="{{ $action }}" data-mh-target="{{ $target }}" autocomplete="off" data-testid="discountCodeApply">
            @csrf
            @method('PUT')
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
            @if ($etag !== null)
                <x-record-tag :etag="$etag" />
            @endif
            @foreach ($fields as $name => $value)
                @foreach ((array) $value as $one)
                    <input type="hidden" name="{{ is_array($value) ? $name.'[]' : $name }}" value="{{ $one }}">
                @endforeach
            @endforeach
            <label class="form-label" for="discountCodeField">Discount code</label>
            <div class="d-flex align-items-center gap-2">
                <input type="text" @class(['form-control', 'is-invalid' => $refusal !== null && ! DiscountCodeWords::unsure($refusal)]) id="discountCodeField" name="{{ DiscountCodeWords::FIELD }}"
                       value="{{ $typed }}" maxlength="{{ DiscountCodeWords::MOST_CHARACTERS }}" autocomplete="off" autocapitalize="off" spellcheck="false" required
                       @if ($refusal !== null) aria-describedby="discountCodeRefusal" @endif>
                <button type="submit" class="btn mh-btn--soft btn-sm">Apply</button>
            </div>
        </form>
    @endif
    @if ($refusal !== null)
        <div class="mt-2" id="discountCodeRefusal" data-testid="discountCodeRefused">
            @if (DiscountCodeWords::unsure($refusal))
                <div class="alert alert-warning" role="status" data-testid="discountCodeUnsure">{{ DiscountCodeWords::MAY_HAVE_GONE_THROUGH }}</div>
            @else
                <x-refusal :refusal="$refusal" />
                @if ($startAgain !== null && $refusal->knownCode() === RefusalCode::PurchaseExpired)
                    <a class="btn btn-primary" href="{{ $startAgain }}" data-testid="discountCodeStartAgain">Start again</a>
                @endif
            @endif
        </div>
    @endif
</div>
