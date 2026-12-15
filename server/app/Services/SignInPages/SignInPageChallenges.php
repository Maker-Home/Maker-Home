<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Http\Resources\Challenges\Challenge;
use App\Support\SignInPages\PageChallenge;
use Illuminate\Http\Request;

/**
 * The check the server's own sign-in pages draw (docs/design.md SEC-15, SEC-18), on the sign-in page's
 * password form, the pages that ask for an emailed link or a reset link, the page that sets a new
 * password from a link and the second factor's step of a sign-in or a link: wherever the step asks one of
 * its caller ({@see SignInChallenges}), as a first-party frontend's sign-in pages draw it. The challenge
 * carries what the page draws its widget with, by the challenge plugin's own names: the script's address,
 * the class of the element the widget is drawn into, the script's function that draws a widget into an
 * element and, where it has one, the one that removes it; every other parameter is one of the widget's
 * options, under its own name. The pages' script (`public/assets/signIn/challenge.js`) loads the widget's
 * script and writes the challenge's id, a full stop and the token the widget gives into the form.
 *
 * The page's content security policy allows the script's host, over HTTPS, for scripts and frames, only
 * on the answer of a page that draws the check ({@see policyFor()}). A script address that is not an https
 * address of a host's name, with no port, user or fragment, or a class, a function or a parameter name not
 * of its form, is not drawn, and the page then says that the check cannot be shown.
 */
final readonly class SignInPageChallenges
{
    /** The request attribute the allowed host is kept under for the one answer. */
    public const string ATTRIBUTE = 'mh.challengeHost';

    /** The parameter that names the widget's script. */
    private const string SCRIPT_PARAMETER = 'scriptUrl';

    /** The parameter that names the class of the element the widget is drawn into. */
    private const string CLASS_PARAMETER = 'widgetClass';

    /** The parameter that names the script's function that draws a widget into an element. */
    private const string RENDER_PARAMETER = 'renderFunction';

    /** The parameter that names the script's function that removes a widget, where it has one. */
    private const string REMOVE_PARAMETER = 'removeFunction';

    /** The options the pages' script gives the widget itself, which no parameter may take. */
    private const array OWN_OPTIONS = ['callback', 'expired-callback', 'error-callback'];

    /** What a script's function must be: names of letters, digits, `_` and `$` joined by dots. */
    private const string FUNCTION = '/^[A-Za-z_$][A-Za-z0-9_$]{0,39}(?:\.[A-Za-z_$][A-Za-z0-9_$]{0,39}){0,3}\z/';

    /** What a host must be: labels of letters, digits and hyphens joined by dots, the last beginning with a letter. */
    private const string HOST = '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/';

    /** What a parameter's name must be to be an option: a letter, then letters and digits. */
    private const string NAME = '/^[A-Za-z][A-Za-z0-9]{0,39}\z/';

    /** What the widget's class must be. */
    private const string WIDGET_CLASS = '/^[a-z][a-z0-9_-]{0,63}\z/';

    /** The longest value of a parameter drawn. */
    private const int VALUE_MAX_LENGTH = 1000;

    /**
     * @param  SignInChallenges  $challenges  Whether the step asks a check, and the challenge.
     */
    public function __construct(private SignInChallenges $challenges) {}

    /**
     * The check a page draws for this request: null where the step asks none; one that cannot be drawn
     * where no challenge can be issued or it is not of its form; otherwise the challenge, and the answer to
     * this request then allows the widget's host.
     *
     * @param  Request  $request  The page's request.
     */
    public function for(Request $request): ?PageChallenge
    {
        if (! $this->challenges->asks($request)) {
            return null;
        }
        $challenge = $this->challenges->issue($request);
        if (! $challenge instanceof Challenge) {
            return PageChallenge::none();
        }
        $parameters = $challenge->parameters;
        $script = $parameters[self::SCRIPT_PARAMETER] ?? '';
        $host = self::hostOf($script);
        $class = $parameters[self::CLASS_PARAMETER] ?? '';
        $render = $parameters[self::RENDER_PARAMETER] ?? '';
        $remove = $parameters[self::REMOVE_PARAMETER] ?? null;
        if ($host === null || preg_match(self::WIDGET_CLASS, $class) !== 1 || preg_match(self::FUNCTION, $render) !== 1 || ($remove !== null && preg_match(self::FUNCTION, $remove) !== 1)
            || str_contains($challenge->challengeId, '.') || trim($challenge->challengeId) === '') {
            return PageChallenge::none();
        }
        $options = [];
        foreach ($parameters as $name => $value) {
            if (in_array($name, [self::SCRIPT_PARAMETER, self::CLASS_PARAMETER, self::RENDER_PARAMETER, self::REMOVE_PARAMETER], true)) {
                continue;
            }
            if (preg_match(self::NAME, $name) !== 1 || in_array($name, self::OWN_OPTIONS, true) || strlen($value) > self::VALUE_MAX_LENGTH) {
                return PageChallenge::none();
            }
            $options[$name] = $value;
        }
        $request->attributes->set(self::ATTRIBUTE, $host);

        return new PageChallenge($challenge->challengeId, $script, $class, $render, $remove, $options);
    }

    /**
     * The policy for the answer to a request: the pages' policy, with the widget's host added for scripts
     * and frames where the answer draws a check, and as it is for any other answer.
     *
     * @param  Request  $request  The request answered.
     * @param  string  $policy  The pages' policy.
     */
    public static function policyFor(Request $request, string $policy): string
    {
        $host = $request->attributes->get(self::ATTRIBUTE);
        if (! is_string($host) || preg_match(self::HOST, $host) !== 1) {
            return $policy;
        }
        $origin = 'https://'.$host;
        $directives = [];
        foreach (array_map(trim(...), explode(';', $policy)) as $directive) {
            $name = strtok($directive, ' ');
            $directives[] = $name === 'script-src' ? $directive.' '.$origin : $directive;
            if ($name === 'script-src') {
                $directives[] = 'frame-src '.$origin;
            }
        }

        return implode('; ', $directives);
    }

    /**
     * The host of a script's address, where it is an https address of a host's name with no port, user or
     * fragment; null otherwise. A query is kept, since a service's script may be asked for a way of drawing.
     *
     * @param  string  $url  The address.
     */
    private static function hostOf(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['port']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return null;
        }
        $host = $parts['host'] ?? '';

        return strlen($host) <= 253 && preg_match(self::HOST, $host) === 1 && preg_match('/^[\x21-\x7E]+\z/', $url) === 1 ? $host : null;
    }
}
