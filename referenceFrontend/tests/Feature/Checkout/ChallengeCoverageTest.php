<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Http\Middleware\RequireSignIn;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Every press that sends an operation taking the answer to the check draws the check (docs/design.md
 * SEC-12, SEC-15): every public checkout form and every public step of signing in. The operations are
 * those whose request, as the contract declares it, has the field `challengeAnswer`. Each place in the
 * frontend that sends one either draws `<x-feature::signIn.challenge>`, or a sign-in form's
 * `<x-feature::signIn.check>`, on the page whose form makes the press, and passes the answer on, or is a
 * signed-in person paying, or saving a card, for themselves, whom the guard never asks a check of, which
 * the table below says of each. An operation
 * that takes the answer and is in neither table fails here, so a new one is drawn before it ships, and so
 * does a press that starts a purchase's checkout through the shared start and is open to a visitor.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class ChallengeCoverageTest extends TestCase
{
    /**
     * Each request that takes the answer, with each route whose press sends it after drawing the check,
     * and the view that draws that press's form.
     *
     * @var array<string, array<string, string>>
     */
    private const array DRAWN = [
        'StartCheckoutRequest' => ['payLink.checkouts' => 'public/links/pay.blade.php'],
        'StartPurchaseCheckoutRequest' => [
            'donate.give' => 'public/donate/show.blade.php',
            'donate.checkouts' => 'public/donate/purchase.blade.php',
            'join.checkouts' => 'public/join/purchase.blade.php',
            'sessions.purchase' => 'public/sessions/nonmemberSide.blade.php',
            'sessions.purchaseCheckout' => 'public/sessions/nonmemberSide.blade.php',
            'waitlistLinks.take' => 'public/waitlist/show.blade.php',
            'optionPayment.checkouts' => 'public/registrations/optionPayment.blade.php',
        ],
        'RetryCheckoutRequest' => ['checkout.retries' => 'checkout/show.blade.php'],
        'SavePaymentMethodRequest' => [],
        'ReplacePaymentMethodRequest' => [],
        'SignInWithPasswordRequest' => ['signIn.password' => 'features/signIn/sign-in-form.blade.php'],
        'RequestSignInLinkRequest' => [
            'signIn.linkRequest' => 'signIn/links/linkRequest.blade.php',
            'signIn.reset.send' => 'signIn/links/reset.blade.php',
        ],
        'SetPasswordFromLinkRequest' => ['signIn.newPassword.set' => 'signIn/links/newPassword.blade.php'],
        'AnswerSecondFactorStepRequest' => ['signIn.secondFactor.answer' => 'signIn/secondFactor/step.blade.php'],
    ];

    /**
     * The places that send such a request with an answer they are handed, by the controller that hands it
     * on from the press.
     *
     * @var array<string, string>
     */
    private const array HANDED_ON = [
        'app/Services/SignIn/SignInFlow.php' => 'app/Http/Controllers/SignIn/SignInWithPassword.php',
    ];

    /**
     * The places that send such a request for a person signed in, for themselves alone, which the guard
     * counts against that person and never asks a check of, so they draw none.
     *
     * @var array<string, string>
     */
    private const array OWN_PAYER = [
        'app/Http/Controllers/Portal/Payments/PayWithNewCard.php' => 'a member pays their own invoice',
        'app/Http/Controllers/Portal/Payments/SaveMethod.php' => 'a member saves or replaces their own card',
        'app/Http/Controllers/Portal/Store/SaveCardToBuy.php' => 'a member saves their own card to buy',
        'app/Http/Controllers/Portal/Store/SaveCardToKeep.php' => 'a member saves their own card to keep',
    ];

    public function test_every_operation_that_takes_the_answer_is_drawn_or_said_to_need_none(): void
    {
        $taking = [];
        foreach (glob(base_path('app/ApiClient/*Request.php')) ?: [] as $file) {
            if (str_contains((string) file_get_contents($file), 'string|Omitted $challengeAnswer')) {
                $taking[] = basename($file, '.php');
            }
        }
        sort($taking);
        $named = array_keys(self::DRAWN);
        sort($named);

        $this->assertNotSame([], $taking, 'The contract declares the field on the operations the guard covers.');
        $this->assertSame($named, $taking);
    }

    public function test_each_place_that_sends_such_a_request_passes_the_answer_on_or_is_a_person_paying_for_themselves(): void
    {
        $senders = [];
        foreach ($this->sources() as $path => $source) {
            foreach (array_keys(self::DRAWN) as $request) {
                if (str_contains($source, 'new '.$request.'(')) {
                    $senders[$path] = $source;
                }
            }
        }

        $this->assertNotSame([], $senders);
        foreach ($senders as $path => $source) {
            if (isset(self::OWN_PAYER[$path])) {
                $this->assertStringNotContainsString('ChallengePages::answer(', $source, $path);

                continue;
            }
            if (isset(self::HANDED_ON[$path])) {
                $this->assertStringContainsString('$challengeAnswer', $source, $path.' sends the answer it is handed.');
                $this->assertStringContainsString('ChallengePages::answer($request)', (string) file_get_contents(base_path(self::HANDED_ON[$path])), self::HANDED_ON[$path].' hands the answer on.');

                continue;
            }
            $this->assertStringContainsString('ChallengePages::answer($request)', $source, $path.' passes the answer on.');
        }
        foreach (array_keys(self::OWN_PAYER) as $path) {
            $this->assertArrayHasKey($path, $senders, $path.' still sends such a request.');
        }
    }

    public function test_each_press_that_sends_one_is_made_on_a_page_that_draws_the_check(): void
    {
        $routes = $this->app->make(Router::class)->getRoutes();
        foreach (self::DRAWN as $request => $presses) {
            foreach ($presses as $name => $view) {
                $route = $routes->getByName($name);
                $this->assertNotNull($route, $name);
                $class = $route->getControllerClass();
                if (! is_string($class) || ! class_exists($class)) {
                    $this->fail($name.' names no controller.');
                }
                $controller = (string) file_get_contents((string) (new \ReflectionClass($class))->getFileName());
                $drawn = (string) file_get_contents(resource_path('views/'.$view));

                $this->assertMatchesRegularExpression('/ChallengePages::answer\(\$request\)|PurchaseCheckouts \$checkouts|PayForSessionPurchase \$pay/', $controller, $name.' passes the answer on.');
                $this->assertStringContainsString("route('".$name."'", $drawn, $view.' draws the press of '.$name.'.');
                $this->assertMatchesRegularExpression('/<x-feature::signIn\.(challenge|check) /', $drawn, $view.' draws the check for '.$request.'.');
            }
        }
    }

    public function test_each_press_that_starts_a_purchases_checkout_is_drawn_or_signed_in(): void
    {
        $starters = [];
        foreach ($this->sources() as $path => $source) {
            if (str_starts_with($path, 'app/Http/Controllers/') && preg_match('/PurchaseCheckouts \$checkouts|PayForSessionPurchase \$pay/', $source) === 1) {
                $starters[] = 'App\\'.str_replace('/', '\\', substr($path, 4, -4));
            }
        }
        $drawn = array_merge(...array_values(array_map(array_keys(...), self::DRAWN)));

        $this->assertNotSame([], $starters);
        $routes = $this->app->make(Router::class)->getRoutes()->getRoutes();
        foreach ($starters as $class) {
            $used = array_filter($routes, static fn (Route $route): bool => $route->getControllerClass() === $class);
            $this->assertNotSame([], $used, $class.' answers a press.');
            foreach ($used as $route) {
                $signedIn = in_array(RequireSignIn::ALIAS, $route->gatherMiddleware(), true);
                $this->assertTrue($signedIn || in_array($route->getName(), $drawn, true), $class.' is open to a visitor and draws no check.');
            }
        }
    }

    /**
     * The frontend's own code, by path from its root, the generated client left out.
     *
     * @return array<string, string>
     */
    private function sources(): array
    {
        $sources = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = substr((string) $file, strlen(base_path()) + 1);
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php' && ! str_starts_with($path, 'app/ApiClient/')) {
                $sources[$path] = (string) file_get_contents((string) $file);
            }
        }

        return $sources;
    }
}
