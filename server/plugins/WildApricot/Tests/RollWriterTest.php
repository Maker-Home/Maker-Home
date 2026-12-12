<?php

declare(strict_types=1);

namespace Plugins\WildApricot\Tests;

use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginDetail;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\RollWrite;
use App\Contracts\Capabilities\RollWritten;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\TestCase;
use Plugins\WildApricot\AccountApi;
use Plugins\WildApricot\RollWriter;
use Plugins\WildApricot\WildApricotImportSource;
use Tests\Support\Integrations\MemoryPluginStore;

/**
 * The plugin's writes of the account's member roll (docs/design.md MIG-42) on the account faked in the
 * shapes the vendor's specification gives ({@see RecordedAccount}): each of the three writes sends exactly
 * the fields the specification names for it and nothing more, with the key that writes and only that one;
 * every look-up goes with the key that reads; a record is found by its id and then by the email address,
 * adopted, and never made twice; two records of one address are refused; and nothing at all is asked of
 * the account while no key to write is set. The clock is the test's own.
 */
final class RollWriterTest extends TestCase
{
    /** The account's level the members hold. */
    private const int LEVEL = 7;

    /** The member in force. */
    private const int MEMBER = 101;

    /** The member whose membership is switched off. */
    private const int SWITCHED_OFF = 102;

    /** The headers a call may carry: the host, the token or the key, what it asks for, and what it sends. */
    private const array HEADERS = ['Host', 'Authorization', 'Accept', 'Accept-Encoding', 'Content-Type', 'Content-Length', 'User-Agent'];

    private RecordedAccount $account;

    private SteppingClock $clock;

    private MemoryPluginStore $store;

    /**
     * The faked account with one member in force and one switched off, and the test's clock and store.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new SteppingClock(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $this->account = new RecordedAccount;
        $this->store = new MemoryPluginStore;
        $due = RecordedAccount::renewalDue($this->clock->now()->modify('+20 days'));
        $this->account->hold(
            RecordedAccount::contact(self::MEMBER, 'Ada', $this->clock->now(), self::LEVEL, ['Renewal due' => $due]),
            RecordedAccount::contact(self::SWITCHED_OFF, 'Bo', $this->clock->now(), self::LEVEL, ['Renewal due' => $due], enabled: false),
        );
    }

    /**
     * In force updates the contact with exactly the switch, the status, no invoice and the last paid day.
     */
    public function test_in_force_updates_the_contact_with_exactly_the_switch_the_status_no_invoice_and_the_last_paid_day(): void
    {
        $day = $this->clock->now()->modify('+40 days')->format('Y-m-d');

        $written = $this->writer()->writeMembership(RollWrite::inForce((string) self::SWITCHED_OFF, 'contact-102@example.org', $day));

        $this->assertInstanceOf(RollWritten::class, $written);
        $this->assertSame([(string) self::SWITCHED_OFF, true], [$written->sourcePersonId, $written->changed]);
        $writes = $this->account->writes();
        $this->assertCount(1, $writes);
        $this->assertSame('PUT', $writes[0]->method());
        $this->assertSame(AccountApi::API_URL.'/accounts/'.RecordedAccount::ACCOUNT_ID.'/contacts/'.self::SWITCHED_OFF, $writes[0]->url());
        $this->assertSame(['Id' => self::SWITCHED_OFF, 'MembershipEnabled' => true, 'Status' => 'Active', 'RecreateInvoice' => false, 'FieldValues' => [['FieldName' => 'Renewal due', 'Value' => $day]]], $writes[0]->data());
        $this->assertKeysKeptApart();
    }

    /**
     * Not in force sends the switch alone.
     */
    public function test_not_in_force_sends_the_switch_alone(): void
    {
        $written = $this->writer()->writeMembership(RollWrite::notInForce((string) self::MEMBER, null));

        $this->assertInstanceOf(RollWritten::class, $written);
        $writes = $this->account->writes();
        $this->assertCount(1, $writes);
        $this->assertSame(['Id' => self::MEMBER, 'MembershipEnabled' => false], $writes[0]->data());
        $this->assertFalse($this->account->contactOf(self::MEMBER)['MembershipEnabled'] ?? null);
        $this->assertKeysKeptApart();
    }

    /**
     * Added makes a contact of exactly the address, the names, the level and no invoice, once.
     */
    public function test_added_makes_a_contact_of_exactly_the_address_the_names_the_level_and_no_invoice_once(): void
    {
        $writer = $this->writer();

        $added = $writer->writeMembership(RollWrite::added('new-member@example.org', 'Cy', 'Sample-Person', (string) self::LEVEL));
        $again = $writer->writeMembership(RollWrite::added('new-member@example.org', 'Cy', 'Sample-Person', (string) self::LEVEL));

        $this->assertInstanceOf(RollWritten::class, $added);
        $this->assertSame([(string) RecordedAccount::FIRST_MADE_ID, true], [$added->sourcePersonId, $added->changed]);
        $writes = $this->account->writes();
        $this->assertCount(1, $writes, 'Found by its address the second time, it is not made again.');
        $this->assertSame('POST', $writes[0]->method());
        $this->assertSame(['Email' => 'new-member@example.org', 'FirstName' => 'Cy', 'LastName' => 'Sample-Person', 'MembershipEnabled' => true, 'MembershipLevel' => ['Id' => self::LEVEL], 'RecreateInvoice' => false], $writes[0]->data());
        $this->assertInstanceOf(RollWritten::class, $again);
        $this->assertSame([$added->sourcePersonId, false], [$again->sourcePersonId, $again->changed]);
        $this->assertKeysKeptApart();
    }

    /**
     * A record is found by its link; a link the account no longer holds is not found and nothing is
     * looked up by the address in its place; with no link, the address finds a contact of the same names.
     */
    public function test_a_record_is_found_by_its_link_a_dead_link_is_not_found_and_the_address_serves_only_with_no_link(): void
    {
        $writer = $this->writer();

        $byLink = $writer->writeMembership(RollWrite::notInForce((string) self::MEMBER, null));
        $dead = $writer->writeMembership(RollWrite::inForce('555', null, $this->clock->now()->modify('+20 days')->format('Y-m-d')));
        $byAddress = $writer->writeMembership(RollWrite::notInForce(null, 'contact-102@example.org', 'bo', 'SAMPLE'));

        $this->assertInstanceOf(RollWritten::class, $byLink);
        $this->assertSame((string) self::MEMBER, $byLink->sourcePersonId);
        $this->assertInstanceOf(Refusal::class, $dead);
        $this->assertSame(RefusalCode::NotFound, $dead->code, 'A link that leads nowhere is not found.');
        $this->assertInstanceOf(RollWritten::class, $byAddress);
        $this->assertSame((string) self::SWITCHED_OFF, $byAddress->sourcePersonId, 'With no link, the address and the names find the contact.');
        $lookups = array_map(static fn (Request $request): string => urldecode($request->url()), array_values(array_filter($this->account->requests(), static fn (Request $request): bool => $request->method() === 'GET')));
        $this->assertSame(1, count(array_filter($lookups, static fn (string $url): bool => str_contains($url, '$filter=Email eq'))), 'The address is asked only for the write with no link.');
        $this->assertCount(1, $this->account->writes(), 'Only the write by the link reached the account: the second found nothing, and the third already showed it.');
    }

    /**
     * A contact of the person's address under another name is not taken for theirs: not adopted, not
     * written, and no second contact is made.
     */
    public function test_a_contact_of_the_address_under_another_name_is_not_adopted_written_or_doubled(): void
    {
        $writer = $this->writer();

        $added = $writer->writeMembership(RollWrite::added('contact-101@example.org', 'Spouse', 'Sample', (string) self::LEVEL));
        $ended = $writer->writeMembership(RollWrite::notInForce(null, 'contact-101@example.org', 'Spouse', 'Sample'));

        foreach ([$added, $ended] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::InvalidArgument, $refused->code);
            $this->assertStringNotContainsString('contact-101@example.org', $refused->message.$refused->devMessage, 'A refusal carries no address.');
        }
        $this->assertSame([], $this->account->writes());
    }

    /**
     * A contact is put in force only where its renewal type is one the map names as not renewing
     * automatically: an empty type, a type the map does not name, the automatic type, and a map that
     * names no type that does not renew are each refused, and nothing is written; a confirmed manual type
     * is written.
     */
    public function test_a_contact_is_put_in_force_only_where_its_renewal_type_is_a_confirmed_manual_one(): void
    {
        $day = $this->clock->now()->modify('+40 days')->format('Y-m-d');
        $unnamed = json_decode(WildApricotImportSourceTest::FIELD_MAP, true, 8, JSON_THROW_ON_ERROR);
        $unnamed['memberships']['renewsAutomatically'] = ['from' => 'MemberRenewalType', 'equals' => 'Automatic'];
        $unread = json_decode(WildApricotImportSourceTest::FIELD_MAP, true, 8, JSON_THROW_ON_ERROR);
        unset($unread['memberships']['renewsAutomatically']);

        $refused = [];
        foreach (['' => 'missing or empty', 'Automatic recurring' => 'not one the field map names', 'Automatic' => 'renews automatically'] as $type => $why) {
            $this->account->renewalTypeOf(self::SWITCHED_OFF, (string) $type);
            $refused[] = [$why, $this->writer()->writeMembership(RollWrite::inForce((string) self::SWITCHED_OFF, null, $day))];
        }
        $this->account->renewalTypeOf(self::SWITCHED_OFF, 'Manual');
        foreach ([$unnamed, $unread] as $map) {
            $refused[] = ['does not name the renewal types', $this->writerWith(['apiKey' => RecordedAccount::KEY, 'writeApiKey' => RecordedAccount::WRITE_KEY, 'fieldMap' => json_encode($map, JSON_THROW_ON_ERROR)])
                ->writeMembership(RollWrite::inForce((string) self::SWITCHED_OFF, null, $day))];
        }

        foreach ($refused as [$why, $result]) {
            $this->assertInstanceOf(Refusal::class, $result, "Refused where the renewal type is {$why}.");
            $this->assertSame(RefusalCode::InvalidArgument, $result->code);
            $this->assertStringContainsString($why, $result->message, 'The refusal says why.');
        }
        $this->assertSame([], $this->account->writes(), 'Nothing is written for any of them.');

        $written = $this->writer()->writeMembership(RollWrite::inForce((string) self::SWITCHED_OFF, null, $day));

        $this->assertInstanceOf(RollWritten::class, $written, 'A confirmed manual renewal type is put in force.');
        $this->assertCount(1, $this->account->writes());
    }

    /**
     * A record that already shows what is asked is not written.
     */
    public function test_a_record_that_already_shows_what_is_asked_is_not_written(): void
    {
        $writer = $this->writer();
        $day = $this->clock->now()->modify('+20 days')->format('Y-m-d');

        $inForce = $writer->writeMembership(RollWrite::inForce((string) self::MEMBER, null, $day));
        $notInForce = $writer->writeMembership(RollWrite::notInForce((string) self::SWITCHED_OFF, null));

        $this->assertInstanceOf(RollWritten::class, $inForce);
        $this->assertFalse($inForce->changed);
        $this->assertInstanceOf(RollWritten::class, $notInForce);
        $this->assertFalse($notInForce->changed);
        $this->assertSame([], $this->account->writes());
    }

    /**
     * Two contacts of one address are refused, and nothing is written.
     */
    public function test_two_contacts_of_one_address_are_refused_and_nothing_is_written(): void
    {
        $twin = RecordedAccount::contact(103, 'Di', $this->clock->now(), self::LEVEL);
        $twin['Email'] = 'contact-101@example.org';
        $this->account->hold($twin);

        $refused = $this->writer()->writeMembership(RollWrite::notInForce(null, 'contact-101@example.org', 'Ada', 'Sample'));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::InvalidArgument, $refused->code);
        $this->assertSame([], $this->account->writes());
        $this->assertStringNotContainsString('contact-101@example.org', $refused->message.$refused->devMessage, 'A refusal carries no address.');
    }

    /**
     * Without a key to write, nothing is asked of the account.
     */
    public function test_without_a_key_to_write_nothing_is_asked_of_the_account(): void
    {
        $writer = $this->writerWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => WildApricotImportSourceTest::FIELD_MAP]);

        $refused = $writer->writeMembership(RollWrite::notInForce((string) self::MEMBER, null));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame([RefusalCode::Unavailable, 'No key to write the roll is set.'], [$refused->code, $refused->message]);
        $this->assertSame([], $this->account->requests());
    }

    /**
     * A write the account refuses is malformed, and a limit or a refused key is unavailable.
     */
    public function test_a_write_the_account_refuses_is_malformed_and_a_limit_or_a_refused_key_is_unavailable(): void
    {
        $writer = $this->writer();
        $this->account->writeStatus = 400;
        $refused = $writer->writeMembership(RollWrite::notInForce((string) self::MEMBER, null));
        $this->account->writeStatus = 429;
        $limited = $writer->writeMembership(RollWrite::notInForce((string) self::MEMBER, null));
        $this->account->writeStatus = 401;
        $keyRefused = $writer->writeMembership(RollWrite::notInForce((string) self::MEMBER, null));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::InvalidArgument, $refused->code);
        $this->assertInstanceOf(Refusal::class, $limited);
        $this->assertSame(RefusalCode::Unavailable, $limited->code);
        $this->assertInstanceOf(Refusal::class, $keyRefused);
        $this->assertSame(RefusalCode::Unavailable, $keyRefused->code);
        $this->assertTrue($this->account->contactOf(self::MEMBER)['MembershipEnabled'] ?? null, 'Nothing was changed.');
    }

    /**
     * No call carries a header beyond its own, and no body more than the write.
     */
    public function test_no_call_carries_a_header_beyond_its_own_and_no_body_more_than_the_write(): void
    {
        $writer = $this->writer();
        $writer->writeMembership(RollWrite::notInForce((string) self::MEMBER, null));
        $writer->writeMembership(RollWrite::inForce((string) self::MEMBER, null, $this->clock->now()->modify('+50 days')->format('Y-m-d')));
        $writer->writeMembership(RollWrite::added('new-member@example.org', 'Cy', 'Sample-Person', (string) self::LEVEL));

        foreach ($this->account->requests() as $request) {
            $this->assertSame([], array_values(array_diff(array_keys($request->headers()), self::HEADERS)), 'A call carries no header but its own.');
            foreach ($request->header('User-Agent') as $agent) {
                $this->assertMatchesRegularExpression('#^GuzzleHttp/\d+$#', $agent, 'The client names itself as its library does, and nothing else.');
            }
        }
        foreach ($this->account->writes() as $write) {
            $this->assertSame([], array_values(array_diff(array_keys($write->data()), ['Id', 'MembershipEnabled', 'Status', 'RecreateInvoice', 'FieldValues', 'Email', 'FirstName', 'LastName', 'MembershipLevel'])), 'A write sends the fields the specification names for it and no others.');
        }
    }

    /**
     * Its page says whether the key to write is saved, and its last write.
     */
    public function test_its_page_says_whether_the_key_to_write_is_saved_and_its_last_write(): void
    {
        $source = $this->writer();
        $this->assertSame(['Saved. It is used only to write the member roll, on a production site.', 'None yet'], [$this->getDetail($source, 'Key to write the member roll'), $this->getDetail($source, 'Last write to the member roll')]);

        $source->writeMembership(RollWrite::notInForce((string) self::MEMBER, null));

        $this->assertSame('Not in force, contact '.self::MEMBER.' written', $this->getDetail($source, 'Last write to the member roll'));
        $this->assertSame('Not saved, so the member roll is not written', $this->getDetail($this->writerWith(['apiKey' => RecordedAccount::KEY]), 'Key to write the member roll'));
        $this->assertIsString($this->store->get(RollWriter::LAST_WRITE));
    }

    /**
     * Hold that the key that reads wrote nothing and the key that writes read nothing: every look-up went
     * with the read token, every write with the write token, and each key was exchanged for its own.
     */
    private function assertKeysKeptApart(): void
    {
        foreach ($this->account->requests() as $request) {
            if ($request->url() === AccountApi::TOKEN_URL) {
                continue;
            }
            $token = $request->header('Authorization')[0] ?? '';
            if ($request->method() === 'GET') {
                $this->assertStringStartsWith('Bearer recorded-token-', $token, 'A look-up goes with the key that reads.');
            } else {
                $this->assertStringStartsWith('Bearer recorded-write-token-', $token, 'A write goes with the key that writes.');
            }
        }
        $this->assertGreaterThan(0, $this->account->writeTokensIssued);
    }

    /**
     * The value of one of the lines the source gives of itself.
     *
     * @param  WildApricotImportSource  $source  The source.
     * @param  string  $label  The line's label.
     */
    private function getDetail(WildApricotImportSource $source, string $label): string
    {
        $found = array_values(array_filter($source->details(), static fn (PluginDetail $fact): bool => $fact->label === $label));
        $this->assertCount(1, $found);

        return $found[0]->value;
    }

    /**
     * The source with both keys and the map set.
     */
    private function writer(): WildApricotImportSource
    {
        return $this->writerWith(['apiKey' => RecordedAccount::KEY, 'writeApiKey' => RecordedAccount::WRITE_KEY, 'fieldMap' => WildApricotImportSourceTest::FIELD_MAP]);
    }

    /**
     * The source over the faked account, with some settings and the test's store.
     *
     * @param  array<string, string|int|float|bool>  $settings  Its settings.
     */
    private function writerWith(array $settings): WildApricotImportSource
    {
        return new WildApricotImportSource(
            new PluginContext('WildApricot', new PluginSettings($settings), $this->store),
            new AccountApi($this->account->http, $this->clock, new RecordedPause($this->clock)),
        );
    }
}
