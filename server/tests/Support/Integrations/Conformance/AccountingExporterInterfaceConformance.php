<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance;

use App\Contracts\Capabilities\AccountingExporterInterface;
use App\Contracts\Capabilities\AccountingLine;
use App\Contracts\Capabilities\AccountingParty;
use App\Contracts\Capabilities\AccountingPosted;
use App\Contracts\Capabilities\AccountingRecord;
use App\Contracts\Capabilities\AccountingScope;
use App\Contracts\Capabilities\AccountingVoided;
use App\Enums\Accounting\AccountingRecordType;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * What every accounting plugin does (docs/design.md PAY-15, QBO-10, INT-5): it says what its own test
 * found, answers whose sales it posts, posts a record and answers the object, finds that object again by the
 * record's reference at a second try rather than making another, and takes back a void's object, counting
 * one already gone as done. A plugin's test extends it and says how to make the plugin.
 */
abstract class AccountingExporterInterfaceConformance extends TestCase
{
    use FactCases;

    /**
     * The plugin, as its facts are read.
     */
    #[\Override]
    protected function reportingPlugin(): object
    {
        return $this->exporter();
    }

    /**
     * A plugin, ready to post, with its books empty of the records these cases make.
     */
    abstract protected function exporter(): AccountingExporterInterface;

    /**
     * A payment in cash the suite posts; a plugin's test may give one its books are mapped for.
     *
     * @param  string  $reference  This system's reference for it.
     * @param  string  $postingId  The posting's id.
     */
    protected function payment(string $reference, string $postingId): AccountingRecord
    {
        return new AccountingRecord(AccountingRecordType::Payment, $reference, $postingId, '2026-11-02', 'USD', [new AccountingLine('Membership', 5000, 'Membership, November')], 'Payment', 'cash', party: new AccountingParty('AbCdEfGhIjKlMnOpQrStUv', 'Ada Lovelace', 'ada@example.org'));
    }

    public function test_its_own_test_says_what_it_found_or_why_it_could_not_test(): void
    {
        $outcome = $this->exporter()->selfTest();

        $this->assertNotSame('', trim($outcome instanceof Refusal ? $outcome->message : $outcome->detail));
    }

    public function test_it_answers_whose_sales_it_posts(): void
    {
        $this->assertInstanceOf(AccountingScope::class, $this->exporter()->scope());
    }

    public function test_a_record_is_posted_once_and_a_second_try_finds_it_by_its_reference(): void
    {
        $exporter = $this->exporter();
        $reference = 'payment:'.bin2hex(random_bytes(6));

        $first = $exporter->post($this->payment($reference, 'PostingOne0000000000001'));
        $second = $exporter->post($this->payment($reference, 'PostingTwo0000000000002'));

        $this->assertInstanceOf(AccountingPosted::class, $first);
        $this->assertInstanceOf(AccountingPosted::class, $second);
        $this->assertNotSame('', $first->externalId);
        $this->assertSame([$first->externalType, $first->externalId], [$second->externalType, $second->externalId], 'A second try finds the first\'s object, and makes none.');
    }

    public function test_a_void_takes_its_object_back_and_one_already_gone_is_done(): void
    {
        $exporter = $this->exporter();
        $posted = $exporter->post($this->payment('payment:'.bin2hex(random_bytes(6)), 'PostingVoid000000000003'));
        $this->assertInstanceOf(AccountingPosted::class, $posted);
        $object = new AccountingVoided($posted->externalType, $posted->externalId);
        $void = new AccountingRecord(AccountingRecordType::InstructorPaymentVoid, 'instructorPaymentVoid:'.bin2hex(random_bytes(6)), 'PostingVoid000000000004', '2026-11-03', 'USD', [], 'Void', voids: $object);

        $this->assertTrue($exporter->stillThere($object));
        $this->assertInstanceOf(AccountingPosted::class, $exporter->post($void));
        $this->assertFalse($exporter->stillThere($object));
        $this->assertInstanceOf(AccountingPosted::class, $exporter->post($void), 'A void of an object already gone is done.');
    }
}
