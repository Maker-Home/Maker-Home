<?php

declare(strict_types=1);

namespace App\Http\Resources\IntegrationKeys;

use App\Support\IntegrationKeys\MadeKey;
use App\Support\SecondFactorPages\QrCodeSvg;

/**
 * A key just made or replaced, with its text (docs/design.md API-22, HW-4): the one answer that ever
 * carries the key, as text and as a QR code that holds the key and the server's own address, to hold up
 * to a device, and, for a key sent to its hardware, whether the hardware took it (HW-4). It is the same
 * for every key.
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
     * @param  ?KeySend  $send  Whether the piece of hardware the key was sent to took it, where `sendTo` was given; null otherwise.
     */
    public function __construct(
        public IntegrationKey $integrationKey,
        #[\SensitiveParameter] public string $key,
        public string $serverAddress,
        #[\SensitiveParameter] public string $qrCode,
        public ?KeySend $send = null,
    ) {}

    /**
     * The answer for a key just made or replaced.
     *
     * @param  MadeKey  $made  The key and its text.
     * @param  IntegrationKey  $answer  The key's answer.
     * @param  string  $serverAddress  The server's own address, with no slash at its end.
     * @param  ?KeySend  $send  Whether the piece of hardware it was sent to took it; null where it was not sent.
     */
    public static function of(MadeKey $made, IntegrationKey $answer, string $serverAddress, ?KeySend $send = null): self
    {
        $key = $made->text->text();

        return new self($answer, $key, $serverAddress, QrCodeSvg::of($key.' '.$serverAddress, self::QR_LABEL)->markup, $send);
    }
}
