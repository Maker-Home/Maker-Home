<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Contracts\Memberships\Memberships;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Recovery\RecoveryCaseStanding;
use App\Models\Memberships\GraceExtension;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Services\Memberships\GraceExtensionWriter;
use App\Services\Recovery\RecoveryCaseAnswers;
use App\Services\Recovery\RecoveryNotices;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;
use Database\Fixtures\MembershipFixture;
use Illuminate\Support\Facades\DB;

/**
 * A case of a membership's dues while an admin's extension of its grace holds (docs/design.md PAY-23,
 * PAY-26, PAY-22, MEM-6): the final notice goes the setting's days before the extended end and not before
 * the plan's, naming the extended day and never the reason; the case stays open past the plan's grace and
 * ends with the lapse after the extension; and the case's answer gives the admins the last day of grace
 * and the extension in force, read for a page in the same statements however many cases it holds, and
 * gives the payer neither.
 */
final class GraceExtensionRecoveryTest extends RecoveryTestCase
{
    /** What an admin who works recovery cases holds. */
    private const array ADMIN = [Permission::MoneyRecoveryCaseView, Permission::MoneyRecoveryCaseView, Permission::MoneyGraceExtensionDelete, Permission::MoneyGraceExtensionEdit, Permission::MoneyRecoveryCaseClose, Permission::MoneyRecoveryCaseEdit, Permission::MoneyRecoveryCaseHold, Permission::MoneyRecoveryCaseRelease, Permission::MoneyRecoveryCaseSendReminder, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView, Permission::MessagesMessageView];

    /** The reason given. */
    private const string REASON = 'Lost a job; paying in instalments from the next paycheck.';

    public function test_the_final_notice_goes_before_the_extended_end_and_the_case_ends_with_the_lapse_after_it(): void
    {
        $this->freezeTime();
        ['membership' => $membership, 'payer' => $payer, 'case' => $case] = $this->caseOfDues();
        $planEnds = MembershipFixture::GRACE_DAYS - 1;
        $extendedEnd = $this->ledgerRows->day($planEnds + 10);
        $this->extend($membership, $planEnds + 10);

        $this->travel($planEnds - 2)->days();
        $this->runMoments();
        $this->travel(1)->days();
        $this->runMoments();
        $beforePlansEnd = count($this->sentTo(RecoveryNotices::FINAL_NOTICE, $payer));
        $this->travel(4)->days();
        $this->runMoments();
        $this->runSteps();
        $this->assertNotSame(RecoveryCaseStanding::Ended, $this->standing($case), 'Past the plan\'s grace the case is open.');
        $this->travel(5)->days();
        $this->runMoments();
        $early = count($this->sentTo(RecoveryNotices::FINAL_NOTICE, $payer));
        $this->travel(1)->days();
        $this->runMoments();
        $this->runMoments();
        $sent = $this->sentTo(RecoveryNotices::FINAL_NOTICE, $payer);

        $this->assertSame([0, 0], [$beforePlansEnd, $early], 'Nothing goes before the setting\'s days of the extended end.');
        $this->assertCount(1, $sent, 'Sent once.');
        $this->assertSame($extendedEnd, $sent[0]->parameters['endsOn'], 'It names the extended end.');
        $this->assertStringNotContainsString(self::REASON, json_encode([$sent[0]->parameters, $sent[0]->secrets], JSON_THROW_ON_ERROR));
        $this->travel(2)->days();
        $this->runMoments();
        $this->runSteps();
        $this->assertSame(RecoveryCaseStanding::Ended, $this->standing($case), 'The lapse after the extension ends the case.');
    }

    public function test_the_case_gives_the_admins_the_last_day_of_grace_and_the_extension_and_the_payer_neither(): void
    {
        $this->freezeTime();
        ['membership' => $membership, 'payer' => $payer, 'case' => $case] = $this->caseOfDues();
        [, $as] = $this->signedIn(self::ADMIN);
        $read = fn (array $headers): mixed => $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id, headers: $headers)->assertStatus(200);

        $read($as)->assertJsonPath('graceEndsOn', $this->ledgerRows->day(MembershipFixture::GRACE_DAYS - 1))->assertJsonPath('graceExtension', null);
        $admin = $this->extend($membership, MembershipFixture::GRACE_DAYS + 10);

        $read($as)->assertJsonPath('graceEndsOn', $this->ledgerRows->day(MembershipFixture::GRACE_DAYS + 10))
            ->assertJsonPath('graceExtension.until', $this->ledgerRows->day(MembershipFixture::GRACE_DAYS + 10))->assertJsonPath('graceExtension.reason', self::REASON)
            ->assertJsonPath('graceExtension.extendedBy.id', $admin->public_id);
        [, $own] = $this->signedIn(person: $payer);
        $read($own)->assertJsonPath('id', $case->public_id)->assertJsonMissingPath('graceEndsOn')->assertJsonMissingPath('graceExtension');
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($this->people->person(), 'tryAgainLater');
        $this->callOperation('GET', '/api/v1/recoveryCases/'.$this->openCase($invoice, $charge)->public_id, headers: $as)->assertStatus(200)->assertJsonPath('graceEndsOn', null)->assertJsonPath('graceExtension', null);
    }

    public function test_a_page_of_cases_of_dues_reads_their_grace_in_the_same_statements_however_many_it_holds(): void
    {
        $this->freezeTime();
        [$admin] = $this->signedIn(self::ADMIN);
        $caller = new Caller(CredentialType::Token, $admin->publicId(), $this->unknownId(), [TokenScope::Everything]);
        $made = [];
        foreach (range(1, 5) as $ignored) {
            $made[] = $this->caseOfDues();
        }
        $cases = array_map(static fn (array $one): RecoveryCase => $one['case'], $made);
        $few = [$cases[0], $cases[1]];
        $answers = $this->app->make(RecoveryCaseAnswers::class);
        $answers->rows($cases, $caller);
        $fewBefore = $this->statementsOf(static fn (): mixed => $answers->rows($few, $caller));
        $manyBefore = $this->statementsOf(static fn (): mixed => $answers->rows($cases, $caller));
        foreach ($made as $offset => $one) {
            $this->extend($one['membership'], MembershipFixture::GRACE_DAYS + $offset);
        }
        $fewAfter = $this->statementsOf(static fn (): mixed => $answers->rows($few, $caller));
        $manyAfter = $this->statementsOf(static fn (): mixed => $answers->rows($cases, $caller));

        $this->assertSame($fewAfter - $fewBefore, $manyAfter - $manyBefore, 'The extensions of five cost what those of two do.');
        $this->assertLessThanOrEqual(3, $manyAfter - $manyBefore, 'The rows, the admins who made them and their keys, each read once.');
    }

    /**
     * A membership whose last paid day was yesterday, with its next term charged and failed and its case open.
     *
     * @return array{membership: Membership, payer: Person, case: RecoveryCase}
     */
    private function caseOfDues(): array
    {
        $payer = $this->people->person();
        $memberships = $this->app->make(Memberships::class);
        $membership = $memberships->open(new NewMembership($payer, $this->fixture->plan()));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->assertNotInstanceOf(Refusal::class, $memberships->recordPeriod($membership, $this->fixture->day(-30), $this->fixture->day(-1), MembershipWriter::Payment));
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'tryAgainLater', InvoiceLineType::MembershipTerm, $membership->public_id);

        return ['membership' => $membership, 'payer' => $payer, 'case' => $this->openCase($invoice, $charge)];
    }

    /**
     * Extend a membership's grace, by a new admin, to a day counted from today.
     *
     * @param  Membership  $membership  The membership.
     * @param  int  $offset  The last day of grace, in days from today.
     * @return Person The admin.
     */
    private function extend(Membership $membership, int $offset): Person
    {
        $admin = $this->people->person();
        $extended = $this->app->make(GraceExtensionWriter::class)->extend($membership, ActedBy::person($admin), $this->ledgerRows->day($offset), self::REASON);
        $this->assertInstanceOf(GraceExtension::class, $extended);

        return $admin;
    }

    /**
     * How many statements a read runs.
     *
     * @param  \Closure(): mixed  $read  The read.
     */
    private function statementsOf(\Closure $read): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $read();

        return $count;
    }
}
