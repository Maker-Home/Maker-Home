<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Purchases\PurchaseSubjectType;
use App\Enums\Purchases\PurchaseType;
use App\Models\People\Person;
use App\Services\Purchases\Purchases;
use App\Support\Ledger\DueItem;
use App\Support\Memberships\Money;
use App\Support\Purchases\NewPurchase;
use App\Support\Purchases\PurchaseSubject;
use App\Support\Purchases\StartedPurchase;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;
use Psr\Clock\ClockInterface;

/**
 * Purchases, opened through the service as the part that sells a type opens them: of the type a test has
 * added, from a subject of the fixture's own, with a buyer on record or a name and email typed.
 */
final readonly class PurchaseFixture
{
    /** How long a sample purchase stays payable, in seconds. */
    public const int SECONDS = 600;

    /**
     * @param  ConnectionInterface  $database  The transaction it is opened in.
     * @param  Purchases  $purchases  Opens it.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private ConnectionInterface $database,
        private Purchases $purchases,
        private ClockInterface $clock,
    ) {}

    /**
     * Open a purchase, or answer its refusal.
     *
     * @param  list<int>  $amounts  The list price of each line, in minor units, in the currency given.
     * @param  ?Person  $buyer  The buyer on record; null for one who types a name and an email.
     * @param  ?string  $email  The email typed, for a buyer not on record; a new one when null.
     * @param  string  $address  The caller's address.
     * @param  bool  $savesMethod  Whether the card entered is saved.
     * @param  string  $subjectId  What it buys from.
     * @param  string  $currency  The currency of its lines.
     */
    public function open(array $amounts = [2500], ?Person $buyer = null, ?string $email = null, string $address = '198.51.100.7', bool $savesMethod = false, string $subjectId = 'sampleSubject', string $currency = 'USD'): StartedPurchase|Refusal
    {
        $items = array_map(static fn (int $amount): DueItem => new DueItem(InvoiceLineType::Fee, $subjectId, 'A sample seat', new Money($amount, $currency)), $amounts);
        $expires = \DateTimeImmutable::createFromInterface($this->clock->now())->modify('+'.self::SECONDS.' seconds');

        return $this->database->transaction(fn (): StartedPurchase|Refusal => $this->purchases->open(new NewPurchase(
            PurchaseType::SessionRegistration,
            new PurchaseSubject(PurchaseSubjectType::Event, $subjectId, 'A sample class'),
            1,
            $buyer,
            $buyer === null ? 'Sample Buyer' : null,
            $buyer === null ? ($email ?? 'buyer-'.bin2hex(random_bytes(6)).'@example.org') : null,
            $items,
            $savesMethod,
            $expires,
            ['kept' => 'by the type'],
            $buyer,
            $address,
        )));
    }

    /**
     * Open a purchase, which a test expects to be made.
     *
     * @param  list<int>  $amounts  The list price of each line.
     * @param  ?Person  $buyer  The buyer on record; null for one who types a name and an email.
     * @param  ?string  $email  The email typed.
     * @param  bool  $savesMethod  Whether the card entered is saved.
     *
     * @throws \LogicException When it is refused.
     */
    public function made(array $amounts = [2500], ?Person $buyer = null, ?string $email = null, bool $savesMethod = false): StartedPurchase
    {
        $opened = $this->open($amounts, $buyer, $email, '198.51.100.'.random_int(1, 254), $savesMethod, 'subject'.bin2hex(random_bytes(6)));
        if ($opened instanceof Refusal) {
            throw new \LogicException("The sample purchase was refused: {$opened->devMessage}");
        }

        return $opened;
    }
}
