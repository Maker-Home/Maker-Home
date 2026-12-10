<?php

declare(strict_types=1);

namespace Plugins\QuickBooks;

use App\Contracts\Capabilities\OAuthReturn;
use App\Contracts\Capabilities\PluginContext;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;

/**
 * The plugin's connection to one QuickBooks company by OAuth (docs/design.md QBO-1, INT-17; section 21,
 * Intuit's OAuth documentation): the address an admin grants access at, the exchange of the code that comes
 * back, the renewal of the access token, and the revocation.
 *
 * The plugin's store keeps the realm id, and as secrets the refresh token and the access token with the
 * moment it ends. An access token lasts an hour and is renewed a minute before it ends. Each renewal answers a
 * new refresh token, which replaces the old: the core holds the plugin's connection lock around every call that
 * may renew, so two never race. A refresh token unused for 100 days ends, so the core renews weekly. A refused
 * renewal is kept, so the page says to connect again, and forgotten once one passes.
 */
final readonly class QuickBooksConnection
{
    /** The store's key of the realm id. */
    public const string REALM = 'realmId';

    /** The store's key of the refresh token, a secret. */
    public const string REFRESH = 'refreshToken';

    /** The store's key of the access token, a secret. */
    public const string ACCESS = 'accessToken';

    /** The store's key of the moment the access token ends, in seconds since 1970. */
    public const string ACCESS_ENDS = 'accessTokenEndsAt';

    /** The store's key of when it was connected. */
    public const string CONNECTED_AT = 'connectedAt';

    /** The store's key of the company it was first connected to, kept through a Disconnect: its mappings are that company's. */
    public const string FIRST_REALM = 'firstRealmId';

    /** The store's key of the company's name, as QuickBooks gave it when it was connected. */
    public const string COMPANY_NAME = 'companyName';

    /** The store's key of a renewal QuickBooks refused, in its words. */
    public const string REFUSED = 'renewalRefused';

    /** How long before an access token ends it is renewed, in seconds. */
    public const int RENEW_BEFORE_SECONDS = 60;

    /**
     * @param  QuickBooksApi  $api  Intuit's endpoints.
     */
    public function __construct(private QuickBooksApi $api) {}

    /**
     * The address an admin grants access at.
     *
     * @param  PluginContext  $context  The settings.
     * @param  string  $state  The state.
     * @param  string  $returnAddress  Where the admin comes back to.
     * @return string|Refusal A refusal with code `settingsNeeded` while the app's id is unset.
     */
    public function authorizationAddress(PluginContext $context, string $state, string $returnAddress): string|Refusal
    {
        $client = trim((string) $context->settings->text('clientId'));
        if ($client === '') {
            return new Refusal(RefusalCode::SettingsNeeded, 'Set the app\'s Client ID first.', 'clientId is unset.', ['clientId' => 'Needed to connect.']);
        }

        return QuickBooksApi::AUTHORIZE.'?'.http_build_query(['client_id' => $client, 'response_type' => 'code', 'scope' => QuickBooksApi::SCOPE, 'redirect_uri' => $returnAddress, 'state' => $state]);
    }

    /**
     * Exchange the code for tokens, and keep them with the company's realm id.
     *
     * @param  PluginContext  $context  The settings and the store.
     * @param  OAuthReturn  $returned  What came back.
     * @param  ClockInterface  $clock  The time.
     * @return true|Refusal A refusal with code `unavailable` when Intuit refused the code, or no realm id came back.
     */
    public function finish(PluginContext $context, OAuthReturn $returned, ClockInterface $clock): true|Refusal
    {
        $realm = $returned->field('realmId');
        if ($realm === null || preg_match('/^[0-9]{1,30}$/', $realm) !== 1) {
            return new Refusal(RefusalCode::Unavailable, 'QuickBooks sent no company back. Press Connect again and pick the company.', 'No realmId came back.');
        }
        $first = $context->store->get(self::FIRST_REALM);
        if (is_string($first) && $first !== $realm) {
            // Its mappings and the ids it gave people are the first company's: posting them to another would
            // book to the wrong accounts and people, so another company is refused rather than half used.
            return new Refusal(RefusalCode::Unavailable, 'This plugin is set up for the QuickBooks company it was first connected to: its mappings are that company\'s. Pick that company when you connect, or install the plugin again for another.', 'The realm id differs from the one first connected.');
        }
        $answer = $this->api->tokens((string) $context->settings->text('clientId'), (string) $context->settings->text('clientSecret'), ['grant_type' => 'authorization_code', 'code' => $returned->code, 'redirect_uri' => $returned->returnAddress]);
        if ($answer instanceof QuickBooksFault) {
            return new Refusal(RefusalCode::Unavailable, $answer->message, 'Intuit refused the code.');
        }
        $context->store->put(self::REALM, $realm);
        $context->store->put(self::FIRST_REALM, $realm);
        $context->store->put(self::CONNECTED_AT, $clock->now()->getTimestamp());
        $context->store->forget(self::REFUSED);
        $this->keep($context, $answer, $clock);
        $info = $this->api->call(new QuickBooksCompany($realm, (string) $context->store->getSecret(self::ACCESS), $this->sandbox($context)), 'GET', 'companyinfo/'.rawurlencode($realm));
        if (is_array($info) && is_string($info['CompanyInfo']['CompanyName'] ?? null)) {
            $context->store->put(self::COMPANY_NAME, mb_substr($info['CompanyInfo']['CompanyName'], 0, 150));
        }

        return true;
    }

    /**
     * The company with an access token good for a minute more, renewed where it would end sooner.
     *
     * @param  PluginContext  $context  The settings and the store.
     * @param  ClockInterface  $clock  The time.
     * @param  bool  $renewNow  Whether to renew whatever the token's time.
     * @return QuickBooksCompany|Refusal A refusal with code `needsPerson` while it is not connected or Intuit refused the renewal.
     */
    public function company(PluginContext $context, ClockInterface $clock, bool $renewNow = false): QuickBooksCompany|Refusal
    {
        $realm = $context->store->get(self::REALM);
        $refresh = $context->store->getSecret(self::REFRESH);
        if (! is_string($realm) || $realm === '' || $refresh === null || $context->store->get(self::REFUSED) !== null) {
            return new Refusal(RefusalCode::Unavailable, 'QuickBooks is not connected. Press Connect on the plugin\'s page; what waits is posted once it is.', 'The plugin holds no tokens, or its renewal was refused.');
        }
        $access = $context->store->getSecret(self::ACCESS);
        $ends = $context->store->get(self::ACCESS_ENDS);
        if (! $renewNow && $access !== null && is_int($ends) && $ends - self::RENEW_BEFORE_SECONDS > $clock->now()->getTimestamp()) {
            return new QuickBooksCompany($realm, $access, $this->sandbox($context));
        }
        $answer = $this->api->tokens((string) $context->settings->text('clientId'), (string) $context->settings->text('clientSecret'), ['grant_type' => 'refresh_token', 'refresh_token' => $refresh]);
        if ($answer instanceof QuickBooksFault) {
            if ($answer->status === 401 || $answer->status === 400) {
                $context->store->put(self::REFUSED, $answer->message);

                return new Refusal(RefusalCode::Unavailable, 'QuickBooks refused to renew the connection. Connect again on the plugin\'s page; what waits is posted once it is.', 'Intuit refused the refresh token: '.$answer->code.'.');
            }

            return new Refusal(RefusalCode::Unavailable, 'QuickBooks could not renew the connection now. It is tried again.', 'Intuit answered status '.$answer->status.'.');
        }
        $this->keep($context, $answer, $clock);
        $context->store->forget(self::REFUSED);

        return new QuickBooksCompany($realm, (string) $context->store->getSecret(self::ACCESS), $this->sandbox($context));
    }

    /**
     * Revoke the refresh token at Intuit and forget every token.
     *
     * @param  PluginContext  $context  The settings and the store.
     * @return true|Refusal A refusal with code `unavailable` when Intuit did not take the revocation; the tokens are forgotten all the same.
     */
    public function disconnect(PluginContext $context): true|Refusal
    {
        $refresh = $context->store->getSecret(self::REFRESH);
        foreach ([self::REFRESH, self::ACCESS, self::ACCESS_ENDS, self::REALM, self::CONNECTED_AT, self::REFUSED, self::COMPANY_NAME] as $key) {
            $context->store->forget($key);
        }
        if ($refresh === null) {
            return true;
        }

        return $this->api->revoke((string) $context->settings->text('clientId'), (string) $context->settings->text('clientSecret'), $refresh)
            ? true : new Refusal(RefusalCode::Unavailable, 'Intuit did not take the revocation; the tokens are forgotten here. Remove the app\'s access in QuickBooks too.', 'The revoke answered other than 200.');
    }

    /**
     * Whether it holds a refresh token QuickBooks has not refused.
     *
     * @param  PluginContext  $context  The store.
     */
    public function connected(PluginContext $context): bool
    {
        return $context->store->getSecret(self::REFRESH) !== null && $context->store->get(self::REFUSED) === null;
    }

    /**
     * Keep the tokens Intuit answered.
     *
     * @param  PluginContext  $context  The store.
     * @param  array<array-key, mixed>  $answer  The tokens' answer.
     * @param  ClockInterface  $clock  The time.
     */
    private function keep(PluginContext $context, array $answer, ClockInterface $clock): void
    {
        $context->store->putSecret(self::REFRESH, (string) $answer['refresh_token']);
        $context->store->putSecret(self::ACCESS, (string) $answer['access_token']);
        $seconds = is_numeric($answer['expires_in'] ?? null) ? (int) $answer['expires_in'] : 3600;
        $context->store->put(self::ACCESS_ENDS, $clock->now()->getTimestamp() + $seconds);
    }

    /**
     * Whether calls go to a sandbox company: the dev mode setting, which a development site holds on.
     *
     * @param  PluginContext  $context  The settings.
     */
    private function sandbox(PluginContext $context): bool
    {
        return $context->settings->boolean('sandbox') === true;
    }
}
