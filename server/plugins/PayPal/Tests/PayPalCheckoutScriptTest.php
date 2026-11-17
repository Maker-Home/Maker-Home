<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The PayPal plugin's checkout script, run under Node in a stand-in of a page and of PayPal's script
 * ({@see CheckoutScriptHarness.js}): closing PayPal's window says so, whether PayPal's script reports it
 * as a cancel, as a cancel and then an error, or as an error alone, and an error with no window closed
 * says PayPal could not start; the style attributes PayPal's script writes in the mount are carried onto
 * the elements' style objects; and each style element the page's policy blocked is adopted as a
 * constructed stylesheet only where every selector begins with the id of an element inside the mount,
 * once that element is there, replaced when its text changes and dropped when it goes, or set on the
 * elements' style objects where the browser constructs no stylesheet. Skipped where Node is not installed,
 * as in the containers.
 */
final class PayPalCheckoutScriptTest extends TestCase
{
    private const string CLOSED = 'The PayPal window was closed, so nothing was charged. You can try again.';

    private const string NOT_STARTED = 'PayPal could not start, so nothing was charged. Load this page again to try again.';

    private const string NUMBER = '#zoid-paypal-card-number-field-uid_1 { display: inline-block; width: 100%; height: 30px; } #zoid-paypal-card-number-field-uid_1 > iframe { width: 100%; }';

    private const string NUMBER_CHANGED = '#zoid-paypal-card-number-field-uid_1 { height: 32px; }';

    private const string NUMBER_NARROW = '@media (max-width: 500px) { #zoid-paypal-card-number-field-uid_1 { height: 40px; } }';

    private const string EXPIRY = '#zoid-paypal-card-expiry-field-uid_2 { height: 30px; }';

    /** @var ?array<string, mixed> What the harness printed, run once for the class. */
    private static ?array $ran = null;

    /**
     * Closing PayPal's window says so however PayPal's script reports it.
     */
    public function test_closing_paypal_s_window_says_so_however_paypal_s_script_reports_it(): void
    {
        $ran = $this->ran();

        foreach (['closed', 'closedThenError', 'closedAsError'] as $case) {
            $this->assertSame(self::CLOSED, $ran[$case] ?? null, $case);
        }
    }

    /**
     * An error with no window closed says PayPal could not start.
     */
    public function test_an_error_with_no_window_closed_says_paypal_could_not_start(): void
    {
        $ran = $this->ran();

        $this->assertSame(self::NOT_STARTED, $ran['error'] ?? null);
        $this->assertSame(self::NOT_STARTED, $ran['closedThenErrorAfterAnotherTry'] ?? null, 'A window closed before the payer tried again says nothing of a later error.');
    }

    /**
     * A blocked style element of the mount's own elements is adopted replaced and dropped and no other is.
     */
    public function test_a_blocked_style_element_of_the_mount_s_own_elements_is_adopted_replaced_and_dropped_and_no_other_is(): void
    {
        $ran = $this->ran();

        $this->assertSame(['height' => '78px'], $ran['carried'] ?? null, 'A style attribute is carried onto the style object.');
        $this->assertTrue($ran['frameUntouched'] ?? false);
        $this->assertSame([self::NUMBER, self::NUMBER_NARROW], $ran['adopted'] ?? null, 'Only texts whose every selector begins with an id inside the mount are adopted, from the mount or the head; one the policy let through is left to itself.');
        $this->assertSame([self::NUMBER, self::NUMBER_NARROW, self::EXPIRY], $ran['adoptedOnceItsElementCame'] ?? null, 'A text naming an element not yet drawn is adopted once it is.');
        $this->assertSame([self::NUMBER_NARROW, self::EXPIRY, self::NUMBER_CHANGED], $ran['adoptedAfterChange'] ?? null, 'A changed text replaces its sheet.');
        $this->assertSame([self::EXPIRY], $ran['adoptedAfterRemoval'] ?? null, 'A removed style element\'s sheet is dropped.');
        $this->assertSame(0, $ran['adoptedAfterMountAgain'] ?? null, 'Drawing the fields again drops every sheet adopted before.');
    }

    /**
     * Without constructed stylesheets the rules of the mount's own ids alone are set on their elements.
     */
    public function test_without_constructed_stylesheets_the_rules_of_the_mount_s_own_ids_alone_are_set_on_their_elements(): void
    {
        $this->assertSame(['width' => '100%', 'height' => '30px !important'], $this->ran()['setWithoutConstructed'] ?? null);
    }

    /**
     * What the harness printed, run once.
     *
     * @return array<string, mixed>
     */
    private function ran(): array
    {
        if (self::$ran === null) {
            $node = (new ExecutableFinder)->find('node');
            if ($node === null) {
                $this->markTestSkipped('Node is not installed here, so the checkout script cannot be run.');
            }
            $process = new Process([$node, __DIR__.'/CheckoutScriptHarness.js', dirname(__DIR__).'/checkout.js']);
            $process->setTimeout(60);
            $process->run();
            $decoded = json_decode($process->getOutput(), true);
            $this->assertIsArray($decoded, 'The harness printed: '.$process->getOutput().$process->getErrorOutput());
            $this->assertArrayNotHasKey('failed', $decoded, (string) json_encode($decoded));
            /** @var array<string, mixed> $decoded */
            self::$ran = $decoded;
        }

        return self::$ran;
    }
}
