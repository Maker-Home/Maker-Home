{{--
    The check a public page draws in its form while a challenge plugin is on and the check is asked of its
    caller (App\Services\Checkout\ChallengePages, docs/design.md SEC-12, SEC-15): a paying page's, and a
    sign-in page's. The one hidden field the answer is sent in, and the element the check's widget is drawn
    into, of the class the challenge names, which declares the widget to the kit's widget mechanism
    (data-mh-widget, public/assets/widgets.js): the script's address, its function that draws a widget and
    the one that removes it, and the widget's options as JSON. The page shell loads that mechanism and
    public/assets/challenge.js on an answer that allows the check's host, so the widget is drawn on a page
    of its own and in the dialog alike, and drawn again when a part holding it is drawn again in place.
    challenge.js writes the challenge's id, a full stop and the token the widget gives into the field
    marked with that id, and lets the form's button, marked data-mh-challenge-send with that id and drawn
    disabled, be pressed once there is one. `press` names that button in the hint, and `purpose` says what
    the check is for where script is off: with script off the page says the check needs JavaScript. Every
    value came from the API, so each is escaped.
--}}
@props(['challenge', 'press' => 'Pay', 'purpose' => 'pay'])
<div class="mb-3" data-testid="challenge">
    <input type="hidden" name="{{ \App\Services\Checkout\ChallengePages::FIELD }}" value="" data-mh-challenge-answer="{{ $challenge->challengeId }}">
    <div class="{{ $challenge->widgetClass }}" data-mh-challenge="{{ $challenge->challengeId }}" data-mh-widget data-mh-widget-script="{{ $challenge->scriptUrl }}" data-mh-widget-render="{{ $challenge->renderFunction }}"@if ($challenge->removeFunction !== null) data-mh-widget-remove="{{ $challenge->removeFunction }}"@endif data-mh-widget-options="{{ $challenge->optionsJson() }}" data-testid="challengeWidget"></div>
    <p class="form-hint mb-0" data-mh-challenge-hint data-testid="challengeHint">Complete the check above, and {{ $press }} can then be pressed. If no check shows, <a href="{{ request()->getPathInfo() }}">load this page again</a>.</p>
    <p class="text-danger mb-0 d-none" data-mh-challenge-problem data-testid="challengeProblem">The check could not be shown. Load the page again to try once more.</p>
    <noscript><p class="text-danger mb-0" data-testid="challengeNoScript">This check needs JavaScript. Turn it on in your browser to {{ $purpose }} here.</p></noscript>
</div>
