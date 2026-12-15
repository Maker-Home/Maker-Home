{{--
    The offer of one agreement on a side of the registration panel (<x-feature::sessions.register.side>), where it is
    still to sign: one sentence that says so by its title, "Sign it now", which opens the agreement's own
    page, and under it one line on signing it later. The link is marked data-mh-modal, so over the
    calendar the agreement's page opens in the panel's own modal and signing comes back to the panel there; on the session's own page
    it opens in the modal over it, and signing closes the modal and redraws the member's side
    (App\Http\Controllers\Public\Sessions\ShowSession::YOURS, public/assets/parts.js). It is never a tick, and the side's button that registers does not
    depend on it (docs/design.md AGR-5). `href` is the agreement's page; `sentence` and `after` are the words
    the page passes; `button` is false for a reminder that offers the link alone.
--}}
@props(['href', 'sentence', 'after' => null, 'button' => true])
<div {{ $attributes->class(['mb-3']) }}>
    @if ($button)
        <p class="mb-2">{{ $sentence }}</p>
        <x-button variant="soft" :href="$href" modal :target="\App\Http\Controllers\Public\Sessions\ShowSession::YOURS" class="w-100">Sign it now</x-button>
    @else
        <p class="mb-0">{{ $sentence }} <a href="{{ $href }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Public\Sessions\ShowSession::YOURS }}">Sign it now</a></p>
    @endif
    @if ($after !== null && $after !== '')
        <p class="mh-register__after">{{ $after }}</p>
    @endif
</div>
