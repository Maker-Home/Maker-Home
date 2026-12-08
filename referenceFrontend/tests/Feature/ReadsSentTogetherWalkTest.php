<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Admin\BillingSwitch\ListShadowCharges;
use App\Http\Controllers\Admin\ClassReviews\ListClassReviews;
use App\Http\Controllers\Admin\Clients\ShowClient;
use App\Http\Controllers\Admin\InstructorPay\ShowInstructorPayments;
use App\Http\Controllers\Admin\Log\ListLogEntries;
use App\Http\Controllers\Admin\Messages\ListMessages;
use App\Http\Controllers\Admin\Money\Billing\ListBillingRuns;
use App\Http\Controllers\Admin\Money\Billing\ListUpcomingRenewals;
use App\Http\Controllers\Admin\Money\Recovery\ListRecoveryCases;
use App\Http\Controllers\Admin\Violations\ListViolations;
use App\Http\Controllers\Portal\Membership\ShowPlanChangeCharge;
use App\Http\Controllers\Portal\Payments\ShowCharge;
use App\Http\Controllers\Portal\SignInSecurity\ShowSignInSecurity;
use App\Http\Controllers\Portal\Store\ShowStoreCharge;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PageReadWalk;
use Tests\TestCase;

/**
 * Every page sends the reads that do not depend on each other together (docs/codingStandards.md, Pages: a
 * page that needs several answers asks for them at once), and the check of it runs again on every change.
 * Every page the frontend declares is read by a person signed in who holds every permission, against an
 * API that answers each call with a sample success ({@see PageReadWalk}), and no page may send two reads
 * alone, one after the other, where the second carries nothing the first answered. The read of who is
 * calling goes first, alone, on every page of the admin screens and the portal, whose frames draw it, and a
 * read after it is the page's first round.
 *
 * The pages whose reads must wait in turn for a reason the sample answers cannot show are listed in
 * {@see WAIT_IN_TURN}, each with its reason. Every entry must still be reached, so the list only shrinks.
 *
 * It holds a rule over the whole code, so it is in the group rules, which `mh test rules` runs before
 * every change is landed.
 */
#[Group('rules')]
final class ReadsSentTogetherWalkTest extends TestCase
{
    use PageReadWalk;

    /** Why a list waits on its bar: the list is read once the bar has checked the view its address names, and the bar draws the days of a range, or the classes of its choices, from today in the organization's time zone, so it waits on the organization. */
    private const string AFTER_THE_BAR = 'The list is read once its bar has checked the view the address names, and the bar counts its days from today in the organization\'s time zone, so the bar waits on the organization and the list on the bar.';

    /**
     * The pages that send reads alone in turn, each with why each waits on the one before.
     *
     * @var array<class-string, string>
     */
    private const array WAIT_IN_TURN = [
        ListLogEntries::class => 'The range of days it lists is read in the organization\'s time zone, so the list waits on the organization.',
        ListBillingRuns::class => 'The range of days it lists is read in the organization\'s time zone, so the list waits on the organization.',
        ListUpcomingRenewals::class => 'The range of days it lists is read in the organization\'s time zone, so the list waits on the organization.',
        ShowCharge::class => 'It reads the charge again, a moment apart, until the charge settles: each read waits on the answer before it.',
        ShowPlanChangeCharge::class => 'It reads the charge again, a moment apart, until the charge settles: each read waits on the answer before it.',
        ShowStoreCharge::class => 'It reads the charge again, a moment apart, until the charge settles: each read waits on the answer before it.',
        ListShadowCharges::class => self::AFTER_THE_BAR,
        ListRecoveryCases::class => self::AFTER_THE_BAR,
        ListMessages::class => self::AFTER_THE_BAR,
        ListClassReviews::class => self::AFTER_THE_BAR,
        ShowInstructorPayments::class => self::AFTER_THE_BAR,
        ListViolations::class => self::AFTER_THE_BAR,
        ShowSignInSecurity::class => 'Both of its reads are made only by a first-party frontend, which the request\'s pool does not send, so each goes alone through the client.',
    ];

    /** @var ?array<string, array{controller: string, status: int, calls: list<array{operation: string, path: string, alone: bool, round: ?int, roundSize: int, fromBefore: bool}>, faults: list<string>}> The walk, made once for the class's tests. */
    private static ?array $walked = null;

    public function test_no_page_sends_alone_in_turn_reads_that_could_go_together(): void
    {
        $found = [];
        $reached = [];
        foreach ($this->walked() as $uri => $page) {
            if ($page['faults'] === []) {
                continue;
            }
            if (array_key_exists($page['controller'], self::WAIT_IN_TURN)) {
                $reached[$page['controller']] = true;

                continue;
            }
            $found[] = $page['controller'].' at '.$uri.': '.implode('; ', $page['faults']);
        }

        $this->assertSame([], $found, 'A page asks for the reads that do not depend on each other together, and sends them in one round.');
        $this->assertSame([], $this->readingWhoIsCallingLate(), 'A page of the admin screens or the portal reads who is calling first.');
        $this->assertSame([], array_values(array_diff(array_keys(self::WAIT_IN_TURN), array_keys($reached))), 'Every page listed as waiting in turn still does; one that no longer does is taken off the list.');
        $this->assertGreaterThan(300, count($this->walked()), 'Every page the frontend declares is walked.');
    }

    public function test_a_page_of_one_read_sends_it_with_the_organization_after_who_is_calling(): void
    {
        $page = $this->pageOf(ShowClient::class);

        $this->assertSame(
            [['readCurrentToken', true], ['readOrganization', false], ['readClient', false]],
            array_map(static fn (array $call): array => [$call['operation'], $call['alone']], array_slice($page['calls'], 0, 3)),
            'Who is calling is read first and alone; then the organization the shell draws and the page\'s own read, in one round.',
        );
        $this->assertSame($page['calls'][1]['round'], $page['calls'][2]['round']);
    }

    public function test_the_check_finds_two_reads_alone_in_turn_and_passes_a_read_that_waits_on_the_one_before(): void
    {
        $alone = static fn (string $operation, bool $fromBefore = false): array => ['operation' => $operation, 'path' => 'GET /api/v1/'.$operation, 'alone' => true, 'round' => null, 'roundSize' => 0, 'fromBefore' => $fromBefore];

        $this->assertSame(['readOne, then readTwo'], self::faults([$alone('readCurrentToken'), $alone('readOne'), $alone('readTwo')]));
        $this->assertSame([], self::faults([$alone('readCurrentToken'), $alone('readOne'), $alone('readTwo', true)]));
        $this->assertSame(['readOne, then readCurrentToken'], self::faults([$alone('readOne'), $alone('readCurrentToken'), $alone('readTwo')]));
    }

    /**
     * The pages of the admin screens and the portal that read who is calling after another read, each as
     * its controller at its address.
     *
     * @return list<string>
     */
    private function readingWhoIsCallingLate(): array
    {
        $late = [];
        foreach ($this->walked() as $uri => $page) {
            $operations = array_column($page['calls'], 'operation');
            if (self::drawsWhoIsCalling($page['controller']) && in_array('readCurrentToken', $operations, true) && $operations[0] !== 'readCurrentToken') {
                $late[] = $page['controller'].' at '.$uri;
            }
        }

        return $late;
    }

    /**
     * Whether a page's frame draws who is calling: a page of the admin screens or of the portal.
     *
     * @param  string  $controller  The page's controller.
     */
    private static function drawsWhoIsCalling(string $controller): bool
    {
        return str_starts_with($controller, 'App\\Http\\Controllers\\Admin\\') || str_starts_with($controller, 'App\\Http\\Controllers\\Portal\\');
    }

    /**
     * The walk of every page, made once for the class's tests.
     *
     * @return array<string, array{controller: string, status: int, calls: list<array{operation: string, path: string, alone: bool, round: ?int, roundSize: int, fromBefore: bool}>, faults: list<string>}>
     */
    private function walked(): array
    {
        return self::$walked ??= $this->walkEveryPage();
    }

    /**
     * The first page walked that a controller answers.
     *
     * @param  class-string  $controller  The controller.
     * @return array{controller: string, status: int, calls: list<array{operation: string, path: string, alone: bool, round: ?int, roundSize: int, fromBefore: bool}>, faults: list<string>}
     */
    private function pageOf(string $controller): array
    {
        foreach ($this->walked() as $page) {
            if ($page['controller'] === $controller) {
                return $page;
            }
        }
        $this->fail("No page walked is answered by {$controller}.");
    }
}
