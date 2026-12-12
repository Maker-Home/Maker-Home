<?php

declare(strict_types=1);

namespace Plugins\PayPal;

use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * One read of PayPal's transaction search, made for one page of payouts ({@see PayPalReading}) or of
 * subscription payments ({@see PayPalSubscriptionPayments}): it holds
 * the read's access token, the one the API keeps ({@see PayPalApi::accessToken()}), so the pages of one
 * reading share a token until it nears its end, and what the read found
 * that did not fit and is said once for the whole read, in a warning that names event codes and statuses
 * alone, never an amount, an id or a payer.
 *
 * A search PayPal answers with 401 asks one new token, which the API then keeps, and is made once more
 * with it; a second 401 is answered as it came. The token is never logged, nor kept anywhere but in the
 * API's object.
 */
final class PayPalSearchRead
{
    /** @var array<string, true> The event codes whose fee was not of the sign expected, as keys. */
    private array $oddFees = [];

    /** @var array<string, true> The pairs of event codes of two records with one id that differ, as keys. */
    private array $clashes = [];

    /** @var array<string, int> How many payments of a status other than completed were counted in no figure, by status. */
    private array $otherStatuses = [];

    /**
     * @param  PayPalApi  $api  PayPal's REST API.
     * @param  PayPalSettings  $settings  The settings, which {@see PayPalSettings::callRefusal()} passed.
     * @param  string  $token  The read's access token.
     */
    private function __construct(
        private readonly PayPalApi $api,
        private readonly PayPalSettings $settings,
        #[\SensitiveParameter] private string $token,
    ) {}

    /**
     * Begin a read with the access token the API keeps, asked for here where it keeps none fit to use.
     *
     * @param  PayPalApi  $api  PayPal's REST API.
     * @param  PayPalSettings  $settings  The settings, which {@see PayPalSettings::callRefusal()} passed.
     * @return self|Refusal The refusal where PayPal gave no access token, and then nothing else is sent.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit.
     */
    public static function begin(PayPalApi $api, PayPalSettings $settings): self|Refusal
    {
        $token = $api->accessToken($settings);

        return $token instanceof Refusal ? $token : new self($api, $settings, $token);
    }

    /**
     * One page of the search over a time, with the read's token; one 401 asks a new token and the search is
     * made again with it.
     *
     * @param  \DateTimeImmutable  $from  The first moment.
     * @param  \DateTimeImmutable  $until  The last moment, at most 31 days after the first.
     * @param  int  $page  Which page, from 1.
     * @param  string  $fields  The groups of fields asked for, as PayPal's `fields` names them, joined by commas.
     * @param  int  $pageSize  How many records a page holds, 1 to {@see PayPalApi::SEARCH_PAGE_SIZE}.
     * @return PayPalResponse|Refusal The refusal where PayPal gave no new token after a 401.
     *
     * @throws PluginTimedOut When PayPal cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit.
     */
    public function search(\DateTimeImmutable $from, \DateTimeImmutable $until, int $page, string $fields = PayPalApi::SEARCH_FIELDS, int $pageSize = PayPalApi::SEARCH_PAGE_SIZE): PayPalResponse|Refusal
    {
        $response = $this->api->searchTransactions($this->settings, $this->token, $from, $until, $page, $fields, $pageSize);
        if ($response->status !== 401) {
            return $response;
        }
        $token = $this->api->accessToken($this->settings, true);
        if ($token instanceof Refusal) {
            return $token;
        }
        $this->token = $token;

        return $this->api->searchTransactions($this->settings, $this->token, $from, $until, $page, $fields, $pageSize);
    }

    /**
     * Note a record whose fee was not of the sign expected for its event code.
     *
     * @param  string  $code  Its event code.
     */
    public function noteOddFee(string $code): void
    {
        $this->oddFees[$code] = true;
    }

    /**
     * Note two records with one id that differ in amount or event code; the first is kept.
     *
     * @param  string  $kept  The event code of the one kept.
     * @param  string  $dropped  The event code of the one left out.
     */
    public function noteClash(string $kept, string $dropped): void
    {
        $this->clashes[$kept.' and '.$dropped] = true;
    }

    /**
     * Note a payment of a status other than completed, counted in no figure.
     *
     * @param  string  $status  Its status, or an empty text for none.
     */
    public function noteOtherStatus(string $status): void
    {
        $status = $status === '' ? 'none' : $status;
        $this->otherStatuses[$status] = ($this->otherStatuses[$status] ?? 0) + 1;
    }

    /**
     * Say once each, at warning, what the read noted.
     *
     * @param  LoggerInterface  $log  The plugin's log.
     */
    public function report(LoggerInterface $log): void
    {
        if ($this->oddFees !== []) {
            $log->warning('A fee in PayPal\'s transaction search was not of the sign expected for its event code, so the fees taken from it may be in the adjustment', ['eventCodes' => array_keys($this->oddFees)]);
        }
        if ($this->clashes !== []) {
            $log->warning('Two records of PayPal\'s transaction search had one id and differed, so the first was kept and the other left out', ['eventCodes' => array_keys($this->clashes)]);
        }
        if ($this->otherStatuses !== []) {
            $log->warning('Payments of PayPal\'s transaction search were not completed, so they are counted in no figure and fall to the adjustment', ['statuses' => $this->otherStatuses]);
        }
    }
}
