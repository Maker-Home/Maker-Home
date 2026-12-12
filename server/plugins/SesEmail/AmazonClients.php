<?php

declare(strict_types=1);

namespace Plugins\SesEmail;

use App\Contracts\Capabilities\MailerFactory;
use App\Contracts\Capabilities\MailSender;
use Aws\SesV2\SesV2Client;
use Aws\Sns\SnsClient;

/**
 * Amazon's clients, made from the plugin's own settings at each call (docs/design.md D157, SEC-65):
 * Laravel's mailer over its SES transport for sending, the SES client for the plugin's own test, and
 * the SNS client that confirms a subscription.
 *
 * Every value comes from {@see SesSettings}: the region, the key given as the credentials, and the
 * endpoint written out from the region, so neither the environment nor a shared AWS file on the host
 * can point a call elsewhere or lend it other credentials. The certificate is verified, each call has
 * a time limit inside the registry's limit on one plugin call, and a failed call is tried once more.
 * A test gives the HTTP handler; otherwise the kit's own is used.
 */
final readonly class AmazonClients
{
    /** The seconds one request may take, connecting included. */
    public const int TIMEOUT_SECONDS = 10;

    /** How many times the kit tries a failed request again. */
    public const int RETRIES = 1;

    /** Takes the place of the kit's HTTP handler, in a test; null in use. */
    private ?\Closure $httpHandler;

    /**
     * The handler is taken as a callable, a value with a default, so that the registry reads it as nothing
     * the container gives.
     *
     * @param  MailerFactory  $mail  Creates a mailer from a mailer's configuration.
     * @param  ?callable  $httpHandler  Takes the place of the kit's HTTP handler, in a test; null in use.
     */
    public function __construct(
        private MailerFactory $mail,
        ?callable $httpHandler = null,
    ) {
        $this->httpHandler = $httpHandler === null ? null : \Closure::fromCallable($httpHandler);
    }

    /**
     * Laravel's mailer, sending through SES with these settings and the configuration set they name.
     *
     * @param  SesSettings  $settings  The settings, which a call is possible with.
     */
    public function mailer(SesSettings $settings): MailSender
    {
        return $this->mail->create([
            'name' => 'sesEmail',
            'transport' => 'ses-v2',
            'key' => (string) $settings->accessKeyId,
            'secret' => (string) $settings->secretAccessKey,
            'options' => $settings->configurationSet === null ? [] : ['ConfigurationSetName' => $settings->configurationSet],
            ...$this->clientOptions($settings, 'email'),
        ]);
    }

    /**
     * The SES client, for the plugin's own test.
     *
     * @param  SesSettings  $settings  The settings, which a call is possible with.
     */
    public function ses(SesSettings $settings): SesV2Client
    {
        return new SesV2Client([...$this->clientOptions($settings, 'email'), 'credentials' => self::credentials($settings)]);
    }

    /**
     * The SNS client, for confirming a subscription.
     *
     * @param  SesSettings  $settings  The settings, which a call is possible with.
     */
    public function sns(SesSettings $settings): SnsClient
    {
        return new SnsClient([...$this->clientOptions($settings, 'sns'), 'credentials' => self::credentials($settings)]);
    }

    /**
     * The options every client takes: the region and its endpoint, nothing read from the host, the
     * certificate verified, the time limit and the retries.
     *
     * @param  SesSettings  $settings  The settings.
     * @param  string  $service  The first label of the service's host: `email` or `sns`.
     * @return array<string, mixed>
     */
    private function clientOptions(SesSettings $settings, string $service): array
    {
        $region = (string) $settings->region;
        $options = [
            'version' => 'latest',
            'region' => $region,
            'endpoint' => "https://{$service}.{$region}.amazonaws.com",
            'use_aws_shared_config_files' => false,
            'ignore_configured_endpoint_urls' => true,
            'retries' => self::RETRIES,
            'http' => ['verify' => true, 'timeout' => self::TIMEOUT_SECONDS, 'connect_timeout' => self::TIMEOUT_SECONDS],
        ];
        if ($this->httpHandler !== null) {
            $options['http_handler'] = $this->httpHandler;
        }

        return $options;
    }

    /**
     * The key, as the kit takes it.
     *
     * @param  SesSettings  $settings  The settings.
     * @return array{key: string, secret: string}
     */
    private static function credentials(SesSettings $settings): array
    {
        return ['key' => (string) $settings->accessKeyId, 'secret' => (string) $settings->secretAccessKey];
    }
}
