<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * A write is answered through FormOutcome (docs/codingStandards.md, Pages). Every route that is not a
 * read is walked, and its controller is read, comments removed, for each rule:
 * - `answer`: it, or a service its constructor takes, names FormOutcome, or it carries `#[AnswersWith]`;
 * - `redirect`: it builds no redirect of its own (a RedirectResponse, the helpers redirect(), back() and
 *   to_route(), the facade Redirect or the Redirector), unless it carries `#[AnswersWith]`, whose page
 *   may be reached by one;
 * - `abort`: it calls no abort(), abort_if() or abort_unless(), and throws no error of HTTP;
 * - `flash`: it flashes nothing to the session.
 * And every class of the frontend is read for the rule `feedback`: no class but FormOutcome writes
 * AdminFeedback (its done(), refused(), sentBack() or keep()).
 *
 * What breaks a rule today is named in {@see NOT_MOVED}, each list in order. A name there that now
 * keeps the rule fails the test, so each list only shrinks.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class WriteAnswersTest extends TestCase
{
    /**
     * The controllers, by their names under App\Http\Controllers, and for `feedback` the classes, by
     * their names under App, that break each rule, each list in order.
     *
     * @var array<string, list<string>>
     */
    private const array NOT_MOVED = [
        'answer' => [
            'Kit\\SaveSampleForm',
            'Kit\\SendInPlaceSample',
            'Kit\\SendPermissionsSample',
            'Kit\\SendRosterSample',
            'Kit\\SendScanSample',
            'Portal\\Teaching\\Practice\\PracticeChangeRequests',
            'Portal\\Teaching\\Practice\\PracticeMarks',
            'Portal\\Teaching\\Practice\\PracticePresses',
            'Public\\Events\\ClearPanelDonation',
            'Public\\Events\\FinishWithEventPurchase',
            'Public\\Events\\MovedPurchaseAgreement',
            'edirectController',
        ],
        'redirect' => [
            'Admin\\Courses\\ChangeCourse',
            'Admin\\Courses\\CreateCourse',
            'Admin\\Events\\ChangeEvent',
            'Admin\\Events\\CorrectTimeEntry',
            'Admin\\Events\\CreateEvent',
            'Kit\\SaveSampleForm',
            'Kit\\SendInPlaceSample',
            'Kit\\SendPermissionsSample',
            'Kit\\SendRosterSample',
            'Kit\\SendScanSample',
            'Portal\\Teaching\\ChangeCourseText',
            'Portal\\Teaching\\Practice\\PracticeChangeRequests',
            'Portal\\Teaching\\Practice\\PracticeMarks',
            'Portal\\Teaching\\Practice\\PracticePresses',
            'Public\\Events\\ApplyEventPurchaseCode',
            'Public\\Events\\ApplyPanelCode',
            'Public\\Events\\ChangeEventPurchaseAddress',
            'Public\\Events\\ClearEventPurchaseDonation',
            'Public\\Events\\ClearPanelDonation',
            'Public\\Events\\FinishEventPurchase',
            'Public\\Events\\FinishWithEventPurchase',
            'Public\\Events\\LetSeatsGo',
            'Public\\Events\\MovedPurchaseAgreement',
            'Public\\Events\\PayForEventPurchase',
            'Public\\Events\\RegisterForEvent',
            'Public\\Events\\RemoveEventPurchaseCode',
            'Public\\Events\\SetEventPurchaseDonation',
            'Public\\Events\\SetPanelDonation',
            'Public\\Events\\SignPurchaseAgreement',
            'Public\\Events\\StartEventPurchase',
            'Public\\Events\\TakeWaitlistSeat',
            'Public\\Registrations\\CancelManagedRegistration',
            'Public\\Waitlist\\LeaveWaitlistPlace',
            'Public\\Waitlist\\TakeOfferedSeat',
            'edirectController',
        ],
        'abort' => [
            'Checkout\\CompleteCheckout',
            'Checkout\\RetryCheckout',
            'Kit\\SendInPlaceSample',
            'Portal\\Teaching\\OfferToTeach',
            'Portal\\Teaching\\Practice\\PracticeMarks',
            'SignIn\\SecondFactor\\AnswerSecondFactorStep',
        ],
        'flash' => [
            'Admin\\Courses\\ChangeCourse',
            'Admin\\Events\\ChangeEvent',
            'Admin\\Events\\CorrectTimeEntry',
            'Kit\\SaveSampleForm',
            'Kit\\SendInPlaceSample',
            'Kit\\SendPermissionsSample',
            'Public\\Events\\ApplyPanelCode',
            'Public\\Events\\ChangeEventPurchaseAddress',
            'Public\\Events\\ClearPanelDonation',
            'Public\\Events\\RegisterForEvent',
            'Public\\Events\\RemovePanelCode',
            'Public\\Events\\SetEventPurchaseDonation',
            'Public\\Events\\SetPanelDonation',
            'Public\\Events\\StartEventPurchase',
        ],
        'feedback' => [
            'Http\\Controllers\\Admin\\Courses\\ChangeCourse',
            'Http\\Controllers\\Admin\\Courses\\CreateCourse',
            'Http\\Controllers\\Admin\\Events\\ChangeEvent',
            'Http\\Controllers\\Admin\\Events\\CorrectTimeEntry',
            'Http\\Controllers\\Admin\\Events\\CreateEvent',
            'Http\\Controllers\\Admin\\Events\\EventPictureInput',
            'Http\\Controllers\\Admin\\Events\\ReissueRegistrantPass',
            'Http\\Controllers\\Kit\\SaveSampleForm',
            'Http\\Controllers\\Kit\\SendInPlaceSample',
            'Http\\Controllers\\Kit\\SendScanSample',
            'Http\\Controllers\\Portal\\Teaching\\ChangeCourseText',
            'Http\\Controllers\\Public\\Events\\RegisterForEvent',
            'Http\\Controllers\\Public\\Events\\SetEventPurchaseDonation',
            'Http\\Controllers\\Public\\Events\\SetPanelDonation',
            'Http\\Controllers\\Public\\Registrations\\OpenRegistrationLink',
            'Http\\Controllers\\Public\\Waitlist\\OpenWaitlistLink',
            'Services\\Admin\\Reauthentications',
            'Services\\Events\\RosterActions',
        ],
    ];

    /** The methods of AdminFeedback that write. */
    private const string WRITES = '(?:done|refused|sentBack|keep)';

    public function test_every_write_is_answered_through_form_outcome(): void
    {
        $found = $this->walk();

        $this->assertGreaterThan(300, count($this->writeControllers()), 'Every route that is not a read is walked.');
        foreach (self::NOT_MOVED as $rule => $notMoved) {
            $sorted = $notMoved;
            sort($sorted);
            $this->assertSame($sorted, array_values(array_unique($notMoved)), "The list {$rule} of NOT_MOVED is in order, each name once.");
            $this->assertSame([], array_values(array_diff($found[$rule], $notMoved)), "Each of these breaks the rule {$rule}: answer through FormOutcome.");
            $this->assertSame([], array_values(array_diff($notMoved, $found[$rule])), "Each of these keeps the rule {$rule} now: take it out of NOT_MOVED.");
        }
    }

    public function test_the_check_finds_a_write_answered_by_hand_and_passes_one_through_form_outcome(): void
    {
        $byHand = <<<'PHP'
            <?php
            /** Answered through FormOutcome, the comment says, which is not read. */
            final readonly class AddPicture
            {
                public function __construct(private AdminFeedback $feedback, private Pictures $pictures) {}

                public function __invoke(Request $request): RedirectResponse
                {
                    if ($request->input('picture') === null) {
                        abort(404);
                    }
                    $this->feedback->done('The picture was added.');
                    $request->session()->flash('_old_input', []);

                    return new RedirectResponse('/back', 303);
                }
            }
            PHP;
        $service = <<<'PHP'
            <?php
            final readonly class Pictures
            {
                public function __construct(private FormOutcome $outcome) {}
            }
            PHP;
        $throughOutcome = <<<'PHP'
            <?php
            final readonly class RemovePicture
            {
                public function __construct(private FormOutcome $outcome) {}

                public function __invoke(Request $request): RedirectResponse
                {
                    return $this->outcome->done($request, '/back', 'The picture was removed.');
                }
            }
            PHP;
        $page = <<<'PHP'
            <?php
            #[AnswersWith(PageReason::ShownOnce)]
            final readonly class ReplaceKey
            {
                public function __invoke(Request $request): RedirectResponse
                {
                    return redirect('/shown');
                }
            }
            PHP;

        $this->assertSame(['answer', 'redirect', 'abort', 'flash'], $this->faults($this->code($byHand), []));
        $this->assertSame(['redirect', 'abort', 'flash'], $this->faults($this->code($byHand), [$this->code($service)]), 'A service the constructor takes that names FormOutcome is the one path.');
        $this->assertSame([], $this->faults($this->code($throughOutcome), []));
        $this->assertSame([], $this->faults($this->code($page), []), 'A write that says why it answers with a page may be sent there.');
        $this->assertTrue($this->writesFeedback($this->code($byHand)));
        $this->assertFalse($this->writesFeedback($this->code('<?php $notice = app(AdminFeedback::class)->notice();')), 'Reading what was kept is not writing it.');
        $this->assertTrue($this->writesFeedback($this->code('<?php app(\App\Services\Admin\AdminFeedback::class)->refused($refusal);')));
    }

    /**
     * The names that break each rule, each list in order.
     *
     * @return array<string, list<string>>
     */
    private function walk(): array
    {
        $found = array_fill_keys(array_keys(self::NOT_MOVED), []);
        foreach ($this->writeControllers() as $class) {
            $reflection = new \ReflectionClass($class);
            $dependencies = [];
            foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
                $type = $parameter->getType();
                $taken = $type instanceof \ReflectionNamedType ? $type->getName() : '';
                if (str_starts_with($taken, 'App\\') && ! str_starts_with($taken, 'App\\ApiClient\\') && class_exists($taken)) {
                    $dependencies[] = $this->code((string) file_get_contents((string) (new \ReflectionClass($taken))->getFileName()));
                }
            }
            foreach ($this->faults($this->code((string) file_get_contents((string) $reflection->getFileName())), $dependencies) as $rule) {
                $found[$rule][] = substr($class, strlen('App\\Http\\Controllers\\'));
            }
        }
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $file) {
            if (! $file instanceof \SplFileInfo || ! str_ends_with($file->getFilename(), '.php')) {
                continue;
            }
            $name = str_replace('/', '\\', substr($file->getPathname(), strlen(app_path()) + 1, -4));
            if (! str_starts_with($name, 'ApiClient\\') && ! in_array('App\\'.$name, [FormOutcome::class, AdminFeedback::class], true) && $this->writesFeedback($this->code((string) file_get_contents($file->getPathname())))) {
                $found['feedback'][] = $name;
            }
        }
        foreach ($found as $rule => $names) {
            sort($names);
            $found[$rule] = $names;
        }

        return $found;
    }

    /**
     * The controllers of the routes that are not reads, each once.
     *
     * @return list<class-string>
     */
    private function writeControllers(): array
    {
        $controllers = [];
        foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
            if (array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) === []) {
                continue;
            }
            $class = $route->getControllerClass();
            if ($class === null || ! class_exists($class)) {
                $this->fail("The write {$route->uri()} has a controller of its own.");
            }
            $controllers[$class] = true;
        }

        return array_keys($controllers);
    }

    /**
     * The rules a controller breaks, in the order of NOT_MOVED.
     *
     * @param  string  $code  The controller's code, as {@see code()} gives it.
     * @param  list<string>  $dependencies  The code of each class of the frontend its constructor takes.
     * @return list<string>
     */
    private function faults(string $code, array $dependencies): array
    {
        $page = preg_match('/#\[ \\\\?(?:App\\\\Support\\\\Admin\\\\)?AnswersWith \(/', $code) === 1;
        $named = static fn (string $code): bool => preg_match('/(?<![\w\\\\])(?:\\\\?App\\\\Services\\\\Admin\\\\)?FormOutcome\b/', $code) === 1;
        $called = '(?<!-> )(?<!\?-> )(?<!:: )(?<!function )';
        $faults = [];
        if (! $page && ! $named($code) && array_filter($dependencies, $named) === []) {
            $faults[] = 'answer';
        }
        if (! $page && preg_match('/new [\w\\\\]*RedirectResponse\b|'.$called.'\b(?:redirect|back|to_route) \(|\bRedirect ::|[\w\\\\]*\bRedirector\b/', $code) === 1) {
            $faults[] = 'redirect';
        }
        if (preg_match('/'.$called.'\babort(?:_if|_unless)? \(|throw new [\w\\\\]*HttpException\b/', $code) === 1) {
            $faults[] = 'abort';
        }
        if (preg_match('/-> (?:flash|flashOnly|flashExcept|flashInput|reflash|withInput|withErrors) \(/', $code) === 1) {
            $faults[] = 'flash';
        }

        return $faults;
    }

    /**
     * Whether a class writes AdminFeedback: calls a method that writes on a value it takes as one, or on
     * one the container gives it.
     *
     * @param  string  $code  The class's code, as {@see code()} gives it.
     */
    private function writesFeedback(string $code): bool
    {
        preg_match_all('/\bAdminFeedback \$(\w+)/', $code, $held);
        foreach ($held[1] as $name) {
            if (preg_match('/\$(?:this -> )?'.$name.' -> '.self::WRITES.' \(/', $code) === 1) {
                return true;
            }
        }

        return preg_match('/\b(?:app|resolve) \( [\w\\\\]*AdminFeedback :: class \) -> '.self::WRITES.' \(/', $code) === 1;
    }

    /**
     * A PHP source as the rules read it: its tokens but its comments and its white space, one space
     * between each two.
     *
     * @param  string  $php  The source.
     */
    private function code(string $php): string
    {
        $tokens = array_filter(\PhpToken::tokenize($php), static fn (\PhpToken $token): bool => ! $token->is([T_COMMENT, T_DOC_COMMENT, T_WHITESPACE, T_OPEN_TAG]));

        return implode(' ', array_map(static fn (\PhpToken $token): string => $token->text, $tokens));
    }
}
