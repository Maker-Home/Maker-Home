<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\ProviderIdFields;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Support\Integrations\KeptCallCardCheck;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * How what a payment plugin keeps of a call is read for the card check (docs/design.md PAY-1, R317,
 * INT-9): a form kept whole field by field, with the fields its receiver names as its company's own ids
 * set apart and every other value held to the check alone; any other kept text whole.
 */
final class KeptCallCardCheckTest extends TestCase
{
    /** A receipt id as PayPal writes one, four groups of four digits that pass a card's check. */
    private const string RECEIPT_ID = '3012-5109-3782-6103';

    /** A card network's test number. */
    private const string CARD = '4111 1111 1111 1111';

    public function test_a_receipt_id_in_a_field_the_receiver_names_is_set_apart_and_nowhere_else(): void
    {
        $form = 'txn_id=61E67681CH3238416&receipt_id='.rawurlencode(self::RECEIPT_ID).'&payment_status=Completed';

        $this->assertTrue(KeptCallCardCheck::holds($form, self::form(), self::receiver(null)), 'Without the receiver naming it, the receipt id reads as a card\'s number.');
        $this->assertFalse(KeptCallCardCheck::holds($form, self::form(), self::receiver(['receipt_id'])));
        $this->assertTrue(KeptCallCardCheck::holds('memo='.rawurlencode(self::RECEIPT_ID), self::form(), self::receiver(['receipt_id'])), 'The same digits in another field are held to the check.');
    }

    public function test_a_card_number_in_any_other_field_or_name_is_found_however_the_form_writes_it(): void
    {
        $receiver = self::receiver(['receipt_id']);
        $encoded = implode('', array_map(static fn (string $digit): string => '%'.bin2hex($digit), str_split(str_replace(' ', '', self::CARD))));

        foreach (['invoice='.rawurlencode(self::CARD), 'invoice='.str_replace(' ', '+', self::CARD), 'invoice='.$encoded, rawurlencode(self::CARD).'=1'] as $form) {
            $this->assertTrue(KeptCallCardCheck::holds('receipt_id=1&'.$form, self::form(), $receiver), $form);
        }
    }

    public function test_each_value_is_judged_alone_and_text_that_is_not_a_form_whole(): void
    {
        $split = 'a=4111+1111&b=1111+1111';

        $this->assertFalse(KeptCallCardCheck::holds($split, self::form(), self::receiver(null)), 'A number of one field is never read across into the next.');
        $this->assertTrue(KeptCallCardCheck::holds('receipt_id='.self::RECEIPT_ID, new IncomingWebhook('', 'application/json', [], new \DateTimeImmutable('@1800000000')), self::receiver(['receipt_id'])), 'Only a form is read field by field.');
    }

    public function test_a_receiver_whose_list_cannot_be_had_sets_nothing_apart(): void
    {
        $form = 'receipt_id='.self::RECEIPT_ID;

        $this->assertTrue(KeptCallCardCheck::holds($form, self::form(), self::receiver(new \RuntimeException('broken'))));
    }

    /**
     * A form-encoded call.
     */
    private static function form(): IncomingWebhook
    {
        return new IncomingWebhook('', 'application/x-www-form-urlencoded; charset=windows-1252', [], new \DateTimeImmutable('@1800000000'));
    }

    /**
     * A receiver that names the fields given, names none when given null, or throws what it is given.
     *
     * @param  list<string>|\Throwable|null  $fields  What it answers.
     */
    private static function receiver(array|\Throwable|null $fields): WebhookReceiver
    {
        $answers = new class implements WebhookReceiver
        {
            /**
             * Refuses: the check never verifies a call.
             *
             * @param  IncomingWebhook  $call  The call.
             */
            #[\Override]
            public function verify(IncomingWebhook $call): WebhookVerification
            {
                return WebhookVerification::refused('Not used.');
            }

            /**
             * Keeps nothing: the check is handed what is kept.
             *
             * @param  IncomingWebhook  $call  The call.
             */
            #[\Override]
            public function redact(IncomingWebhook $call): string
            {
                return '';
            }

            /**
             * Refuses: the check never verifies with the sender.
             *
             * @param  IncomingWebhook  $call  The call.
             */
            #[\Override]
            public function verifyWithSender(IncomingWebhook $call): WebhookVerification
            {
                return WebhookVerification::refused('Not used.');
            }

            /**
             * Handles nothing.
             *
             * @param  IncomingWebhook  $call  The call.
             */
            #[\Override]
            public function handle(IncomingWebhook $call): WebhookResult
            {
                return new WebhookResult('Not used.');
            }
        };
        if ($fields === null) {
            return $answers;
        }

        return new readonly class($answers, $fields) implements ProviderIdFields, WebhookReceiver
        {
            /**
             * @param  WebhookReceiver  $inner  What it answers as a receiver.
             * @param  list<string>|\Throwable  $fields  What it names, or throws.
             */
            public function __construct(private WebhookReceiver $inner, private array|\Throwable $fields) {}

            /**
             * The fields it was given, or what it was given to throw.
             *
             * @return list<string>
             */
            #[\Override]
            public function providerIdFields(): array
            {
                if ($this->fields instanceof \Throwable) {
                    throw $this->fields;
                }

                return $this->fields;
            }

            /**
             * Refuses: the check never verifies a call.
             *
             * @param  IncomingWebhook  $call  The call.
             */
            #[\Override]
            public function verify(IncomingWebhook $call): WebhookVerification|Refusal
            {
                return $this->inner->verify($call);
            }

            /**
             * Keeps nothing: the check is handed what is kept.
             *
             * @param  IncomingWebhook  $call  The call.
             */
            #[\Override]
            public function redact(IncomingWebhook $call): string|Refusal
            {
                return $this->inner->redact($call);
            }

            /**
             * Refuses: the check never verifies with the sender.
             *
             * @param  IncomingWebhook  $call  The call.
             */
            #[\Override]
            public function verifyWithSender(IncomingWebhook $call): WebhookVerification|Refusal
            {
                return $this->inner->verifyWithSender($call);
            }

            /**
             * Handles nothing.
             *
             * @param  IncomingWebhook  $call  The call.
             */
            #[\Override]
            public function handle(IncomingWebhook $call): WebhookResult|Refusal
            {
                return $this->inner->handle($call);
            }
        };
    }
}
