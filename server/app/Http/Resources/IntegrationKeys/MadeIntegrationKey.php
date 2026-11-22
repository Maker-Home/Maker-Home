<?php

declare(strict_types=1);

namespace App\Http\Resources\IntegrationKeys;

use App\Support\IntegrationKeys\MadeKey;
use App\Support\SecondFactorPages\QrCodeSvg;

/**
 * A key just made or replaced, with its text (docs/design.md API-22, HW-4): the one answer that ever
 * carries the key, as text and as a QR code that holds the key and the server's own address, to hold up
 * to a device. It is the same for every key.
 */
final readonly class MadeIntegrationKey
{
    /** What the QR code is, for a person who cannot see it. */
    public const string QR_LABEL = 'This key and the server\'s address, to hold up to the device';

    /**
     * @param  IntegrationKey  $integrationKey  The key.
     * @param  string  $key  The key. At least 128 random bits, behind a fixed prefix and the public id. Shown this once and never again.
     * @param  string  $serverAddress  The server's own address, with no slash at its end, which a program or a device calls with this key.
     * @param  string  $qrCode  An `<svg>` element: a QR code that holds the key, one space, and the server's address, for a device to read by its camera. Shown this once and never again.
     */
    public function __construct(
        public IntegrationKey $integrationKey,
        #[\SensitiveParameter] public string $key,
        public string $serverAddress,
        #[\SensitiveParameter] public string $qrCode,
    ) {}

    /**
     * The answer for a key just made or replaced.
     *
     * @param  MadeKey  $made  The key and its text.
     * @param  IntegrationKey  $answer  The key's answer.
     * @param  string  $serverAddress  The server's own address, with no slash at its end.
     */
    public static function of(MadeKey $made, IntegrationKey $answer, string $serverAddress): self
    {
        $key = $made->text->text();

        return new self($answer, $key, $serverAddress, QrCodeSvg::of($key.' '.$serverAddress, self::QR_LABEL)->markup);
    }
}
