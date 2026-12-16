{{--
    The kit's group Start here (App\Enums\KitGroup::Start), in the reference's own layout
    (<x-layouts.reference>): the shells and the approved sketches, each drawn whole on a page of their own
    and linked here with the sketches' parts (kit/sketchParts.blade.php); then the page head, the headline
    block, the icon, and the layouts and the kit's own components, which have no sample. Each component is an <x-kit.part>.
--}}
<x-layouts.reference :title="$group->title()">
    @include('kit.groupHead')

    <section class="mh-kit-part" aria-labelledby="shellsTitle" data-testid="shells">
        <h2 class="mh-kit-part__title" id="shellsTitle">The shells and the approved sketches</h2>
        <p class="mh-kit-part__line">Each shell and each sketch is drawn whole on a page of its own.</p>
        <nav aria-label="The shells" data-testid="shellPages">
            <ul class="nav nav-pills">
                @foreach (['public' => 'Public shell', 'member' => 'Member shell', 'admin' => 'Admin shell'] as $area => $label)
                    <li class="nav-item"><a class="nav-link" href="{{ route('kit.shell', ['area' => $area]) }}">{{ $label }}</a></li>
                @endforeach
            </ul>
        </nav>
        <div data-testid="sketchParts">
            @include('kit.sketchParts')
        </div>
    </section>

    <x-kit.part tag="page-header" testid="pageHead" :usage="['title' => 'the page\'s one h1', 'back' => 'the way back\'s address', 'backLabel' => 'its words', 'slot' => 'the line under the title', 'actions' => 'the page\'s acts, the main one last', 'titleId' => 'the title\'s id', 'part' => 'redrawn in place under this id', 'visuallyHidden' => 'the title heard, not seen']" :pages="['Sign in', 'Events', 'Registrations', 'Roles', 'Documents']" more>
        <p class="mh-kit-part__line">This page's own head is one.</p>
    </x-kit.part>

    <x-kit.part tag="hero" :usage="['title' => 'the headline', 'eyebrow' => 'the small line over it', 'slot' => 'the line under it', 'level' => 'the heading level', 'id' => 'the headline\'s id']" :pages="['Home', 'Member home']">
        <x-hero eyebrow="Classes and events" title="Another sample headline" id="kitHeroTitle" level="3" testid="kitHero">A sample line under it.</x-hero>
    </x-kit.part>

    <x-kit.part tag="icon" :usage="['name' => 'an icon of resources/icons']" :pages="['Hardware', 'Onboarding', 'Teaching', 'Classes', 'People']" more>
        <p class="d-flex flex-wrap gap-3 mb-0"><x-icon name="search" /> <x-icon name="calendar-event" /> <x-icon name="qrcode" /> <x-icon name="inbox" /></p>
    </x-kit.part>

    <x-kit.part tag="layouts.public" own :usage="['title' => 'the page\'s title', 'width' => 'full or reading', 'lead' => 'the headline block', 'head' => 'added to the head', 'signInReturnTo' => 'where a sign-in comes back to']" :pages="['Sign in', 'Events', 'Join', 'Donate', 'Home']" more />
    <x-kit.part tag="layouts.portal" own :usage="['title' => 'the page\'s title', 'width' => 'full or reading', 'lead' => 'the headline block', 'head' => 'added to the head', 'scripts' => 'the page\'s scripts']" :pages="['Teaching', 'Onboarding', 'Store', 'Profile', 'Membership']" more />
    <x-kit.part tag="layouts.admin" own :usage="['title' => 'the page\'s title', 'width' => 'full or reading', 'scripts' => 'the page\'s scripts']" :pages="['Money', 'People', 'Events', 'Roles', 'Hardware']" more />
    <x-kit.part tag="layouts.face" own :usage="['face' => 'the face whose layout it draws', 'title' => 'the page\'s title', 'width' => 'full or reading']" :pages="['Confirm', 'Registration panel']" />
    <x-kit.part tag="layouts.badge" own :usage="['title' => 'the page\'s title', 'close' => 'Close\'s address', 'name' => 'the member\'s name', 'turn' => 'the next code\'s line', 'notice' => 'the badge\'s sentences']" :pages="['Badge']" />
    <x-kit.part tag="layouts.reference" own :usage="['title' => 'the page\'s title', 'width' => 'full or reading']" :pages="['Frontend components']" />
    <x-kit.part tag="layouts.page" own :usage="['title' => 'the page\'s title', 'area' => 'public, member or admin', 'navigation' => 'the area\'s menu', 'heading' => 'the layout\'s title after the brand', 'actions' => 'the header\'s right', 'lead' => 'drawn under the header', 'kept' => 'the page the worker keeps']" :pages="['Every page']" />
    <x-kit.part tag="kit.part" own :usage="['tag' => 'the component, without x-', 'usage' => 'each attribute with its words', 'own' => 'no sample', 'pages' => 'where it stands']" :pages="['Frontend components']" />
    <x-kit.part tag="kit.element" own :usage="['element' => 'the element\'s id']" :pages="['Frontend components']" />
    <x-kit.part tag="kit.where" own :usage="['pages' => 'up to five', 'more' => 'and others']" :pages="['Frontend components']" />
    <x-kit.part tag="kit.link" own :usage="['tag' => 'the component, without x-']" :pages="['Frontend components']" />
</x-layouts.reference>
