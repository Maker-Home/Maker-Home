<?php

declare(strict_types=1);

namespace Plugins\Square\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The plugin's own checkout script, run as a browser runs it, with Square's payment form faked as its
 * reference gives it (checkoutScriptRunner.js): the verification details it sends tokenize for a charge
 * and for a card saved with no charge, what it hands back, and how it tells each of Square's answers. A
 * refusal about the card names the card's field in Square's words; any other refusal says the payment
 * form could not start and writes Square's own error to the console. No other test reaches the script,
 * since the browser tests drive the development payment plugin's; this one needs Node.js, and is skipped,
 * saying so, where the machine has none.
 */
final class CheckoutScriptTest extends TestCase
{
    /** What the page says when Square's form refuses the request itself. */
    private const string NOT_STARTED = 'The payment form could not start, so nothing was sent. Load this page again to try again, or go back.';

    /** The settings a checkout that charges gives the script. */
    private const array CHARGE = ['applicationId' => 'sandbox-sq0idb-RecordedApplication01', 'locationId' => 'LMAIN0001ONLINE', 'amount' => '25.00', 'currency' => 'USD', 'intent' => 'CHARGE', 'saveMethod' => false, 'checkout' => 'sqco_sampleCheckout'];

    /**
     * A charge sends the verification square requires with an empty billing contact and hands back the token.
     */
    public function test_a_charge_sends_the_verification_square_requires_with_an_empty_billing_contact_and_hands_back_the_token(): void
    {
        $ran = self::ran(['settings' => self::CHARGE, 'tokenized' => ['status' => 'OK', 'token' => 'cnon:sample-token']]);

        $this->assertEquals((object) ['billingContact' => new \stdClass, 'intent' => 'CHARGE', 'customerInitiated' => true, 'sellerKeyedIn' => false, 'amount' => '25.00', 'currencyCode' => 'USD'], $ran->details);
        $this->assertEquals((object) ['sourceId' => 'cnon:sample-token', 'checkout' => 'sqco_sampleCheckout'], $ran->entry);
        $this->assertSame([], $ran->logged);
    }

    /**
     * A card saved with no charge sends no amount.
     */
    public function test_a_card_saved_with_no_charge_sends_no_amount(): void
    {
        $ran = self::ran(['settings' => [...self::CHARGE, 'amount' => '0.00', 'intent' => 'STORE', 'saveMethod' => true], 'tokenized' => ['status' => 'OK', 'token' => 'cnon:sample-token']]);

        $this->assertEquals((object) ['billingContact' => new \stdClass, 'intent' => 'STORE', 'customerInitiated' => true, 'sellerKeyedIn' => false], $ran->details);
        $this->assertNotNull($ran->entry);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function cardRefusals(): array
    {
        return [
            'the number and the code' => [['status' => 'Invalid', 'errors' => [['type' => 'VALIDATION_ERROR', 'field' => 'cardNumber', 'message' => 'Card number is not valid'], ['type' => 'VALIDATION_ERROR', 'field' => 'cvv', 'message' => 'CVV is not valid']]], 'Check the card number and the security code and try again.'],
            'the date' => [['status' => 'Invalid', 'errors' => [['type' => 'VALIDATION_ERROR', 'field' => 'expirationDate', 'message' => 'Expiration date is not valid']]], 'Check the expiry date and try again.'],
            'the postal code' => [['status' => 'Invalid', 'errors' => [['type' => 'VALIDATION_ERROR', 'field' => 'postalCode', 'message' => 'Postal code is not valid']]], 'Check the postal code and try again.'],
            'nothing named' => [['status' => 'Invalid', 'errors' => []], 'The card could not be read. Check it and try again.'],
        ];
    }

    /**
     * A refusal about the card names what is wrong with it and writes nothing to the console.
     *
     * @param  array<string, mixed>  $tokenized  Square's answer.
     * @param  string  $words  What the page says.
     */
    #[DataProvider('cardRefusals')]
    public function test_a_refusal_about_the_card_names_what_is_wrong_with_it_and_writes_nothing_to_the_console(array $tokenized, string $words): void
    {
        $ran = self::ran(['settings' => self::CHARGE, 'tokenized' => $tokenized]);

        $this->assertSame([null, $words, []], [$ran->entry, $ran->refused, $ran->logged]);
    }

    /**
     * A refusal of the request itself says the form could not start and writes square s error to the console.
     */
    public function test_a_refusal_of_the_request_itself_says_the_form_could_not_start_and_writes_square_s_error_to_the_console(): void
    {
        $error = ['type' => 'VALIDATION_ERROR', 'field' => 'verificationDetails.billingContact', 'message' => 'verificationDetails.billingContact is required and must be a(n) object.'];

        $ran = self::ran(['settings' => self::CHARGE, 'tokenized' => ['status' => 'Invalid', 'errors' => [$error]]]);

        $this->assertSame([null, self::NOT_STARTED], [$ran->entry, $ran->refused]);
        $this->assertCount(1, $ran->logged);
        $this->assertStringContainsString((string) json_encode([$error], JSON_UNESCAPED_SLASHES), $ran->logged[0], 'Square\'s own error is written whole, to be seen.');
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function formsNotStarted(): array
    {
        return [
            'tokenize throws' => [['tokenized' => null], 'The form is not ready.'],
            'the form answers an error with none named' => [['tokenized' => ['status' => 'Error']], 'Square answered Error with no error.'],
            'the card fields could not be set up' => [['tokenized' => ['status' => 'OK', 'token' => 'cnon:never'], 'cardFails' => true], 'The form could not be set up.'],
            'pressed before the fields were mounted' => [['tokenized' => ['status' => 'OK', 'token' => 'cnon:never'], 'submitFirst' => true], 'not mounted'],
        ];
    }

    /**
     * A form that does not start is told so and its error is written to the console.
     *
     * @param  array<string, mixed>  $case  How Square's form answers.
     * @param  string  $logged  What the console is given.
     */
    #[DataProvider('formsNotStarted')]
    public function test_a_form_that_does_not_start_is_told_so_and_its_error_is_written_to_the_console(array $case, string $logged): void
    {
        $ran = self::ran(['settings' => self::CHARGE, ...$case]);

        $this->assertSame([null, self::NOT_STARTED], [$ran->entry, $ran->refused]);
        $this->assertCount(1, $ran->logged);
        $this->assertStringContainsString($logged, $ran->logged[0]);
    }

    /**
     * The script run once with Square's form faked as the case says.
     *
     * @param  array<string, mixed>  $case  The case.
     * @return object{details: mixed, entry: mixed, refused: ?string, logged: list<string>}
     */
    private static function ran(array $case): object
    {
        $node = (new ExecutableFinder)->find('node');
        if ($node === null) {
            self::markTestSkipped('This machine has no Node.js, so the checkout script is not run.');
        }
        $process = new Process([$node, __DIR__.'/checkoutScriptRunner.js', dirname(__DIR__).'/checkout.js', (string) json_encode($case)]);
        $process->mustRun();
        $ran = json_decode(trim($process->getOutput()), false, 16, JSON_THROW_ON_ERROR);
        self::assertIsObject($ran);

        /** @var object{details: mixed, entry: mixed, refused: ?string, logged: list<string>} $ran */
        return $ran;
    }
}
