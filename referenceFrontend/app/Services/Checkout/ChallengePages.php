<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\ApiClient\CheckoutGuardState;
use App\ApiClient\CheckoutState;
use App\ApiClient\Omitted;
use App\ApiClient\Organization;
use App\ApiClient\Refusal;
use App\Support\Payments\ShownChallenge;
use Illuminate\Http\Request;

/**
 * The check a public paying page draws while public checkout asks one of its caller (docs/design.md
 * SEC-12, SEC-15, SEC-18): every page whose form sends an operation that takes the guard's answer, under
 * {@see PATHS}: the pay link's page, Donate and a donation's page, a joining's page, an event's page, the
 * page a waiting list's link opens, the page a dearer option's code opens and the checkout page, where a payment is tried again. The server gives a challenge only to a caller it will
 * ask; for a caller who is somebody, signed in, it answers that a challenge is asked with none for them,
 * and the page then draws nothing and says nothing of it. The challenge carries what the page draws its
 * widget with, by the challenge plugin's own names, and this frontend names no service: the script's
 * address, the class of the element the widget is drawn into, the script's function that draws a widget
 * into an element and, where it has one, the one that removes it; every other parameter is one of the
 * widget's options, under its own name. The kit's widget mechanism (`public/assets/widgets.js`) loads the
 * script once a page and draws the widget into its element, on a page of its own or in the dialog, and
 * `public/assets/challenge.js` writes what it answers. The press sends the challenge's id, a full stop
 * and the token the widget gave, in the field {@see FIELD}.
 *
 * The page's content security policy allows the script's host, over HTTPS, for scripts and frames, on
 * those pages alone and only on an answer for a caller who is asked one ({@see policyFor()}); the
 * visitor's home and an event's page, which open an event's panel in the dialog, allow it the same way
 * ({@see allowFor()}). A script address that is not an https address of a host's name, with no port, user
 * or fragment, or a class, a function or a parameter name not of its form, is not drawn, and the page then
 * says what it says where no check can be drawn.
 */
final class ChallengePages
{
    /** The field the press sends the answer in. */
    public const string FIELD = 'challengeAnswer';

    /** The longest answer sent; a longer one is not sent, and the server then asks the check again. */
    public const int ANSWER_MAX_LENGTH = 4000;

    /** The request attribute the allowed host is kept under for the one answer. */
    public const string ATTRIBUTE = 'mh.challengeHost';

    /** The paths of the paying pages whose answers may allow a check's host. */
    public const array PATHS = ['/', 'pay/*', 'donate', 'donate/*', 'join/purchases/*', 'events/*', 'waitlist/*', 'optionPayment/*', 'checkout/*'];

    /** The parameter that names the widget's script. */
    public const string SCRIPT_PARAMETER = 'scriptUrl';

    /** The parameter that names the class of the element the widget is drawn into. */
    public const string CLASS_PARAMETER = 'widgetClass';

    /** The parameter that names the script's function that draws a widget into an element. */
    public const string RENDER_PARAMETER = 'renderFunction';

    /** The parameter that names the script's function that removes a widget, where it has one. */
    public const string REMOVE_PARAMETER = 'removeFunction';

    /** The options the kit's widget mechanism gives the widget itself, which no parameter may take. */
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
     * The check to draw on a paying page, where public checkout asks one of this caller and the server gave
     * one this page can draw; the answer to this request then allows the widget's host. Null otherwise.
     *
     * @param  Request  $request  The page's request.
     * @param  CheckoutState|Refusal|null  $guard  How public checkout stands, as `readCheckoutState` answered; null where it was not read.
     */
    public static function shown(Request $request, CheckoutState|Refusal|null $guard): ?ShownChallenge
    {
        if (! $guard instanceof CheckoutState || $guard->state !== CheckoutGuardState::Challenged || $guard->challenge === null || ! $request->is(...self::PATHS)) {
            return null;
        }
        $parameters = $guard->challenge->parameters;
        $script = $parameters[self::SCRIPT_PARAMETER] ?? '';
        $host = self::hostOf($script);
        $class = $parameters[self::CLASS_PARAMETER] ?? '';
        $render = $parameters[self::RENDER_PARAMETER] ?? '';
        $remove = $parameters[self::REMOVE_PARAMETER] ?? null;
        if ($host === null || preg_match(self::WIDGET_CLASS, $class) !== 1 || preg_match(self::FUNCTION, $render) !== 1 || ($remove !== null && preg_match(self::FUNCTION, $remove) !== 1)
            || str_contains($guard->challenge->challengeId, '.') || trim($guard->challenge->challengeId) === '') {
            return null;
        }
        $options = [];
        foreach ($parameters as $name => $value) {
            if (in_array($name, [self::SCRIPT_PARAMETER, self::CLASS_PARAMETER, self::RENDER_PARAMETER, self::REMOVE_PARAMETER], true)) {
                continue;
            }
            if (preg_match(self::NAME, $name) !== 1 || in_array($name, self::OWN_OPTIONS, true) || strlen($value) > self::VALUE_MAX_LENGTH) {
                return null;
            }
            $options[$name] = $value;
        }
        $request->attributes->set(self::ATTRIBUTE, $host);

        return new ShownChallenge($guard->challenge->challengeId, $script, $class, $render, $remove, $options);
    }

    /**
     * Whether public checkout asks this caller a check now, as the organization's answer says it, which
     * every page reads already: a page reads the challenge only then, so while no challenge is asked, as
     * on every site with no challenge plugin in use, it makes no call for one.
     *
     * @param  ?Organization  $organization  The organization as readOrganization answered this request; null where it could not be read.
     */
    public static function asked(?Organization $organization): bool
    {
        return $organization?->checkoutChallengeRequired === true;
    }

    /**
     * Allow the widget's host on the answer to a page that can open a paying panel in the dialog (the
     * visitor's home, an event's page), where public checkout asks a check of this caller that a page can
     * draw: the dialog's widget is drawn by this page's script, under this page's policy. Nothing otherwise.
     *
     * @param  Request  $request  The page's request.
     * @param  CheckoutState|Refusal|null  $guard  How public checkout stands for this caller; null where it was not read.
     */
    public static function allowFor(Request $request, CheckoutState|Refusal|null $guard): void
    {
        self::shown($request, $guard);
    }

    /**
     * The words a paying page says for how public checkout stands, where it draws no check: paused, or
     * asking this caller a check this page cannot draw. Null where it says nothing, as for a caller who is
     * asked none.
     *
     * @param  CheckoutState|Refusal|null  $guard  How public checkout stands; null where it was not read.
     * @param  ?ShownChallenge  $challenge  The check the page draws, where it draws one.
     */
    public static function words(CheckoutState|Refusal|null $guard, ?ShownChallenge $challenge): ?string
    {
        return match (true) {
            ! $guard instanceof CheckoutState, $challenge !== null => null,
            $guard->state === CheckoutGuardState::Paused => CheckoutWords::PAUSED,
            $guard->state === CheckoutGuardState::Challenged && $guard->challenge !== null => CheckoutWords::CHALLENGED,
            default => null,
        };
    }

    /**
     * The answer a press sent, as the server takes it; omitted where none was sent, or it is longer than
     * the server takes, and the server then asks the check again.
     *
     * @param  Request  $request  The press.
     */
    public static function answer(Request $request): string|Omitted
    {
        $sent = $request->request->get(self::FIELD);

        return is_string($sent) && trim($sent) !== '' && strlen($sent) <= self::ANSWER_MAX_LENGTH ? $sent : Omitted::Field;
    }

    /**
     * The policy for the answer to a request: the policy it carries otherwise, with the widget's host
     * added for scripts and frames where the answer draws a check, and as it is for any other answer.
     *
     * @param  Request  $request  The request answered.
     * @param  string  $policy  The policy it carries otherwise: the strict one, or a checkout page's.
     */
    public static function policyFor(Request $request, string $policy): string
    {
        $host = $request->attributes->get(self::ATTRIBUTE);
        if (! is_string($host) || preg_match(self::HOST, $host) !== 1 || ! $request->is(...self::PATHS)) {
            return $policy;
        }
        $origin = 'https://'.$host;
        $framed = str_contains($policy, 'frame-src ');
        $directives = [];
        foreach (array_map(trim(...), explode(';', $policy)) as $directive) {
            $name = strtok($directive, ' ');
            $directives[] = $name === 'script-src' || $name === 'frame-src' ? $directive.' '.$origin : $directive;
            if ($name === 'script-src' && ! $framed) {
                $directives[] = "frame-src 'self' ".$origin;
            }
        }

        return implode('; ', $directives);
    }

    /**
     * The host of a script's address, where it is an https address of a host's name with no port, user or
     * fragment; null otherwise. A query is kept, since a service's script may be asked for a way of
     * drawing.
     *
     * @param  string  $address  The address.
     */
    private static function hostOf(string $address): ?string
    {
        $parts = parse_url($address);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['port']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return null;
        }
        $host = $parts['host'] ?? '';

        return strlen($host) <= 253 && preg_match(self::HOST, $host) === 1 && preg_match('/^[\x21-\x7E]+\z/', $address) === 1 ? $host : null;
    }
}
