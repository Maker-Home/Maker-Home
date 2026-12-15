{{--
    The member's side of the registration panel as a signed-in member sees it, with sample words
    (kit/registerParts.blade.php, kit/sketches/memberPanel.blade.php): Register, as whom, the member's
    price, a saved card or another as rows one above the other, an agreement still to sign as an offer to
    sign it now on its own page or later, never a tick, one button whose words carry the amount, and the
    line after it. It waits for the operations of sessions,
    so the button sends nothing. $panel starts the ids, so the page may draw it twice; $level, 4 where it
    is not given, is the title's heading level; $title, Register where it is not given, the side's title,
    which the page changes where it draws the side twice; $memberPrice, where the page gives it, the amount in the
    organization's currency.
--}}
<x-feature::sessions.register.side :id="$panel.'Title'" :title="$title ?? 'Register'" line="As Sample Person" :price="$memberPrice ?? '$160.00'" price-note="member price" :level="$level ?? 4">
    <div role="group" aria-labelledby="{{ $panel }}Title">
        <x-choices :name="$panel.'Card'" :id="$panel.'Card'" label="Pay with" stacked
                   :choices="['saved' => 'Card ending 4242', 'another' => 'Another card']" value="saved" />
        <x-feature::sessions.register.to-sign :href="request()->getPathInfo()" :sentence="\App\Http\Controllers\Public\Sessions\MemberSide::toSignWords('Membership agreement', false)" :after="\App\Http\Controllers\Public\Sessions\MemberSide::SIGN_LATER_WORDS" />
        <x-button variant="primary" :testid="($panel).'Register'" class="w-100" type="button">Register and pay {{ $memberPrice ?? '$160.00' }}</x-button>
        <p class="mh-register__after">Cancel up to two days before for a full refund.</p>
    </div>
</x-feature::sessions.register.side>
