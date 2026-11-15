<?php

declare(strict_types=1);

namespace Plugins\Twilio\Tests;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Plugins\Twilio\TwilioApi;

/**
 * Twilio's REST API as its reference documents it, faked in Laravel's HTTP client from recorded shapes:
 * creating a message, a form posted with the API key as basic authentication, answered 201 with the
 * message, whose `sid` is `SM` and 32 hexadecimal characters; and reading a Messaging Service, answered 200
 * with the service. A refusal is JSON with `code`, `message`, `more_info` and `status`, as Twilio's page on
 * its answers gives it: credentials it did not issue are 401 with code 20003; a number it refuses is
 * answered with that number's code, 21211 for one that is not valid, 21614 for one that is not a mobile
 * number, 21610 for one that opted out. Which status comes with each code is to confirm; 400 is recorded.
 * Every request is kept, and nothing leaves the process.
 */
final class RecordedTwilio
{
    /** The account. */
    public const string ACCOUNT = 'AC0123456789abcdef0123456789abcdef';

    /** The API key's id. */
    public const string KEY_SID = 'SK0123456789abcdef0123456789abcdef';

    /** The API key's secret, which a test looks for where it must not be. */
    public const string KEY_SECRET = 'kEySeCrEtOfTheApiKey0123456789ab';

    /** The Messaging Service. */
    public const string SERVICE = 'MG0123456789abcdef0123456789abcdef';

    /** A mobile number Twilio sends to. */
    public const string MOBILE = '+15550100001';

    /** A number that is not a valid one. */
    public const string INVALID = '+15550100002';

    /** A landline. */
    public const string LANDLINE = '+15550100003';

    /** A number that opted out at Twilio. */
    public const string OPTED_OUT = '+15550100004';

    /** Twilio's own words in a refusal, which a test looks for where they must not be. */
    public const string OWN_WORDS = 'Attempt to send to unsubscribed recipient';

    /** The HTTP client, faked. */
    public readonly Factory $http;

    /** The address the service gives for incoming messages. */
    public ?string $inboundAddress = TwilioHarness::CALL_ADDRESS;

    /** Whether the service says its sender is registered with the carriers. */
    public bool $registered = true;

    /** @var ?array{0: int, 1: ?int} The status and the code every request is refused with, where one is set; a null code is a body that is not JSON. */
    public ?array $refusal = null;

    /** Whether every request fails to connect. */
    public bool $unreachable = false;

    /** How many messages it took. */
    private int $taken = 0;

    /**
     * Fake the client.
     */
    public function __construct()
    {
        $this->http = new Factory;
        $this->http->fake(fn (Request $request): mixed => $this->answer($request));
    }

    /**
     * Every request made, in order.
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
        if ($this->unreachable) {
            return Factory::failedConnection('Could not resolve host: api.twilio.com')($request);
        }
        if ($this->refusal !== null) {
            [$status, $code] = $this->refusal;

            return $code === null ? Factory::response('<html>Service Unavailable</html>', $status, ['Content-Type' => 'text/html']) : self::refused($status, $code, 'A refusal of Twilio\'s own words.');
        }
        if (! $request->hasHeader('Authorization', 'Basic '.base64_encode(self::KEY_SID.':'.self::KEY_SECRET))) {
            return self::refused(401, 20003, 'Authenticate');
        }

        return match (true) {
            $request->method() === 'POST' && $request->url() === TwilioApi::API_ADDRESS.self::ACCOUNT.'/Messages.json' => $this->created($request),
            $request->method() === 'GET' && $request->url() === TwilioApi::MESSAGING_ADDRESS.self::SERVICE => $this->service(),
            default => self::refused(404, 20404, 'The requested resource was not found'),
        };
    }

    /**
     * The answer to creating a message, which takes a form.
     *
     * @param  Request  $request  The request.
     */
    private function created(Request $request): mixed
    {
        $data = $request->isForm() ? $request->data() : [];
        $to = $data['To'] ?? null;
        $refused = match ($to) {
            self::INVALID => [21211, 'Invalid \'To\' Phone Number'],
            self::LANDLINE => [21614, '\'To\' number is not a valid mobile number'],
            self::OPTED_OUT => [21610, self::OWN_WORDS],
            default => null,
        };
        if ($refused !== null) {
            return self::refused(400, $refused[0], $refused[1]);
        }
        $this->taken++;
        $sid = 'SM'.str_pad(dechex($this->taken), 32, '0', STR_PAD_LEFT);

        return Factory::response((string) json_encode([
            'account_sid' => self::ACCOUNT,
            'api_version' => '2010-04-01',
            'body' => $data['Body'] ?? null,
            'date_sent' => null,
            'direction' => 'outbound-api',
            'error_code' => null,
            'error_message' => null,
            'from' => null,
            'messaging_service_sid' => $data['MessagingServiceSid'] ?? null,
            'num_media' => '0',
            'num_segments' => '1',
            'price' => null,
            'price_unit' => 'USD',
            'sid' => $sid,
            'status' => 'accepted',
            'subresource_uris' => ['media' => '/2010-04-01/Accounts/'.self::ACCOUNT.'/Messages/'.$sid.'/Media.json'],
            'to' => $to,
            'uri' => '/2010-04-01/Accounts/'.self::ACCOUNT.'/Messages/'.$sid.'.json',
        ]), 201, ['Content-Type' => 'application/json']);
    }

    /**
     * The answer to reading the Messaging Service.
     */
    private function service(): mixed
    {
        return Factory::response((string) json_encode([
            'account_sid' => self::ACCOUNT,
            'sid' => self::SERVICE,
            'friendly_name' => 'Member texts',
            'inbound_request_url' => $this->inboundAddress,
            'inbound_method' => 'POST',
            'status_callback' => null,
            'us_app_to_person_registered' => $this->registered,
            'validity_period' => 14400,
            'url' => TwilioApi::MESSAGING_ADDRESS.self::SERVICE,
        ]), 200, ['Content-Type' => 'application/json']);
    }

    /**
     * A refusal of Twilio's, as its page on its answers gives it.
     *
     * @param  int  $status  The HTTP status.
     * @param  int  $code  Twilio's code.
     * @param  string  $message  Twilio's own words.
     */
    private static function refused(int $status, int $code, string $message): mixed
    {
        return Factory::response((string) json_encode(['code' => $code, 'message' => $message, 'more_info' => "https://www.twilio.com/docs/errors/{$code}", 'status' => $status]), $status, ['Content-Type' => 'application/json']);
    }
}
