<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use Illuminate\Contracts\Config\Repository;
use Psr\Log\LoggerInterface;

/**
 * The server's own certificate, as the web server shows it to a device (docs/design.md HW-4, SEC-57): the
 * file `MH_SERVER_CERTIFICATE` names (`app.server_certificate`), read each time it is asked, and nothing
 * about it kept (P6). A self-signed certificate is answered by its SHA-256 fingerprint, which a key just
 * made carries for a device to pin; a certificate from an authority, or none set, is answered null, and a
 * device checks such a certificate against its own trust store.
 */
final readonly class ServerCertificate
{
    /** The log line for a certificate file that is set and cannot be read as a certificate. */
    public const string UNREADABLE = 'The server\'s certificate file cannot be read; a key just made carries no fingerprint';

    /**
     * @param  Repository  $config  The certificate's file, `app.server_certificate`.
     * @param  LoggerInterface  $log  Says once a call that a file set cannot be read.
     */
    public function __construct(
        private Repository $config,
        private LoggerInterface $log,
    ) {}

    /**
     * The SHA-256 fingerprint of the server's certificate where it is self-signed: 64 lower-case
     * hexadecimal characters. Null where no file is set, where the certificate was signed by another (an
     * authority's), or where the file set cannot be read as a certificate, which is logged as a warning.
     * PHP's own warnings of a file or a certificate it cannot read are silenced, since the answer says so.
     */
    public function fingerprint(): ?string
    {
        $file = $this->config->get('app.server_certificate');
        if (! is_string($file) || $file === '') {
            return null;
        }
        $pem = is_file($file) && is_readable($file) ? @file_get_contents($file) : false;
        $certificate = is_string($pem) && $pem !== '' ? @openssl_x509_read($pem) : false;
        $publicKey = $certificate === false ? false : openssl_pkey_get_public($certificate);
        if ($certificate === false || $publicKey === false) {
            $this->log->warning(self::UNREADABLE, ['file' => $file]);

            return null;
        }
        if (openssl_x509_verify($certificate, $publicKey) !== 1) {
            return null;
        }
        $fingerprint = openssl_x509_fingerprint($certificate, 'sha256');

        return $fingerprint === false ? null : strtolower($fingerprint);
    }
}
