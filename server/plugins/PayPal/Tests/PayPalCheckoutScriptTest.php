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
 * elements' style objects where the browser constructs no stylesheet; and the card fields take the look
 * of the page's own form field, in the dark theme and the light one, read in the page's own color scheme
 * before the mount asks for the light one PayPal's frames are drawn in. Skipped where Node is not installed, as in the containers.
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
     * The card fields take the look of the page's own form field in the dark theme and the light one alike.
     */
    public function test_the_card_fields_take_the_look_of_the_page_s_own_form_field_in_either_theme(): void
    {
        $look = $this->ran()['look'] ?? null;
        $this->assertIsArray($look);
        $shared = ['border-radius' => '6px', 'box-shadow' => 'none', 'font-family' => '"Inter", sans-serif', 'font-size' => '14px', 'font-weight' => '400', 'line-height' => '20px', 'padding' => '8px 12px 8px 12px', 'height' => '44px'];
        $refusedShadow = '0px 0px 0px 1px rgb(214, 57, 57)';

        $this->assertSame([
            'style' => [
                'body' => ['padding' => '0'],
                'input' => ['color' => 'rgb(220, 225, 231)', 'background' => 'rgb(26, 36, 51)', 'border' => '1px solid rgb(56, 70, 89)', ...$shared],
                '::placeholder' => ['color' => 'rgb(150, 160, 175)'],
                ':focus' => ['border' => '1px solid rgb(56, 70, 89)', 'box-shadow' => 'none'],
                '.invalid' => ['color' => 'rgb(255, 120, 120)', 'border' => '1px solid rgb(214, 57, 57)', 'box-shadow' => $refusedShadow],
                ':focus.invalid' => ['border' => '1px solid rgb(214, 57, 57)', 'box-shadow' => $refusedShadow],
            ],
            'colorScheme' => 'light',
            'fieldLeft' => false,
        ], $look['dark'] ?? null, 'The dark theme, read in the page\'s own scheme before the mount asks for the light one.');
        $this->assertSame([
            'style' => [
                'body' => ['padding' => '0'],
                'input' => ['color' => 'rgb(24, 36, 51)', 'background' => 'rgb(255, 255, 255)', 'border' => '1px solid rgb(218, 223, 229)', ...$shared],
                '::placeholder' => ['color' => 'rgb(110, 120, 135)'],
                ':focus' => ['border' => '1px solid rgb(218, 223, 229)', 'box-shadow' => 'none'],
                '.invalid' => ['color' => 'rgb(214, 57, 57)', 'border' => '1px solid rgb(214, 57, 57)', 'box-shadow' => $refusedShadow],
                ':focus.invalid' => ['border' => '1px solid rgb(214, 57, 57)', 'box-shadow' => $refusedShadow],
            ],
            'colorScheme' => 'light',
            'fieldLeft' => false,
        ], $look['light'] ?? null, 'The light theme.');
        $this->assertSame('rgb(21, 31, 44)', $look['clear']['style']['input']['background'] ?? null, 'A transparent field takes the background around the card fields.');
        $this->assertSame(['style' => null, 'colorScheme' => 'light', 'fieldLeft' => false], $look['uncomputed'] ?? null, 'Where no style is computed, PayPal\'s own look is left as it is.');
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
