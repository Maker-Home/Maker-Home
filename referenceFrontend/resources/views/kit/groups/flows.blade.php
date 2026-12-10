{{--
    The kit's group Flows (App\Enums\KitGroup::Flows), in the layout of the face $face names
    (App\Support\Admin\Face): registering for a class (kit/registerParts.blade.php); the roster with its scan
    panel, onboarding, the guided tour and the permissions, each drawn on a page of its own and linked here;
    the code panel in two of its states; the badge's parts, which a phone alone shows, under 62rem, and the
    badge page that draws the rest; and the parts of paying: the ways to pay, the check, a discount code, a
    donation ($donation) and the credit off a total, in the organization's currency ($currency), from
    App\Support\Kit\ComponentSamples. Each component is an <x-kit.part>.
--}}
@php
    $here = request()->url();
    $badgePage = route('kit.sketch', ['sketch' => 'badge']);
@endphp
<x-layouts.face :face="$face" :title="$group->title()">
    @include('kit.groupHead')

    <x-kit.part tag="register" testid="registerPanel" :usage="['id' => 'the start of its ids', 'label' => 'its name', 'nonmember' => 'the nonmember\'s side', 'member' => 'the member\'s side', 'signedIn' => 'the member\'s side alone', 'jump' => 'the link down to the member\'s side', 'x-register.side' => 'id, title, line, price, priceNote, good, part', 'x-register.sign-in' => 'id, returnTo: the member\'s sign-in', 'x-register.to-sign' => 'href, sentence, after: an agreement to sign']" :pages="['Events', 'Members only', 'Classes']">
        @include('kit.registerParts')
    </x-kit.part>

    <x-kit.part tag="roster" testid="rosterPartsLink" :usage="['label' => 'its name for a screen reader', 'heading, count' => 'one group of the roster', 'x-roster.row' => 'name, checkIn, completion, guests, signed, checkedInAt, photo, more…: one person', 'x-roster.sheet' => 'name, back, acts, guests, email: one person\'s rare acts']" :pages="['Events', 'Teaching']">
        <x-button :href="route('kit.roster')">Roster parts</x-button>
    </x-kit.part>

    <x-kit.part tag="scan-panel" :usage="['id' => 'the view\'s id', 'label' => 'the button\'s words', 'open' => 'the view shown', 'answer, tone' => 'the last answer', 'form' => 'a form it submits, with no view', 'slot' => 'the camera\'s view', 'offer' => 'what an answer offers']" :pages="['Hardware', 'Onboarding', 'Teaching']">
        <x-button :href="route('kit.roster')">Roster parts</x-button>
    </x-kit.part>

    <x-kit.part tag="code-panel" :usage="['state' => 'open, paying, used or ended', 'slot' => 'the code', 'minutes' => 'how long it lasts', 'name' => 'who used it', 'steps, used, ended' => 'the page\'s own words', 'newCodeForm, closeForm, letInForm' => 'the forms its buttons send']" :pages="['Teaching']">
        <div class="mh-kit-samples">
            <div class="mh-kit-sample"><x-code-panel :state="\App\Enums\CodePanelState::Used" name="Sample Person" testid="sampleCodeUsed" /></div>
            <div class="mh-kit-sample"><x-code-panel :state="\App\Enums\CodePanelState::Ended" testid="sampleCodeEnded" /></div>
        </div>
    </x-kit.part>

    <x-kit.part tag="onboarding" testid="onboardingPartsLink" :usage="['id' => 'the title\'s id', 'done, of' => 'the count', 'title' => 'its title', 'level' => 'the heading level', 'x-onboarding.step' => 'id, mark, title, line, action, href, permitted, waitsOn, refusal, more: one step']" :pages="['Onboarding', 'People']">
        <x-button :href="route('kit.onboarding')">Onboarding parts</x-button>
    </x-kit.part>

    <x-kit.part tag="tour" testid="tourPartsLink" :usage="['tour' => 'its declaration', 'auto' => 'starts by itself the first time', 'prepare, now' => 'set the page first', 'x-tour.start' => 'the ? button', 'x-tour.offer' => 'tour, href: the notice that offers it', 'x-tour.again' => 'tour, href: ? once it was taken']" :pages="['Teaching']">
        <x-tour.offer :tour="\App\Http\Controllers\Kit\ShowTourParts::tour()" :href="route('kit.tour')">First time here? Take the tour of the sample form.</x-tour.offer>
        <x-button :href="route('kit.tour')">Tour parts</x-button>
    </x-kit.part>

    <x-kit.part tag="permissions" testid="permissionPartsLink" :usage="['grid' => 'the catalogue', 'id' => 'the start of its ids', 'mode' => 'form, list, holding or key', 'given' => 'the keys given', 'holds' => 'what the maker holds', 'limitedTo' => 'a reach\'s type', 'aside' => 'what stands at each permission\'s right', 'advanced' => 'offers Advanced', 'closed' => 'drawn disabled', 'level' => 'the areas\' heading level']" :pages="['Roles', 'Keys', 'Certifications']">
        <x-button :href="route('kit.permissions')">Permission parts</x-button>
    </x-kit.part>

    <x-kit.part tag="badge-button" testid="badge" :usage="['href' => 'the badge page']" :pages="['Every page of the portal and the admin screens, on a phone']">
        <x-badge-button :href="$badgePage" testid="sampleBadgeButton" />
        <p class="mh-kit-part__line mh-wide-only">Shown under 62rem alone.</p>
    </x-kit.part>

    <x-kit.part tag="badge-tile" :usage="['href' => 'the badge page']" :pages="['Member home, on a phone']">
        <x-badge-tile :href="$badgePage" testid="sampleBadgeTile" />
        <p class="mh-kit-part__line mh-wide-only">Shown under 62rem alone.</p>
    </x-kit.part>

    <x-kit.part tag="badge-body" :usage="['name' => 'the member\'s name', 'turn' => 'the next code\'s line', 'notice' => 'the badge\'s sentences', 'heading' => 'h1 or h2', 'slot' => 'the code']" :pages="['Badge']">
        <x-button :href="$badgePage">The badge page</x-button>
    </x-kit.part>

    <x-kit.part tag="badge-dialog" :pages="['Every page of the portal and the admin screens, on a phone']">
        <p class="mh-kit-part__line mb-0">The badge button and tile above open it, on a phone with script.</p>
    </x-kit.part>

    <x-kit.part tag="badge-notices" :pages="['Badge']">
        <p class="mh-kit-part__line mb-0">Drawn hidden on the badge page; its script shows the one that fits.</p>
    </x-kit.part>

    <x-kit.part tag="pay-with" :usage="['choice' => 'the sets the server offers', 'testid' => 'its test id']" :pages="['Events', 'Donate', 'Payments', 'Store', 'Join']" more>
        <p class="mh-kit-part__line mb-0">Drawn on a paying form where the server offers more than one plugin.</p>
    </x-kit.part>

    <x-kit.part tag="challenge" :usage="['challenge' => 'the check the server asks']" :pages="['Donate', 'Events', 'Join', 'Links', 'Waitlist']" more>
        <p class="mh-kit-part__line mb-0">Drawn on a public paying form while the server asks a check.</p>
    </x-kit.part>

    <x-kit.part tag="discount-code" :usage="['action' => 'where Apply and Remove send', 'applied' => 'a code is on', 'target' => 'the parts its answer redraws', 'key' => 'the idempotency key', 'refusal' => 'the last press\'s', 'startAgain' => 'the way to start again', 'fields' => 'hidden fields it carries', 'etag' => 'the purchase\'s version']" :pages="['Events', 'Join']">
        <div class="mh-kit-samples" id="sampleDiscount" data-mh-part>
            <div class="mh-kit-sample"><x-discount-code :action="$here" :applied="false" target="sampleDiscount" key="sampleDiscountKey" /></div>
            <div class="mh-kit-sample"><x-discount-code :action="$here" :applied="true" target="sampleDiscount" key="sampleDiscountKey" /></div>
        </div>
    </x-kit.part>

    <x-kit.part tag="donation-line" :usage="['line' => 'the donation\'s choices and state', 'target' => 'the parts its answer redraws', 'etag' => 'the purchase\'s version']" :pages="['Events', 'Join']">
        <div id="sampleDonation" data-mh-part><x-donation-line :line="$donation" target="sampleDonation" /></div>
    </x-kit.part>

    <x-kit.part tag="credit-off" :usage="['credit' => 'the credit applied', 'due' => 'what is charged', 'testid' => 'its test id']" :pages="['Join', 'Donate', 'Memberships', 'Payments', 'Store']" more>
        <div class="mh-kit-sample"><x-credit-off :credit="new \App\ApiClient\Money(1500, $currency)" :due="new \App\ApiClient\Money(2500, $currency)" testid="sampleCredit" /></div>
    </x-kit.part>

    <x-kit.part tag="recurring" :usage="['from' => 'the page it is drawn on', 'target' => 'the parts End redraws']" :pages="['Payments', 'Store']">
        <p class="mh-kit-part__line mb-0">It reads what recurs for the person signed in: open the Store.</p>
    </x-kit.part>
</x-layouts.face>
