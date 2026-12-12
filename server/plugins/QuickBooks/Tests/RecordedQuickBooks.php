<?php

declare(strict_types=1);

namespace Plugins\QuickBooks\Tests;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Plugins\QuickBooks\QuickBooksApi;

/**
 * QuickBooks Online and Intuit's OAuth endpoints, recorded (docs/design.md QBO-1 to QBO-10; codingStandards,
 * Tests): a company held in memory that answers as Intuit's documentation gives. It makes objects with ids of
 * its own, answers a repeat of a request id with the first answer (QBO-10, to confirm), reads objects back,
 * runs the few query conditions the plugin writes, voids and deletes, keeps uploads, renews tokens by
 * replacing the refresh token, and answers a fault a test lines up for a path, in `Fault.Error[0]`'s shape.
 */
final class RecordedQuickBooks
{
    /** The app's client id. */
    public const string CLIENT_ID = 'ABjKx9QbClientIdForTests0000000000000000000';

    /** The app's client secret, which a test looks for where it must not be. */
    public const string CLIENT_SECRET = 'qbSecretForTests1234567890abcdefABCDEF';

    /** The company's realm id. */
    public const string REALM = '9130354874519206';

    /** Laravel's HTTP client, answering from here. */
    public readonly Factory $http;

    /** @var array<string, array<array-key, array<array-key, mixed>>> The objects, by entity and id. */
    public array $objects = [];

    /** @var list<array{entity: string, metadata: array<array-key, mixed>, name: string, type: string, bytes: string}> What was uploaded. */
    public array $uploads = [];

    /** @var list<Request> Every request, in order. */
    public array $requests = [];

    /** @var array<string, array{int, string, string}> A fault to answer once, by the path's first word: status, code, message. */
    public array $faults = [];

    /** The refresh token Intuit holds now. */
    public string $refreshToken = 'refresh-0';

    /** How many renewals were answered. */
    public int $renewals = 0;

    /** Whether the next renewal is refused, as an ended refresh token is. */
    public bool $refuseRenewal = false;

    /** @var array<string, string> The answer each request id was given, by the id. */
    private array $answered = [];

    /** The last id made. */
    private int $lastId = 100;

    /**
     * A company with its lists.
     */
    public function __construct()
    {
        $this->http = new Factory;
        $this->http->fake(fn (Request $request): PromiseInterface => $this->respond($request));
        foreach ([['35', 'Checking', 'Bank'], ['36', 'Undeposited Funds', 'Other Current Asset'], ['37', 'Square Clearing', 'Bank'], ['60', 'Bank Fees', 'Expense'], ['61', 'Chargebacks', 'Expense'], ['62', 'Instructor Pay', 'Expense'], ['63', 'Supplies', 'Expense'], ['64', 'Reimbursements', 'Expense'], ['70', 'Member Credit', 'Other Current Liability'], ['71', 'Sales Tax Payable', 'Other Current Liability'], ['80', 'Membership Income', 'Income']] as [$id, $name, $type]) {
            $this->objects['Account'][$id] = ['Id' => $id, 'Name' => $name, 'FullyQualifiedName' => $name, 'AccountType' => $type, 'Active' => true, 'CurrentBalance' => '0.00', 'CurrencyRef' => ['value' => 'USD'], 'SyncToken' => '0'];
        }
        foreach ([['1', 'Dues'], ['2', 'Fees'], ['3', 'Sales tax'], ['4', 'Credit']] as [$id, $name]) {
            $this->objects['Item'][$id] = ['Id' => $id, 'Name' => $name, 'FullyQualifiedName' => $name, 'Type' => 'Service', 'Active' => true, 'IncomeAccountRef' => ['value' => '80', 'name' => 'Membership Income'], 'SyncToken' => '0'];
        }
        $this->objects['PaymentMethod']['5'] = ['Id' => '5', 'Name' => 'Check', 'Active' => true, 'SyncToken' => '0'];
        $this->objects['CompanyInfo'][self::REALM] = ['Id' => self::REALM, 'CompanyName' => 'Sandbox Company_US_1', 'SyncToken' => '0'];
    }

    /**
     * The bodies of the requests to a path's first word, decoded.
     *
     * @param  string  $entity  The path's first word, such as `salesreceipt`.
     * @return list<array<array-key, mixed>>
     */
    public function bodiesTo(string $entity): array
    {
        $bodies = [];
        foreach ($this->requests as $request) {
            if ($request->method() === 'POST' && str_contains($request->url(), '/'.$entity.'?')) {
                $bodies[] = QuickBooksApi::decode($request->body());
            }
        }

        return $bodies;
    }

    /**
     * The last request made.
     */
    public function lastRequest(): Request
    {
        $last = end($this->requests);
        if ($last === false) {
            throw new \LogicException('No request was made.');
        }

        return $last;
    }

    /**
     * The objects of an entity, by id.
     *
     * @param  string  $entity  The entity.
     * @return array<array-key, array<array-key, mixed>>
     */
    public function of(string $entity): array
    {
        return $this->objects[$entity] ?? [];
    }

    /**
     * Answer one request.
     *
     * @param  Request  $request  The request.
     */
    private function respond(Request $request): PromiseInterface
    {
        $this->requests[] = $request;
        $url = $request->url();
        if ($url === QuickBooksApi::TOKENS) {
            return $this->tokens($request);
        }
        if ($url === QuickBooksApi::REVOKE) {
            return Factory::response('', 200);
        }
        if (preg_match('#^https://sandbox-quickbooks\.api\.intuit\.com/v3/company/([0-9]+)/([a-z]+)(?:/([^?]+))?\?(.*)$#', $url, $parts) !== 1) {
            return Factory::response('', 404);
        }
        [, , $path, $id, $queryText] = $parts;
        parse_str($queryText, $query);
        if (! str_starts_with((string) $request->header('Authorization')[0], 'Bearer access-')) {
            return self::fault(401, '3200', 'message=AuthenticationFailed; errorCode=003200; statusCode=401');
        }
        if (isset($this->faults[$path])) {
            [$status, $code, $message] = $this->faults[$path];
            unset($this->faults[$path]);

            return self::fault($status, $code, $message);
        }
        $requestId = is_string($query['requestid'] ?? null) ? $query['requestid'] : null;
        if ($requestId !== null && isset($this->answered[$requestId])) {
            return Factory::response($this->answered[$requestId], 200);
        }
        $answer = match (true) {
            $path === 'query' => $this->query(is_string($query['query'] ?? null) ? $query['query'] : ''),
            $path === 'upload' => $this->upload($request),
            $request->method() === 'GET' => $this->read($path, rawurldecode((string) $id)),
            isset($query['operation']) => $this->remove($path, QuickBooksApi::decode($request->body())),
            default => $this->make($path, QuickBooksApi::decode($request->body())),
        };
        if ($requestId !== null && is_string($answer)) {
            $this->answered[$requestId] = $answer;
        }

        return is_string($answer) ? Factory::response($answer, 200, ['intuit_tid' => 'tid-'.count($this->requests)]) : $answer;
    }

    /**
     * Intuit's token endpoint.
     *
     * @param  Request  $request  The request.
     */
    private function tokens(Request $request): PromiseInterface
    {
        parse_str($request->body(), $form);
        $basic = 'Basic '.base64_encode(self::CLIENT_ID.':'.self::CLIENT_SECRET);
        if (($request->header('Authorization')[0] ?? '') !== $basic) {
            return Factory::response(['error' => 'invalid_client'], 401);
        }
        $grant = $form['grant_type'] ?? '';
        $good = ($grant === 'authorization_code' && ($form['code'] ?? '') === 'good-code')
            || ($grant === 'refresh_token' && ($form['refresh_token'] ?? '') === $this->refreshToken && ! $this->refuseRenewal);
        if (! $good) {
            return Factory::response(['error' => 'invalid_grant'], 400);
        }
        if ($grant === 'refresh_token') {
            $this->renewals++;
        }
        $this->refreshToken = 'refresh-'.($this->renewals + 1);

        return Factory::response(['token_type' => 'bearer', 'access_token' => 'access-'.$this->renewals, 'refresh_token' => $this->refreshToken, 'expires_in' => 3600, 'x_refresh_token_expires_in' => 8726400], 200);
    }

    /**
     * Run a query: the conditions the plugin writes, the rest of a condition read as true.
     *
     * @param  string  $statement  The query.
     */
    private function query(string $statement): string
    {
        if (preg_match('/^SELECT \* FROM ([A-Za-z]+)(?: WHERE (.*?))? STARTPOSITION ([0-9]+) MAXRESULTS ([0-9]+)$/', $statement, $parts) !== 1) {
            return (string) json_encode(['Fault' => ['Error' => [['Message' => 'QueryParserError', 'code' => '4000']]]]);
        }
        $entity = $parts[1];
        $rows = array_values(array_filter($this->objects[$entity] ?? [], static fn (array $row): bool => ($row['status'] ?? '') !== 'Deleted'));
        foreach (preg_split('/ AND /', $parts[2]) ?: [] as $condition) {
            if (preg_match('/^AccountType (?:IN \\((.*)\\)|= (.*))$/', trim($condition), $types) === 1) {
                $allowed = array_map(static fn (string $type): string => trim($type, " '"), explode(',', $types[1] !== '' ? $types[1] : ($types[2] ?? '')));
                $rows = array_values(array_filter($rows, static fn (array $row): bool => in_array($row['AccountType'] ?? '', $allowed, true)));

                continue;
            }
            if (preg_match("/^AttachableRef\\.EntityRef\\.Value = '(.*)'$/", trim($condition), $match) === 1) {
                $rows = array_values(array_filter($rows, static fn (array $row): bool => (string) ($row['AttachableRef'][0]['EntityRef']['value'] ?? '') === $match[1]));

                continue;
            }
            if (preg_match("/^(DocNumber|DisplayName|TxnDate) (=|LIKE|>=|<=) '(.*)'$/", trim($condition), $match) !== 1) {
                continue;
            }
            [, $field, $operator, $value] = $match;
            $value = str_replace("\\'", "'", $value);
            $rows = array_values(array_filter($rows, static fn (array $row): bool => match ($operator) {
                '=' => (string) ($row[$field] ?? '') === $value,
                'LIKE' => str_ends_with((string) ($row[$field] ?? ''), ltrim($value, '%')),
                '>=' => (string) ($row[$field] ?? '') >= $value,
                default => (string) ($row[$field] ?? '') <= $value,
            }));
        }
        $rows = array_slice($rows, (int) $parts[3] - 1, (int) $parts[4]);

        return (string) json_encode(['QueryResponse' => $rows === [] ? [] : [$entity => $rows], 'time' => '2026-11-02T10:00:00.000-07:00'], JSON_UNESCAPED_SLASHES);
    }

    /**
     * Read one object; a deleted or unknown one is fault 610.
     *
     * @param  string  $path  The entity, in lower case.
     * @param  string  $id  Its id.
     */
    private function read(string $path, string $id): string|PromiseInterface
    {
        $entity = $this->entityOf($path);
        $object = $this->objects[$entity][$id] ?? null;
        if ($object === null || ($object['status'] ?? '') === 'Deleted') {
            return self::fault(400, '610', 'Object Not Found', 'Something you\'re trying to use has been made inactive. Check the fields with accounts, customers, items, vendors or employees.');
        }

        return (string) json_encode([$entity => $object], JSON_UNESCAPED_SLASHES);
    }

    /**
     * Make an object; a reference to a list entry it does not hold is fault 2500, a name in use 6240.
     *
     * @param  string  $path  The entity, in lower case.
     * @param  array<array-key, mixed>  $body  The object.
     */
    private function make(string $path, array $body): string|PromiseInterface
    {
        $entity = $this->entityOf($path);
        foreach (['DepositToAccountRef', 'AccountRef', 'FromAccountRef', 'ToAccountRef'] as $field) {
            $value = $body[$field]['value'] ?? null;
            if (is_string($value) && ! isset($this->objects['Account'][$value])) {
                return self::fault(400, '2500', 'Invalid Reference Id', 'Invalid Reference Id : Accounts element id '.$value.' not found');
            }
        }
        if (isset($body['DisplayName'])) {
            foreach (['Customer', 'Vendor'] as $named) {
                foreach ($this->objects[$named] ?? [] as $other) {
                    if ($other['DisplayName'] === $body['DisplayName'] && ($other['status'] ?? '') !== 'Deleted') {
                        return self::fault(400, '6240', 'Duplicate Name Exists Error', 'The name supplied already exists. : Another customer, vendor or employee is already using this name.');
                    }
                }
            }
        }
        $id = (string) ++$this->lastId;
        $total = 0.0;
        foreach (is_array($body['Line'] ?? null) ? $body['Line'] : [] as $line) {
            $total += (float) ($line['Amount'] ?? 0);
        }
        $this->objects[$entity][$id] = [...$body, 'Id' => $id, 'SyncToken' => '0', 'TotalAmt' => number_format($total, 2, '.', '')];

        return (string) json_encode([$entity => $this->objects[$entity][$id]], JSON_UNESCAPED_SLASHES);
    }

    /**
     * Void or delete an object; one already gone is fault 610.
     *
     * @param  string  $path  The entity, in lower case.
     * @param  array<array-key, mixed>  $body  `{Id, SyncToken}`.
     */
    private function remove(string $path, array $body): string|PromiseInterface
    {
        $entity = $this->entityOf($path);
        $id = (string) ($body['Id'] ?? '');
        if (! isset($this->objects[$entity][$id]) || ($this->objects[$entity][$id]['status'] ?? '') === 'Deleted') {
            return self::fault(400, '610', 'Object Not Found', 'Object Not Found : Something you\'re trying to use has been made inactive.');
        }
        $this->objects[$entity][$id]['status'] = 'Deleted';

        return (string) json_encode([$entity => ['Id' => $id, 'status' => 'Deleted']]);
    }

    /**
     * Keep an upload.
     *
     * @param  Request  $request  The multipart request.
     */
    private function upload(Request $request): string
    {
        $metadata = [];
        $file = ['name' => '', 'type' => '', 'bytes' => ''];
        foreach ($request->data() as $part) {
            if (($part['name'] ?? '') === 'file_metadata_01') {
                $metadata = QuickBooksApi::decode((string) $part['contents']);
            }
            if (($part['name'] ?? '') === 'file_content_01') {
                $file = ['name' => (string) ($part['filename'] ?? ''), 'type' => (string) ($part['headers']['Content-Type'] ?? ''), 'bytes' => (string) $part['contents']];
            }
        }
        $this->uploads[] = ['entity' => (string) ($metadata['AttachableRef'][0]['EntityRef']['type'] ?? ''), 'metadata' => $metadata, ...$file];
        $id = (string) ++$this->lastId;
        $this->objects['Attachable'][$id] = ['Id' => $id, 'FileName' => $file['name'], 'AttachableRef' => $metadata['AttachableRef'] ?? [], 'SyncToken' => '0'];

        return (string) json_encode(['AttachableResponse' => [['Attachable' => ['Id' => $id, 'FileName' => $file['name']]]]]);
    }

    /**
     * The entity a path names.
     *
     * @param  string  $path  The path's first word.
     */
    private function entityOf(string $path): string
    {
        return match ($path) {
            'salesreceipt' => 'SalesReceipt',
            'refundreceipt' => 'RefundReceipt',
            'journalentry' => 'JournalEntry',
            'purchase' => 'Purchase',
            'transfer' => 'Transfer',
            'customer' => 'Customer',
            'vendor' => 'Vendor',
            'account' => 'Account',
            'item' => 'Item',
            'companyinfo' => 'CompanyInfo',
            default => ucfirst($path),
        };
    }

    /**
     * A fault, as QuickBooks answers one.
     *
     * @param  int  $status  The status.
     * @param  string  $code  The code.
     * @param  string  $message  The message.
     * @param  string  $detail  The detail.
     */
    private static function fault(int $status, string $code, string $message, string $detail = ''): PromiseInterface
    {
        return Factory::response(['Fault' => ['Error' => [['Message' => $message, 'Detail' => $detail === '' ? $message : $detail, 'code' => $code]], 'type' => 'ValidationFault'], 'time' => '2026-11-02T10:00:00.000-07:00'], $status, ['intuit_tid' => '1-abc-'.$code]);
    }
}
