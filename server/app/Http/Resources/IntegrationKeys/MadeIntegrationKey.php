<?php

declare(strict_types=1);

namespace App\Http\Resources\IntegrationKeys;

use App\Support\Contract\Example;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\SecondFactorPages\QrCodeSvg;

/**
 * A key just made or replaced, with its text (API-22, HW-4): the one answer that ever
 * carries the key, as text and as a QR code that holds the key, the server's own address and, where the
 * server's certificate is self-signed, its fingerprint, to hold up to a device, which pins that certificate,
 * and, for a key sent to its hardware, whether the hardware took it (HW-4). It is the same for every key.
 */
#[Example(['key' => 'mh_ik_Hn6bT2sW_3f9a1c2b7d4e5f6071829a3b4c5d6e7f', 'serverUrl' => 'https://server.example.org', 'serverCertificateFingerprint' => null, 'qrCode' => '<svg viewBox="0 0 37 37"><path d="M0 0h7v7H0z"/></svg>'])]
final readonly class MadeIntegrationKey
{
    /** What the QR code is, for a person who cannot see it. */
    public const string QR_LABEL = 'This key and the server\'s address, with the certificate fingerprint where there is one, to hold up to the device';

    /**
     * @param  IntegrationKey  $integrationKey  The key.
     * @param  string  $key  The key. At least 128 random bits, behind a fixed prefix and the public id. Shown this once and never again.
     * @param  string  $serverUrl  The server's own address, with no slash at its end, which a program or a device calls with this key.
     * @param  ?string  $serverCertificateFingerprint  The SHA-256 fingerprint of the server's certificate, 64 lower-case hexadecimal characters, where that certificate is self-signed: a device set up with this key pins it. Null where the certificate is from an authority, which a device checks against its own trust store.
     * @param  string  $qrCode  An `<svg>` element: a QR code that holds the key, one space, the server's address, and, where `serverCertificateFingerprint` is given, one space and the fingerprint, for a device to read by its camera. Shown this once and never again.
     * @param  ?KeySend  $send  Whether the piece of hardware the key was sent to took it, where `sendTo` was given; null otherwise.
     */
    public function __construct(
        public IntegrationKey $integrationKey,
        #[\SensitiveParameter] public string $key,
        public string $serverUrl,
        public ?string $serverCertificateFingerprint,
        #[\SensitiveParameter] public string $qrCode,
        public ?KeySend $send = null,
    ) {}

    /**
     * The answer for a key just made or replaced.
     *
     * @param  MadeKey  $made  The key and its text.
     * @param  IntegrationKey  $answer  The key's answer.
     * @param  string  $serverUrl  The server's own address, with no slash at its end.
     * @param  ?string  $fingerprint  The fingerprint of the server's certificate where it is self-signed; null otherwise.
     * @param  ?KeySend  $send  Whether the piece of hardware it was sent to took it; null for a key sent to none.
     */
    public static function of(MadeKey $made, IntegrationKey $answer, string $serverUrl, ?string $fingerprint, ?KeySend $send = null): self
    {
        $key = $made->text->text();

        return new self($answer, $key, $serverUrl, $fingerprint, QrCodeSvg::of(self::setUpLine($key, $serverUrl, $fingerprint), self::QR_LABEL)->markup, $send);
    }

    /**
     * The line a device reads at set-up, by its camera or typed: the key, one space, the server's address,
     * and, where a fingerprint is given, one space and the fingerprint (HW-4).
     *
     * @param  string  $key  The key's text.
     * @param  string  $serverUrl  The server's own address.
     * @param  ?string  $fingerprint  The fingerprint of the server's self-signed certificate, or null.
     */
    public static function setUpLine(#[\SensitiveParameter] string $key, string $serverUrl, ?string $fingerprint): string
    {
        return $key.' '.$serverUrl.($fingerprint === null ? '' : ' '.$fingerprint);
    }
}
