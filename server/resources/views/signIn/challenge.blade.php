{{--
    The check a sign-in page draws while its step asks one of its caller (App\Services\SignInPages\SignInPageChallenges,
    docs/design.md SEC-15): the element the check's widget is drawn into, of the class the challenge names,
    with the challenge's id, the script's address, its function that draws a widget and the widget's
    options as JSON, and the pages' script that draws it (public/assets/signIn/challenge.js). Each form of
    the step sends the answer in its hidden field (signIn.challengeField), and its button, drawn switched
    off, is switched on once the widget answers. With script off the page says the check needs JavaScript.
    Where the check cannot be drawn, the page says so. Every value came from the challenge plugin, so each
    is escaped. `$challenge` is the PageChallenge, or null where the step asks none, and nothing is drawn.
--}}
@if (($challenge ?? null) !== null)
    @if ($challenge->drawn())
        <div class="mb-3" data-testid="challenge">
            <div class="{{ $challenge->widgetClass }}" data-mh-challenge="{{ $challenge->challengeId }}" data-mh-widget-script="{{ $challenge->scriptUrl }}" data-mh-widget-render="{{ $challenge->renderFunction }}" data-mh-widget-options="{{ $challenge->optionsJson() }}" data-testid="challengeWidget"></div>
            <p class="mh-sign-in-muted" data-testid="challengeHint">Complete the check above, and you can then go on. If no check shows, <a href="{{ request()->getPathInfo() }}">load this page again</a>.</p>
            <p role="alert" data-mh-challenge-problem hidden data-testid="challengeProblem">The check could not be shown. Load the page again to try once more.</p>
            <noscript><p data-testid="challengeNoScript">This check needs JavaScript. Turn it on in your browser to go on here.</p></noscript>
        </div>
        <script src="{{ \App\Support\SignInPages\PageChallenge::script() }}" defer></script>
    @else
        <p role="alert" data-testid="challengeUnavailable">The check that you are a person cannot be shown just now, so you can't go on here. Try again later.</p>
    @endif
@endif
