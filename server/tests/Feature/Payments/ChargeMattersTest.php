<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\SignIn\SignInFactor;
use App\Models\Ledger\Invoice;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\Api\OperationDeclarations;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Permissions\RoleDefinition;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;

/**
 * Only the treasurer raises an invoice by hand, since every line of one carries a typed amount, and an
 * admin charges another person's saved method only for the matters their roles manage (docs/design.md
 * PAY-19, PRM-3). Three admins who each hold one starting role only, the Membership role's, the Events
 * role's and the treasurer's, are each tried at charging a membership's invoice, a class's, one of both and
 * a general fee's, each raised by the system at its own price, and at raising a general fee, a materials
 * fee, a fee for not coming and an invoice of a general fee and a materials fee. Each role charges its own
 * matter and is refused the other's with the permission named; a general fee belongs to no matter, so it
 * is the treasurer's. Only the treasurer raises, and the Membership and Events roles are refused every raise
 * with the permission named, before the payer is looked up. Nothing refused is charged or raised. A holder
 * of all three roles and a system admin pass every case. The payer's own payment is asked nothing, a line
 * already paid is not asked, and the other paths that take money from a saved method on an admin's word
 * keep to their own matter by what they declare.
 */
final class ChargeMattersTest extends PaymentsTestCase
{
    /** The permission of the membership's matters. */
    private const string MEMBERSHIP = 'members.membership.assign';

    /** The permission of the matters of classes and events. */
    private const string EVENTS = 'events.registration.manage';

    /** The treasurer's permission, for a line of no matter and in place of every matter. */
    private const string TREASURER = 'money.billing.run';

    /** The permission to raise an invoice by hand. */
    private const string RAISE = 'money.invoice.raise';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->reauthentications->given = true;
    }

    public function test_the_membership_role_charges_a_membership_s_invoice_and_neither_a_class_s_one_of_both_nor_a_fee(): void
    {
        $this->assertCharges($this->admin(StartingRoles::MEMBERSHIP), ['membership' => null, 'class' => self::EVENTS, 'both' => self::EVENTS, 'fee' => self::TREASURER]);
    }

    public function test_the_events_role_charges_a_class_s_invoice_and_neither_a_membership_s_one_of_both_nor_a_fee(): void
    {
        $this->assertCharges($this->admin(StartingRoles::EVENTS), ['membership' => self::MEMBERSHIP, 'class' => null, 'both' => self::MEMBERSHIP, 'fee' => self::TREASURER]);
    }

    public function test_the_treasurer_and_system_admin_charge_every_invoice_and_a_holder_of_both_other_roles_all_but_a_fee(): void
    {
        $every = ['membership' => null, 'class' => null, 'both' => null, 'fee' => null];
        $this->assertCharges($this->admin('Treasurer'), $every);
        $this->assertCharges($this->admin(StartingRoles::MEMBERSHIP, StartingRoles::EVENTS), ['membership' => null, 'class' => null, 'both' => null, 'fee' => self::TREASURER]);
        $this->assertCharges($this->admin(StartingRoles::MEMBERSHIP, StartingRoles::EVENTS, 'Treasurer'), $every);
        $this->assertCharges($this->admin(StartingRoles::SYSTEM_ADMIN), $every);
    }

    public function test_the_membership_role_raises_no_line_by_hand(): void
    {
        $this->assertRaises($this->admin(StartingRoles::MEMBERSHIP), ['fee' => self::RAISE, 'materialsFee' => self::RAISE, 'noShowFee' => self::RAISE, 'both' => self::RAISE]);
    }

    public function test_the_events_role_raises_no_line_by_hand(): void
    {
        $this->assertRaises($this->admin(StartingRoles::EVENTS), ['fee' => self::RAISE, 'materialsFee' => self::RAISE, 'noShowFee' => self::RAISE, 'both' => self::RAISE]);
    }

    public function test_the_treasurer_and_system_admin_raise_every_line_and_a_holder_of_both_other_roles_none(): void
    {
        $every = ['fee' => null, 'materialsFee' => null, 'noShowFee' => null, 'both' => null];
        $this->assertRaises($this->admin('Treasurer'), $every);
        $this->assertRaises($this->admin(StartingRoles::MEMBERSHIP, StartingRoles::EVENTS), ['fee' => self::RAISE, 'materialsFee' => self::RAISE, 'noShowFee' => self::RAISE, 'both' => self::RAISE]);
        $this->assertRaises($this->admin(StartingRoles::MEMBERSHIP, StartingRoles::EVENTS, 'Treasurer'), $every);
        $this->assertRaises($this->admin(StartingRoles::SYSTEM_ADMIN), $every);
    }

    public function test_the_payer_s_own_payment_of_an_invoice_of_both_matters_is_asked_nothing(): void
    {
        $plugin = $this->fakePlugin();
        [$payer, $as] = $this->signedIn();
        $this->savedFake($payer, $plugin);
        $invoice = $this->invoiceOf($payer, [InvoiceLineType::MembershipTerm, InvoiceLineType::ClassSeat]);

        $this->callOperation('POST', '/api/v1/invoices/'.$invoice->public_id.'/savedMethodCharges', null, $as)->assertStatus(202)->assertJsonPath('payer.id', $payer->public_id);
    }

    public function test_a_line_already_paid_is_not_asked(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $invoice = $this->invoiceOf($payer, [InvoiceLineType::ClassSeat, InvoiceLineType::MembershipTerm]);
        $this->ledgerRows->pay($invoice, 700);
        $as = $this->admin(StartingRoles::MEMBERSHIP);

        $this->callOperation('POST', '/api/v1/invoices/'.$invoice->public_id.'/savedMethodCharges', null, $as)->assertStatus(202)->assertJsonPath('amount.amount', 900);
    }

    public function test_a_raise_refused_is_answered_alike_for_a_real_payer_and_an_id_that_names_nobody(): void
    {
        $as = $this->admin(StartingRoles::EVENTS);
        $payer = $this->people->person();
        $body = static fn (string $personId): array => ['personId' => $personId, 'lines' => [['type' => 'fee', 'words' => 'A line', 'amount' => ['amount' => 1200, 'currency' => self::CURRENCY]]], 'reason' => 'A reason.'];

        $real = $this->callOperation('POST', '/api/v1/invoices', $body($payer->public_id), $as)->assertStatus(403)->assertJsonPath('error.permission', self::RAISE);
        $nobody = $this->callOperation('POST', '/api/v1/invoices', $body($this->unknownId()->value), $as)->assertStatus(403);

        $this->assertSame($real->getContent(), $nobody->getContent());
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $payer->id)->count());
    }

    public function test_the_other_paths_that_charge_a_saved_method_on_an_admin_s_word_keep_to_their_own_matter(): void
    {
        $declared = [];
        $operations = $this->app->make(OperationDeclarations::class);
        foreach ($this->app->make('router')->getRoutes()->getRoutes() as $route) {
            if ($operations->isOperation($route)) {
                $declaration = $operations->read($route);
                $declared[$declaration->operationId] = $declaration->permission;
            }
        }
        $holders = [];
        foreach (['chargeAccountNow', 'resumeRenewal', 'assignItem', 'takeItem'] as $operationId) {
            $permission = $declared[$operationId] ?? null;
            $this->assertInstanceOf(Permission::class, $permission, "{$operationId} declares a permission.");
            $holders[$operationId] = [$permission->value, ...array_values(array_filter(
                [StartingRoles::MEMBERSHIP, StartingRoles::EVENTS, 'Treasurer'],
                fn (string $name): bool => in_array($permission, $this->startingRole($name)->gives(), true),
            ))];
        }

        $this->assertSame([
            'chargeAccountNow' => ['money.billing.run', 'Treasurer'],
            'resumeRenewal' => ['money.billing.run', 'Treasurer'],
            'assignItem' => ['members.recurringItem.assign', StartingRoles::MEMBERSHIP],
            // A member's own: no role gives it, and an admin it charges another person's method for asks the
            // item's matter beside it, as the items' own test of a household shows.
            'takeItem' => ['members.recurringItem.take'],
        ], $holders);
    }

    /**
     * Try one admin at charging a membership's invoice, a class's, one of both and a general fee's, each
     * to a payer of its own with a saved method.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  array{membership: ?string, class: ?string, both: ?string, fee: ?string}  $refused  For each, the permission it is refused for; null where it is charged.
     */
    private function assertCharges(array $as, array $refused): void
    {
        $plugin = $this->fakePlugin();
        $sorts = [
            'membership' => [InvoiceLineType::MembershipTerm],
            'class' => [InvoiceLineType::ClassSeat],
            'both' => [InvoiceLineType::MembershipTerm, InvoiceLineType::ClassSeat],
            'fee' => [InvoiceLineType::Fee],
        ];
        foreach ($sorts as $sort => $types) {
            $payer = $this->people->person();
            $this->savedFake($payer, $plugin);
            $invoice = $this->invoiceOf($payer, $types);
            $response = $this->callOperation('POST', '/api/v1/invoices/'.$invoice->public_id.'/savedMethodCharges', null, $as);
            if ($refused[$sort] === null) {
                $response->assertStatus(202);
                $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), "The {$sort} invoice is charged.");
            } else {
                $response->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', $refused[$sort]);
                $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), "Nothing of the {$sort} invoice is charged.");
            }
        }
    }

    /**
     * Try one admin at raising a general fee, a materials fee, a fee for not coming and an invoice of a
     * general fee and a materials fee, each to a payer of its own.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  array{fee: ?string, materialsFee: ?string, noShowFee: ?string, both: ?string}  $refused  For each, the permission it is refused for; null where it is raised.
     */
    private function assertRaises(array $as, array $refused): void
    {
        $sorts = ['fee' => ['fee'], 'materialsFee' => ['materialsFee'], 'noShowFee' => ['noShowFee'], 'both' => ['fee', 'materialsFee']];
        foreach ($sorts as $sort => $types) {
            $payer = $this->people->person();
            $lines = array_map(fn (string $type): array => ['type' => $type, 'words' => 'A line', 'amount' => ['amount' => 1200, 'currency' => self::CURRENCY]], $types);
            $response = $this->callOperation('POST', '/api/v1/invoices', ['personId' => $payer->public_id, 'lines' => $lines, 'reason' => 'A reason.'], $as);
            if ($refused[$sort] === null) {
                $response->assertStatus(201);
                $this->assertSame(1, $this->stored(Invoice::class)->where('payer_person_id', $payer->id)->count(), "The {$sort} invoice is raised.");
            } else {
                $response->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', $refused[$sort]);
                $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $payer->id)->count(), "No {$sort} invoice is raised.");
            }
        }
    }

    /**
     * An admin signed in with a second factor proven, who holds the starting roles named and nothing else,
     * each made under a name of the test's own.
     *
     * @param  string  ...$names  The starting roles' names.
     * @return array<string, string> The headers that name them.
     */
    private function admin(string ...$names): array
    {
        $made = $this->callers->signedIn();
        $this->app->make(SignInSessions::class)->prove($made['session'], SignInFactor::AuthenticatorCode);
        foreach ($names as $name) {
            $starting = $this->startingRole($name);
            $role = $this->app->make(RoleService::class)->create(new RoleDefinition($name.' '.$this->ids->next()->value, $starting->levels, $starting->permissionsApart));
            $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($made['person'], $role, null, null));
        }

        return $made['headers'];
    }

    /**
     * A starting role, by its starting name.
     *
     * @param  string  $name  The name.
     */
    private function startingRole(string $name): RoleDefinition
    {
        foreach (StartingRoles::all() as $role) {
            if ($role->name === $name) {
                return $role;
            }
        }
        $this->fail("No starting role is named {$name}.");
    }

    /**
     * An invoice the system raised to a payer at its own price, with one line of each type, in order: the
     * first 700, the next 900. One that begins with a membership's term is a joining's, with a class's seat a
     * registration's, and any other one raised by hand.
     *
     * @param  Person  $payer  The payer.
     * @param  list<InvoiceLineType>  $types  The lines' types.
     */
    private function invoiceOf(Person $payer, array $types): Invoice
    {
        $lines = [];
        foreach ($types as $place => $type) {
            $lines[] = new PricedLine(new DueItem($type, $payer->public_id, 'Line '.($place + 1), $this->ledgerRows->money($place === 0 ? 700 : 900)), [], []);
        }
        $raisedAs = match ($types[0] ?? null) {
            InvoiceLineType::MembershipTerm => LedgerInvoiceType::Joining,
            InvoiceLineType::ClassSeat => LedgerInvoiceType::Registration,
            default => LedgerInvoiceType::ByHand,
        };
        $invoice = $this->ledger()->raise(new NewInvoice($payer, $raisedAs, $lines, $this->ledgerRows->day(0), reason: 'An invoice of the test.'));
        $this->assertNotInstanceOf(Refusal::class, $invoice);

        return $invoice;
    }
}
