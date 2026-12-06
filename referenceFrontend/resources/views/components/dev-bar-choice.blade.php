{{--
    Whether the signed-in person has the development bar drawn at the foot of each page (docs/design.md
    section 5.4): a row of Preferences' Advanced (preferences/show.blade.php), "Development bar" with the
    line that says what it is under it, then On and Off, two buttons of one form, the present choice pressed
    (aria-pressed): the person's own, or, where they have none, on where the frontend serves development
    pages and off elsewhere (App\Services\DevBar\DevBarChoice).

    The form posts the button's word to `devBar.choose` (App\Http\Controllers\DevBar\ChooseDevBar), which
    keeps it and comes back to the page it was sent from, so it works with script off. With script it acts
    in place, as the theme does beside it: on Preferences' own page public/assets/parts.js sends it and
    draws again the row (#devBarChoice, the element around the form) and the bar at the foot of the page (#devBar, the
    page shell's); in the modal it is a step (data-mh-step, public/assets/modal.js), so the modal draws
    Preferences again and stays open, and when it closes the account menu's Preferences, its opener, has
    the bar drawn again on the page under it. Classes: .mh-preference and its parts (public/assets/app.css).
--}}
@inject('devBarChoice', 'App\Services\DevBar\DevBarChoice')
@php
    $on = $devBarChoice->shown();
@endphp
<div id="devBarChoice" data-mh-part>
<form method="post" action="{{ route('devBar.choose') }}" {{ $attributes->class(['mh-preference']) }} data-mh-step data-mh-target="devBarChoice devBar" data-testid="devBarChoice">
    @csrf
    <span class="mh-preference__name">
        <span class="mh-preference__label" id="devBarChoiceLabel">Development bar</span>
        <span class="mh-preference__hint" id="devBarChoiceHint">Lists the calls each page makes to the member system, at the foot of the page.</span>
    </span>
    <div class="mh-preference__choices" role="group" aria-labelledby="devBarChoiceLabel" aria-describedby="devBarChoiceHint">
        @foreach ([\App\Services\DevBar\DevBarChoice::ON => ['On', true], \App\Services\DevBar\DevBarChoice::OFF => ['Off', false]] as $word => [$label, $pressed])
            <x-button variant="link" class="mh-preference__choice" :name="\App\Http\Controllers\DevBar\ChooseDevBar::FIELD" :value="$word" :aria-pressed="$pressed === $on ? 'true' : 'false'" :testid="'devBar-'.$word">{{ $label }}</x-button>
        @endforeach
    </div>
</form>
</div>
