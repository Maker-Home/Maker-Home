<?php

declare(strict_types=1);

namespace Providers\WildApricot\Tests;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Providers\WildApricot\AccountApi;

/**
 * The account's API as the vendor documents it, faked in Laravel's HTTP client from recorded shapes: the
 * token address answers a token for the key it holds, and the list of contacts answers synchronously, a
 * page by `$top` (at most 100) and `$skip`, under the `Contacts` wrapper. Every request is kept.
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

    /** @var list<array<string, mixed>> The contacts, in the account's order. */
    private array $contacts = [];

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
        foreach ($fields as $name => $value) {
            $values[] = ['FieldName' => $name, 'Value' => $value, 'SystemCode' => 'custom-'.crc32($name)];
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
        $top = min(100, max(1, (int) ($query['$top'] ?? 100)));
        $skip = max(0, (int) ($query['$skip'] ?? 0));

        return Factory::response(['Contacts' => array_slice($this->contacts, $skip, $top)]);
    }
}
