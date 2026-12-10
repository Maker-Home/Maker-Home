<?php

declare(strict_types=1);

namespace Plugins\QuickBooks;

use App\Contracts\Capabilities\PluginTimedOut;
use App\Support\Money\Currencies;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Psr\Log\LoggerInterface;

/**
 * QuickBooks Online's Accounting API and Intuit's OAuth endpoints, as this plugin calls them (docs/design.md
 * QBO-1, QBO-10; section 21, Intuit's developer documentation): one checked call each, over https to Intuit's
 * own fixed hosts, with the certificate checked and no redirect followed. A refusal is read from the body's
 * `Fault` ({@see QuickBooksFault}), and Intuit's id of the request, `intuit_tid`, goes to the log.
 *
 * Money is never a float here (docs/codingStandards.md): an amount is written into a request as the decimal
 * text of its minor units ({@see amount()}), and an amount read back is read from the body's text.
 */
final readonly class QuickBooksApi
{
    /** The API of a real company. */
    public const string PRODUCTION = 'https://quickbooks.api.intuit.com';

    /** The API of a sandbox company. */
    public const string SANDBOX = 'https://sandbox-quickbooks.api.intuit.com';

    /** Where the admin grants access. */
    public const string AUTHORIZE = 'https://appcenter.intuit.com/connect/oauth2';

    /** Where a code or a refresh token is exchanged for tokens. */
    public const string TOKENS = 'https://oauth.platform.intuit.com/oauth2/v1/tokens/bearer';

    /** Where a token is revoked. */
    public const string REVOKE = 'https://developer.api.intuit.com/v2/oauth2/tokens/revoke';

    /** The only scope asked for (QBO-1). */
    public const string SCOPE = 'com.intuit.quickbooks.accounting';

    /** The API's minor version every call names. */
    public const string MINOR_VERSION = '75';

    /** The most rows one query answers. */
    public const int PAGE_ROWS = 1000;

    /** The longest one call waits, in seconds. */
    private const int TIMEOUT_SECONDS = 20;

    /** The fields whose numbers are amounts, read as text. */
    private const string AMOUNT_FIELDS = 'Amount|CurrentBalance|TotalAmt|Balance|UnitPrice';

    /**
     * @param  Factory  $http  Laravel's HTTP client, the plugin's own.
     * @param  LoggerInterface  $log  The log, given no token and no amount.
     */
    public function __construct(
        private Factory $http,
        private LoggerInterface $log,
    ) {}

    /**
     * An amount as QuickBooks reads it: a marker {@see encode()} writes as the decimal text of the major unit.
     *
     * @param  int  $minor  The amount in minor units.
     * @param  string  $currency  Its currency.
     */
    public static function amount(int $minor, string $currency): string
    {
        $decimals = Currencies::decimals($currency);
        $digits = str_pad((string) abs($minor), $decimals + 1, '0', STR_PAD_LEFT);
        $text = $decimals === 0 ? $digits : substr($digits, 0, -$decimals).'.'.substr($digits, -$decimals);

        return '@amount:'.($minor < 0 ? '-' : '').$text.'@';
    }

    /**
     * A JSON body, each amount marker written as a bare number.
     *
     * @param  array<string, mixed>  $body  The body.
     */
    public static function encode(array $body): string
    {
        $json = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return (string) preg_replace('/"@amount:(-?[0-9]+(?:\.[0-9]+)?)@"/', '$1', $json);
    }

    /**
     * A body decoded, each amount kept as its text.
     *
     * @param  string  $text  The body's text.
     * @return array<array-key, mixed>
     */
    public static function decode(string $text): array
    {
        $quoted = (string) preg_replace('/"('.self::AMOUNT_FIELDS.')"\s*:\s*(-?[0-9]+(?:\.[0-9]+)?)/', '"$1":"$2"', $text);
        $decoded = json_decode($quoted, true, 64);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * An amount read as text, in minor units of a currency.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $text  The amount's text, as {@see decode()} kept it.
     * @param  string  $currency  The currency.
     */
    public static function minorOf(mixed $text, string $currency): ?int
    {
        if (! is_string($text) || preg_match('/^(-?)([0-9]+)(?:\.([0-9]+))?$/', $text, $parts) !== 1) {
            return null;
        }
        $decimals = Currencies::decimals($currency);
        $fraction = str_pad(substr($parts[3] ?? '', 0, $decimals), $decimals, '0');

        return (int) ($parts[1].ltrim($parts[2].$fraction, '0') ?: '0');
    }

    /**
     * Ask Intuit's token endpoint: exchange a code, or renew with a refresh token.
     *
     * @param  string  $clientId  The app's client id.
     * @param  string  $clientSecret  The app's client secret.
     * @param  array<string, string>  $form  The form: grant_type and the code or refresh token.
     * @return array<array-key, mixed>|QuickBooksFault The tokens' answer: access_token, refresh_token, expires_in, x_refresh_token_expires_in.
     *
     * @throws PluginTimedOut When Intuit cannot be reached in time.
     */
    public function tokens(string $clientId, #[\SensitiveParameter] string $clientSecret, #[\SensitiveParameter] array $form): array|QuickBooksFault
    {
        $response = $this->send('tokens', fn (PendingRequest $request): Response => $request->withBasicAuth($clientId, $clientSecret)->asForm()->acceptJson()->post(self::TOKENS, $form));
        $body = self::decode($response->body());
        if ($response->status() !== 200 || ! is_string($body['access_token'] ?? null) || ! is_string($body['refresh_token'] ?? null)) {
            $error = is_string($body['error'] ?? null) ? $body['error'] : 'status '.$response->status();

            return new QuickBooksFault($response->status() === 200 ? 502 : ($response->status() === 400 ? 401 : $response->status()), $error, 'Intuit refused the sign-in: '.$error.'.', '', null, $response->header('intuit_tid') ?: null);
        }

        return $body;
    }

    /**
     * Ask Intuit to revoke a token.
     *
     * @param  string  $clientId  The app's client id.
     * @param  string  $clientSecret  The app's client secret.
     * @param  string  $token  The refresh token.
     *
     * @throws PluginTimedOut When Intuit cannot be reached in time.
     */
    public function revoke(string $clientId, #[\SensitiveParameter] string $clientSecret, #[\SensitiveParameter] string $token): bool
    {
        return $this->send('revoke', fn (PendingRequest $request): Response => $request->withBasicAuth($clientId, $clientSecret)->acceptJson()->asJson()->post(self::REVOKE, ['token' => $token]))->status() === 200;
    }

    /**
     * Call the Accounting API of one company.
     *
     * @param  QuickBooksCompany  $company  The company and its access token.
     * @param  string  $method  GET or POST.
     * @param  string  $path  The path after the company, such as `salesreceipt`.
     * @param  array<string, string>  $query  The query, but the minor version, which every call names.
     * @param  ?array<string, mixed>  $body  The JSON body of a POST.
     * @return array<array-key, mixed>|QuickBooksFault The decoded answer.
     *
     * @throws PluginTimedOut When QuickBooks cannot be reached in time.
     */
    public function call(QuickBooksCompany $company, string $method, string $path, array $query = [], ?array $body = null): array|QuickBooksFault
    {
        $address = $company->base().'/v3/company/'.rawurlencode($company->realmId).'/'.$path.'?'.http_build_query([...$query, 'minorversion' => self::MINOR_VERSION]);
        $response = $this->send($path, fn (PendingRequest $request): Response => $method === 'GET'
            ? $request->withToken($company->accessToken)->acceptJson()->get($address)
            : $request->withToken($company->accessToken)->acceptJson()->withBody(self::encode($body ?? []), 'application/json')->post($address));

        return $this->answerOf($response, $path);
    }

    /**
     * Upload a file to the company and attach it (QBO-3): a multipart request of the attachable's metadata and the file.
     *
     * @param  QuickBooksCompany  $company  The company.
     * @param  array<string, mixed>  $metadata  The attachable.
     * @param  string  $fileName  The file's name.
     * @param  string  $contentType  Its media type.
     * @param  string  $bytes  Its bytes, held in memory alone.
     * @param  string  $requestId  The request id.
     * @return array<array-key, mixed>|QuickBooksFault
     *
     * @throws PluginTimedOut When QuickBooks cannot be reached in time.
     */
    public function upload(QuickBooksCompany $company, array $metadata, string $fileName, string $contentType, #[\SensitiveParameter] string $bytes, string $requestId): array|QuickBooksFault
    {
        $address = $company->base().'/v3/company/'.rawurlencode($company->realmId).'/upload?'.http_build_query(['requestid' => $requestId, 'minorversion' => self::MINOR_VERSION]);
        $response = $this->send('upload', fn (PendingRequest $request): Response => $request->withToken($company->accessToken)->acceptJson()
            ->attach('file_metadata_01', self::encode($metadata), 'metadata.json', ['Content-Type' => 'application/json'])
            ->attach('file_content_01', $bytes, $fileName, ['Content-Type' => $contentType])
            ->post($address));

        return $this->answerOf($response, 'upload');
    }

    /**
     * Every row of a query, page by page.
     *
     * @param  QuickBooksCompany  $company  The company.
     * @param  string  $entity  The entity, such as `Account`.
     * @param  string  $where  The query's condition, empty for none; values already quoted with {@see quote()}.
     * @param  int  $most  The most rows read.
     * @return list<array<array-key, mixed>>|QuickBooksFault
     *
     * @throws PluginTimedOut When QuickBooks cannot be reached in time.
     */
    public function query(QuickBooksCompany $company, string $entity, string $where = '', int $most = self::PAGE_ROWS): array|QuickBooksFault
    {
        $rows = [];
        for ($start = 1; $start <= $most; $start += self::PAGE_ROWS) {
            $statement = 'SELECT * FROM '.$entity.($where === '' ? '' : ' WHERE '.$where).' STARTPOSITION '.$start.' MAXRESULTS '.min(self::PAGE_ROWS, $most - $start + 1);
            $answer = $this->call($company, 'GET', 'query', ['query' => $statement]);
            if ($answer instanceof QuickBooksFault) {
                return $answer;
            }
            $page = $answer['QueryResponse'][$entity] ?? [];
            $page = is_array($page) ? array_values(array_filter($page, 'is_array')) : [];
            $rows = [...$rows, ...$page];
            if (count($page) < self::PAGE_ROWS) {
                break;
            }
        }

        return $rows;
    }

    /**
     * A value quoted for a query: in single quotes, a quote within escaped.
     *
     * @param  string  $value  The value.
     */
    public static function quote(string $value): string
    {
        return "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $value)."'";
    }

    /**
     * Send one request with the checks every call takes.
     *
     * @param  string  $what  What is asked, for the log.
     * @param  \Closure(PendingRequest): Response  $request  Makes the request.
     *
     * @throws PluginTimedOut When the host cannot be reached in time.
     */
    private function send(string $what, \Closure $request): Response
    {
        try {
            $response = $request($this->http->withOptions([
                'verify' => true,
                'allow_redirects' => false,
                'protocols' => ['https'],
                'timeout' => self::TIMEOUT_SECONDS,
                'connect_timeout' => self::TIMEOUT_SECONDS,
            ]));
        } catch (HttpClientException|GuzzleException) {
            throw new PluginTimedOut("QuickBooks' {$what} could not be reached in time.");
        }
        $this->log->info('QuickBooks called', ['what' => $what, 'status' => $response->status(), 'intuitTid' => $response->header('intuit_tid') ?: null]);

        return $response;
    }

    /**
     * An answer decoded, or its fault.
     *
     * @param  Response  $response  The answer.
     * @param  string  $what  What was asked.
     * @return array<array-key, mixed>|QuickBooksFault
     */
    private function answerOf(Response $response, string $what): array|QuickBooksFault
    {
        $body = self::decode($response->body());
        $tid = $response->header('intuit_tid') ?: null;
        if ($response->status() !== 200 || isset($body['Fault'])) {
            $fault = QuickBooksFault::of($response->status(), $body, $tid);
            $this->log->info('QuickBooks refused a call', ['what' => $what, 'code' => $fault->code, 'intuitTid' => $tid]);

            return $fault;
        }

        return $body;
    }
}
