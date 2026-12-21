{{--
    The kit's group Flows (App\Enums\KitGroup::Flows), in the reference's own layout
    (<x-layouts.reference>): the action bar, drawn here as the row it is from 62rem, the code panel in two of its
    states, and the guided tour, drawn on a page of its own and linked here. Each component is an <x-kit.part>.
--}}
<x-layouts.reference :title="$group->title()">
    @include('kit.groupHead')

    <x-kit.part tag="action-bar" :usage="['label' => 'names the bar to a screen reader', 'part' => 'the id of the part a press redraws', 'slot' => 'up to three acts, the middle one primary']" :pages="['Teaching']">
        <div class="mh-kit-samples">
            <div class="mh-kit-sample mh-kit-sample--bar">
                <x-action-bar label="Sample acts" testid="sampleActionBar">
                    <x-button type="button" icon="qrcode">Scan</x-button>
                    <x-button type="button" variant="primary">Start class</x-button>
                    <x-button type="button">Walk-in</x-button>
                </x-action-bar>
            </div>
        </div>
    </x-kit.part>

    <x-kit.part tag="code-panel" :usage="['state' => 'open, paying, used or ended', 'slot' => 'the code', 'minutes' => 'how long it lasts', 'name' => 'who used it', 'steps, used, ended' => 'the page\'s own words', 'newCodeForm, closeForm, letInForm' => 'the forms its buttons send']" :pages="['Teaching']">
        <div class="mh-kit-samples">
            <div class="mh-kit-sample"><x-code-panel :state="\App\Enums\CodePanelState::Used" name="Sample Person" testid="sampleCodeUsed" /></div>
            <div class="mh-kit-sample"><x-code-panel :state="\App\Enums\CodePanelState::Ended" testid="sampleCodeEnded" /></div>
        </div>
    </x-kit.part>

    <x-kit.part tag="tour" testid="tourPartsLink" :usage="['tour' => 'its declaration', 'auto' => 'starts by itself the first time', 'prepare, now' => 'set the page first', 'x-tour.start' => 'the ? button', 'x-tour.offer' => 'tour, href: the notice that offers it', 'x-tour.again' => 'tour, href: ? once it was taken']" :pages="['Teaching']">
        <x-tour.offer :tour="\App\Http\Controllers\Kit\ShowTourParts::tour()" :href="route('kit.tour')">First time here? Take the tour of the sample form.</x-tour.offer>
        <x-button :href="route('kit.tour')">Tour parts</x-button>
    </x-kit.part>
</x-layouts.reference>
