<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Invoices;

use App\ApiClient\LedgerInvoiceState;
use App\ApiClient\LedgerInvoiceType;

/**
 * The filters of the list of invoices, as listInvoices and readInvoiceNeighbors take them (docs/design.md
 * ADM-1, R526): the payer, the type, where it stands, whether it is overdue and the days it was raised
 * in. Each is read from an address's query, and a value that is not one the list takes is dropped, so a
 * link built from text nobody trusts asks the API only what the list itself would. An invoice's page
 * reads its list's address from its own query (`from`), as plain text the row's link carried, and uses
 * it only where it is the address of this list ({@see fromAddress()}).
 */
final readonly class InvoiceFilters
{
    /** The list's path on this site, which an address must name to be read as the list. */
    public const string PATH = '/admin/invoices';

    /** The query field of an invoice's page that holds the address of the list it was opened from. */
    public const string FROM = 'from';

    /** The pattern an id of the API keeps. */
    private const string ID = '/^[A-Za-z0-9]{22,64}$/';

    /**
     * @param  ?string  $personId  Only invoices this person pays.
     * @param  ?LedgerInvoiceType  $type  Only invoices of this type.
     * @param  ?LedgerInvoiceState  $state  Only invoices that stand so now.
     * @param  ?bool  $overdue  Only invoices overdue, or only those not.
     * @param  ?string  $raisedFrom  Only invoices raised on this day or later, `Y-m-d` in the organization's time zone.
     * @param  ?string  $raisedBefore  Only invoices raised before this day, `Y-m-d` in the organization's time zone.
     * @param  ?string  $cursor  The page of the list.
     */
    public function __construct(
        public ?string $personId = null,
        public ?LedgerInvoiceType $type = null,
        public ?LedgerInvoiceState $state = null,
        public ?bool $overdue = null,
        public ?string $raisedFrom = null,
        public ?string $raisedBefore = null,
        public ?string $cursor = null,
    ) {}

    /**
     * The filters an address's query holds.
     *
     * @param  array<array-key, mixed>  $query  The query, as the request or a parsed address gives it.
     */
    public static function fromQuery(array $query): self
    {
        $text = static fn (string $name): ?string => isset($query[$name]) && is_string($query[$name]) && $query[$name] !== '' ? $query[$name] : null;
        $personId = $text('personId');
        $overdue = $text('overdue');

        return new self(
            $personId !== null && preg_match(self::ID, $personId) === 1 ? $personId : null,
            LedgerInvoiceType::tryFrom($text('type') ?? ''),
            LedgerInvoiceState::tryFrom($text('state') ?? ''),
            match ($overdue) {
                'yes' => true,
                'no' => false,
                default => null,
            },
            self::day($text('raisedFrom')),
            self::day($text('raisedBefore')),
            $text('cursor'),
        );
    }

    /**
     * The filters of the list an invoice's page was opened from, where its address is this list's.
     *
     * @param  ?string  $address  The text the page's `from` held.
     * @return ?self Null where there is none, or it is not the address of this site's list of invoices.
     */
    public static function fromAddress(?string $address): ?self
    {
        if ($address === null || $address === '' || ! str_starts_with($address, '/') || str_starts_with($address, '//')) {
            return null;
        }
        $parts = parse_url($address);
        if (! is_array($parts) || ($parts['path'] ?? '') !== self::PATH || isset($parts['host']) || isset($parts['scheme'])) {
            return null;
        }
        parse_str($parts['query'] ?? '', $query);

        return self::fromQuery($query);
    }

    /**
     * The filters as an address's query writes them, without the page's cursor.
     *
     * @return array<string, string>
     */
    public function query(): array
    {
        return array_filter([
            'personId' => $this->personId,
            'type' => $this->type?->value,
            'state' => $this->state?->value,
            'overdue' => $this->overdue === null ? null : ($this->overdue ? 'yes' : 'no'),
            'raisedFrom' => $this->raisedFrom,
            'raisedBefore' => $this->raisedBefore,
        ], static fn (?string $value): bool => $value !== null);
    }

    /**
     * How many of the filters a person chose on the list are on: all but the payer, which a person's
     * account page sets.
     */
    public function active(): int
    {
        return count(array_diff_key($this->query(), ['personId' => true]));
    }

    /**
     * The address of the list with these filters, on the page of its cursor, as a row's link carries it.
     */
    public function address(): string
    {
        $query = $this->query();
        if ($this->cursor !== null) {
            $query['cursor'] = $this->cursor;
        }

        return $query === [] ? self::PATH : self::PATH.'?'.http_build_query($query);
    }

    /**
     * A day the list starts from or ends before, as the moment the API takes: the day's start in the
     * organization's time zone.
     *
     * @param  ?string  $day  The day, `Y-m-d`.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function moment(?string $day, \DateTimeZone $zone): ?\DateTimeImmutable
    {
        if ($day === null) {
            return null;
        }
        $moment = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, $zone);

        return $moment === false ? null : $moment;
    }

    /**
     * A day as a date field sends it.
     *
     * @param  ?string  $typed  What the query held.
     * @return ?string The day, `Y-m-d`; null where it is not one.
     */
    private static function day(?string $typed): ?string
    {
        if ($typed === null) {
            return null;
        }
        $read = \DateTimeImmutable::createFromFormat('!Y-m-d', $typed);

        return $read !== false && $read->format('Y-m-d') === $typed ? $typed : null;
    }
}
