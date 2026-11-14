<?php

declare(strict_types=1);

namespace Plugins\WildApricot\Tests;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Plugins\WildApricot\AccountApi;

/**
 * The account's API as the vendor documents it, faked in Laravel's HTTP client from recorded shapes: the
 * token address answers a token for the key it holds, and the list of contacts answers synchronously:
 * with `idsOnly` every contact's id under the `ContactIdentifiers` wrapper, in one answer; with a filter
 * `Id in [...]` the contacts of those ids, at most `$top` (at most 100), under the `Contacts` wrapper;
 * any other read of the list, which the plugin does not make, is refused. Its invoices and payments are
 * listed as their documentation gives: with `idsOnly` every id under `InvoiceIdentifiers` or
 * `PaymentIdentifiers`; otherwise a page by `$skip` and `$top`, under `Invoices` or `Payments`; a voided
 * invoice only with `includeVoided`; each one by id; and a payment's allocations by its id. A contact or a
 * document can be added, changed or removed between two calls, as on a live account. Every request is
 * kept.
 */
final class RecordedAccount
{
    /** The key the account takes. */
    public const string KEY = 'recorded-api-key';

    /** The account's number. */
    public const int ACCOUNT_ID = 412233;

    /** The life of a token, in seconds, as documented. */
    public const int TOKEN_SECONDS = 1800;

    /** The HTTP client, faked. */
    public readonly Factory $http;

    /** The account's contact fields, which every contact carries, empty or not, as the vendor gives them. */
    public const array FIELDS = ['Birthday', 'Bundle', 'Bundle role', 'Chat account id', 'Member since', 'Renewal due'];

    /** @var list<array<string, mixed>> The contacts, in the account's order. */
    private array $contacts = [];

    /** @var array<int, array<string, mixed>> The invoices, by id. */
    private array $invoices = [];

    /** @var array<int, array<string, mixed>> The payments, by id. */
    private array $payments = [];

    /** @var array<int, list<array<string, mixed>>> What each payment was allocated to, by the payment's id. */
    private array $allocations = [];

    /** How many tokens it issued. */
    public int $tokensIssued = 0;

    /** @var ?int A status every list of contacts is answered with in place of the list. */
    public ?int $contactsStatus = null;

    /** @var ?string A body every list of contacts is answered with in place of the list. */
    public ?string $contactsBody = null;

    /**
     * Fake the client.
     */
    public function __construct()
    {
        $this->http = new Factory;
        $this->http->fake(fn (Request $request): mixed => $this->answer($request));
    }

    /**
     * A contact as the API gives one: its id, its names and email as shortcuts, when it was last
     * changed, its level and status when it is a member, and its field values.
     *
     * @param  int  $id  Its id.
     * @param  string  $firstName  Its first name.
     * @param  \DateTimeImmutable  $changedAt  When it last changed.
     * @param  ?int  $levelId  Its membership level's id; null for a contact who is no member.
     * @param  array<string, string|int|bool|array<string, int|string>>  $fields  Its field values, by field name.
     * @return array<string, mixed>
     */
    public static function contact(int $id, string $firstName, \DateTimeImmutable $changedAt, ?int $levelId = null, array $fields = []): array
    {
        $values = [];
        foreach ([...array_fill_keys(self::FIELDS, null), ...$fields] as $name => $value) {
            $values[] = ['FieldName' => (string) $name, 'Value' => $value, 'SystemCode' => 'custom-'.crc32((string) $name)];
        }
        $contact = [
            'Id' => $id,
            'Url' => 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID.'/contacts/'.$id,
            'FirstName' => $firstName,
            'LastName' => 'Sample',
            'Organization' => '',
            'Email' => "contact-{$id}@example.org",
            'DisplayName' => "Sample, {$firstName}",
            'ProfileLastUpdated' => $changedAt->format('Y-m-d\\TH:i:s.vP'),
            'MembershipEnabled' => $levelId !== null,
            'IsAccountAdministrator' => false,
            'TermsOfUseAccepted' => true,
            'FieldValues' => $values,
        ];
        if ($levelId !== null) {
            $contact['MembershipLevel'] = ['Id' => $levelId, 'Url' => 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID.'/membershiplevels/'.$levelId, 'Name' => 'Level '.$levelId];
            $contact['Status'] = 'Active';
        }

        return $contact;
    }

    /**
     * Hold contacts, in the account's order.
     *
     * @param  array<string, mixed>  ...$contacts  The contacts.
     */
    public function hold(array ...$contacts): void
    {
        foreach ($contacts as $contact) {
            $this->contacts[] = $contact;
        }
    }

    /**
     * Hold an invoice, as the API gives one: its id, its contact, its date, its total, what was paid of
     * it, its kind and its lines, each with its taxes where it carries any.
     *
     * @param  int  $id  Its id.
     * @param  int  $contactId  Its contact.
     * @param  string  $date  Its date, as the account writes one.
     * @param  list<array<string, mixed>>  $lines  Its lines, as the API gives them.
     * @param  float  $paid  What was paid of it.
     */
    public function holdInvoice(int $id, int $contactId, string $date, array $lines, float $paid = 0.0): void
    {
        unset($this->invoices[$id]);
        $this->invoices[$id] = [
            'Id' => $id,
            'Url' => 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID.'/invoices/'.$id,
            'Value' => array_sum(array_map(static fn (array $line): float => (float) (is_array($line['Taxes'] ?? null) ? $line['Taxes']['Amount'] : $line['Value']), $lines)),
            'DocumentDate' => $date,
            'Contact' => ['Id' => $contactId, 'Url' => 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID.'/contacts/'.$contactId, 'Name' => 'Sample'],
            'CreatedDate' => $date,
            'UpdatedDate' => null,
            'DocumentNumber' => (string) (1000 + $id),
            'IsPaid' => $paid > 0,
            'PaidAmount' => $paid,
            'OrderType' => 'MembershipRenewal',
            'OrderDetails' => $lines,
            'Memo' => '',
            'PublicMemo' => '',
            'VoidedDate' => null,
        ];
    }

    /**
     * Void an invoice, as the account does: it keeps the invoice, dated, and lists it only when asked to
     * include what is voided.
     *
     * @param  int  $id  Its id.
     * @param  string  $date  The day, as the account writes one.
     */
    public function voidInvoice(int $id, string $date): void
    {
        $this->invoices[$id]['VoidedDate'] = $date;
        $this->invoices[$id]['UpdatedDate'] = $date;
    }

    /**
     * Mark a payment changed at a moment, as the account does when it is edited.
     *
     * @param  int  $id  Its id.
     * @param  string  $date  The moment, as the account writes one.
     */
    public function touchPayment(int $id, string $date): void
    {
        $this->payments[$id]['UpdatedDate'] = $date;
    }

    /**
     * Hold a payment, as the API gives one, with the invoices it was allocated to.
     *
     * @param  int  $id  Its id.
     * @param  int  $contactId  Its contact.
     * @param  string  $date  Its date, as the account writes one.
     * @param  float  $value  Its amount.
     * @param  string  $tender  The tender's name.
     * @param  ?string  $methodId  What the account keeps as the method's id: a card's last digits or a check's number.
     * @param  array<int, float>  $allocatedTo  What it was allocated to, by the invoice's id.
     * @param  string  $type  Its type, as the account names them: `InvoicePayment` or `DonationPayment`.
     */
    public function holdPayment(int $id, int $contactId, string $date, float $value, string $tender, ?string $methodId, array $allocatedTo, string $type = 'InvoicePayment'): void
    {
        unset($this->payments[$id]);
        $this->payments[$id] = [
            'Id' => $id,
            'Url' => 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID.'/payments/'.$id,
            'Value' => $value,
            'DocumentDate' => $date,
            'Contact' => ['Id' => $contactId, 'Url' => 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID.'/contacts/'.$contactId, 'Name' => 'Sample'],
            'CreatedDate' => $date,
            'UpdatedDate' => null,
            'Tender' => ['Id' => crc32($tender), 'Url' => 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID.'/tenders/'.crc32($tender), 'Name' => $tender],
            'Comment' => '',
            'PublicComment' => '',
            'AllocatedValue' => array_sum($allocatedTo),
            'RefundedAmount' => 0,
            'Type' => $type,
            'DonationId' => $type === 'DonationPayment' ? $id * 10 : null,
            'PaymentMethodID' => $methodId,
            'FieldValues' => [],
        ];
        $allocations = [];
        foreach ($allocatedTo as $invoice => $amount) {
            $allocations[] = ['Id' => $id * 100 + count($allocations), 'Value' => $amount, 'Invoice' => ['Id' => $invoice, 'Url' => ''], 'Payment' => ['Id' => $id, 'Url' => ''], 'PaymentType' => 'InvoicePayment'];
        }
        $this->allocations[$id] = $allocations;
    }

    /**
     * Remove an invoice, as when it is voided or deleted on the account.
     *
     * @param  int  $id  Its id.
     */
    public function removeInvoice(int $id): void
    {
        unset($this->invoices[$id]);
    }

    /**
     * Remove a contact, as when it is deleted on the account.
     *
     * @param  int  $id  Its id.
     */
    public function remove(int $id): void
    {
        $this->contacts = array_values(array_filter($this->contacts, static fn (array $contact): bool => $contact['Id'] !== $id));
    }

    /**
     * Every request made, in order, with its answer.
     *
     * @return list<Request>
     */
    public function requests(): array
    {
        return array_values(array_map(static fn (array $pair): Request => $pair[0], $this->http->recorded()->all()));
    }

    /**
     * The answer to one request, as the documentation gives it.
     *
     * @param  Request  $request  The request.
     */
    private function answer(Request $request): mixed
    {
        if ($request->url() === AccountApi::TOKEN_ADDRESS) {
            if ($request->method() !== 'POST' || ! $request->hasHeader('Authorization', 'Basic '.base64_encode('APIKEY:'.self::KEY)) || $request->data() !== ['grant_type' => 'client_credentials', 'scope' => 'auto']) {
                return Factory::response(['error' => 'invalid_client'], 401);
            }
            $this->tokensIssued++;

            return Factory::response([
                'access_token' => 'recorded-token-'.$this->tokensIssued,
                'token_type' => 'Bearer',
                'expires_in' => self::TOKEN_SECONDS,
                'refresh_token' => null,
                'Permissions' => [['AccountId' => self::ACCOUNT_ID, 'SecurityProfileId' => 1, 'AvailableScopes' => ['contacts_view', 'finances_view', 'events_view']]],
            ]);
        }
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if ($path === '/v2.3/accounts/'.self::ACCOUNT_ID.'/contactfields' && $request->method() === 'GET' && $request->hasHeader('Authorization', 'Bearer recorded-token-'.$this->tokensIssued)) {
            return Factory::response(array_map(static fn (string $name): array => ['Id' => crc32($name), 'FieldName' => $name, 'SystemCode' => 'custom-'.crc32($name), 'Type' => 'String'], self::FIELDS));
        }
        $money = $this->moneyAnswer($request, $path);
        if ($money !== null) {
            return $money;
        }
        if ($path !== '/v2.3/accounts/'.self::ACCOUNT_ID.'/contacts' || $request->method() !== 'GET' || ! $request->hasHeader('Authorization', 'Bearer recorded-token-'.$this->tokensIssued)) {
            return Factory::response(['message' => 'Not found.'], 404);
        }
        if ($this->contactsStatus !== null || $this->contactsBody !== null) {
            return Factory::response($this->contactsBody ?? '', $this->contactsStatus ?? 200);
        }
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        if (($query['$async'] ?? null) !== 'false') {
            return Factory::response(['ResultId' => 'recorded-result', 'ResultUrl' => 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID.'/contacts?resultId=recorded-result', 'ProcessingState' => 'Waiting']);
        }
        if (($query['idsOnly'] ?? null) === 'true') {
            return Factory::response(['ContactIdentifiers' => array_map(static fn (array $contact): mixed => $contact['Id'], $this->contacts)]);
        }
        $top = min(100, max(1, (int) ($query['$top'] ?? 100)));
        $filter = $query['$filter'] ?? null;
        if (is_string($filter)) {
            if (preg_match('/^Id in \[(\d+(?:,\d+)*)\]$/', $filter, $match) !== 1) {
                return Factory::response(['code' => 'Validation', 'message' => 'The filter cannot be read.'], 400);
            }
            $asked = array_map(intval(...), explode(',', $match[1]));
            $found = array_values(array_filter($this->contacts, static fn (array $contact): bool => in_array($contact['Id'], $asked, true)));

            return Factory::response(['Contacts' => array_slice($found, 0, $top)]);
        }

        return Factory::response(['code' => 'Validation', 'message' => 'This fake answers the list of contacts only by ids, as the plugin reads it.'], 400);
    }

    /**
     * The answer to a request for invoices, payments or allocations, as the documentation gives it; null
     * for any other request.
     *
     * @param  Request  $request  The request.
     * @param  string  $path  Its path.
     */
    private function moneyAnswer(Request $request, string $path): mixed
    {
        $account = '/v2.3/accounts/'.self::ACCOUNT_ID;
        if (preg_match('#^'.preg_quote($account, '#').'/(invoices|payments|paymentAllocations)(?:/(\d+))?$#', $path, $match) !== 1) {
            return null;
        }
        if ($request->method() !== 'GET' || ! $request->hasHeader('Authorization', 'Bearer recorded-token-'.$this->tokensIssued)) {
            return Factory::response(['message' => 'Not found.'], 404);
        }
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        if ($match[1] === 'paymentAllocations') {
            return Factory::response($this->allocations[(int) ($query['PaymentId'] ?? 0)] ?? []);
        }
        $invoices = $match[1] === 'invoices';
        $documents = $invoices ? $this->invoices : $this->payments;
        if (isset($match[2])) {
            $document = $documents[(int) $match[2]] ?? null;

            return $document === null ? Factory::response(['message' => 'Not found.'], 404) : Factory::response($document);
        }
        $contact = isset($query['contactId']) ? (int) $query['contactId'] : null;
        $voided = ($query['includeVoided'] ?? null) === 'true';
        $listed = array_values(array_filter($documents, static fn (array $document): bool => ($contact === null || $document['Contact']['Id'] === $contact) && (! $invoices || $voided || $document['VoidedDate'] === null)));
        if (($query['idsOnly'] ?? null) === 'true') {
            return Factory::response([$invoices ? 'InvoiceIdentifiers' : 'PaymentIdentifiers' => array_map(static fn (array $document): int => $document['Id'], $listed)]);
        }
        $skip = max(0, (int) ($query['$skip'] ?? 0));
        $top = min(100, max(1, (int) ($query['$top'] ?? 100)));

        return Factory::response([$invoices ? 'Invoices' : 'Payments' => array_slice($listed, $skip, $top)]);
    }
}
