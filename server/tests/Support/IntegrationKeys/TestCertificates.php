<?php

declare(strict_types=1);

namespace Tests\Support\IntegrationKeys;

/**
 * Certificates made for a test, written to files of the test's own (the run's temporary folder): one that
 * is self-signed, and one signed by an authority made beside it, as the server's certificate can be.
 */
final class TestCertificates
{
    /**
     * A self-signed certificate written to a file of its own.
     *
     * @return array{file: string, fingerprint: string} The file, and the SHA-256 of the certificate's DER bytes, worked out apart from the code tested.
     */
    public static function selfSigned(): array
    {
        $key = self::key();
        $signed = openssl_csr_sign(self::request($key, 'server.test'), null, $key, 30);
        if ($signed === false || ! openssl_x509_export($signed, $pem)) {
            throw new \RuntimeException('The test certificate could not be made.');
        }

        return ['file' => self::written($pem), 'fingerprint' => self::fingerprintOf($pem)];
    }

    /**
     * A certificate signed by an authority made for the test, written to a file of its own.
     */
    public static function fromAnAuthority(): string
    {
        $authorityKey = self::key();
        $authority = openssl_csr_sign(self::request($authorityKey, 'Test authority'), null, $authorityKey, 30);
        $key = self::key();
        $signed = $authority === false ? false : openssl_csr_sign(self::request($key, 'server.test'), $authority, $authorityKey, 30);
        if ($signed === false || ! openssl_x509_export($signed, $pem)) {
            throw new \RuntimeException('The test certificate could not be made.');
        }

        return self::written($pem);
    }

    /**
     * A file of the test's own holding these bytes.
     *
     * @param  string  $text  What the file holds.
     */
    public static function written(string $text): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'certificate');
        file_put_contents($file, $text);

        return $file;
    }

    /**
     * The SHA-256 of a PEM certificate's DER bytes, in lower-case hexadecimal.
     *
     * @param  string  $pem  The certificate.
     */
    private static function fingerprintOf(string $pem): string
    {
        $body = preg_replace('/-----[A-Z ]+-----|\s/', '', $pem) ?? '';

        return hash('sha256', (string) base64_decode($body, true));
    }

    /**
     * A new elliptic curve key, quick to make.
     */
    private static function key(): \OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false) {
            throw new \RuntimeException('The test key could not be made.');
        }

        return $key;
    }

    /**
     * A signing request for a name.
     *
     * @param  \OpenSSLAsymmetricKey  $key  The key it is for.
     * @param  string  $name  The common name.
     */
    private static function request(\OpenSSLAsymmetricKey $key, string $name): \OpenSSLCertificateSigningRequest
    {
        $request = openssl_csr_new(['commonName' => $name], $key, ['digest_alg' => 'sha256']);
        if (! $request instanceof \OpenSSLCertificateSigningRequest) {
            throw new \RuntimeException('The test request could not be made.');
        }

        return $request;
    }
}
