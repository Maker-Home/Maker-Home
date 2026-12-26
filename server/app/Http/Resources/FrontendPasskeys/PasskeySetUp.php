<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendPasskeys;

use App\Support\Contract\Example;
use App\Support\SecondFactor\PasskeyCeremony;

/**
 * A passkey's set-up begun in a browser, as the API gives it (SEC-2): the options the
 * browser's WebAuthn call takes to make the credential. They are made for the frontend's own address, and
 * leave out the passkeys the person has there already, and the set-up's id, which registering names. The
 * set-up waits in this browser for its one answer, for ten minutes, until a newer one replaces it.
 */
#[Example(['setUpId' => 'Vc9hM4pQ', 'options' => '{"challenge":"c2FtcGxlLWNoYWxsZW5nZQ","rp":{"id":"frontend.example.org","name":"Sample Workshop"},"user":{"id":"S3E3bThI","name":"member@example.org","displayName":"Sample Member"},"pubKeyCredParams":[{"type":"public-key","alg":-7}]}'])]
final readonly class PasskeySetUp
{
    /**
     * @param  string  $setUpId  The set-up's id, which registerPasskey names, so an answer made for a set-up that a newer one replaced is not taken for the newer one.
     * @param  string  $options  The options for the browser's call that makes a public-key credential, as JSON.
     */
    public function __construct(
        public string $setUpId,
        public string $options,
    ) {}

    /**
     * The answer for a ceremony begun.
     *
     * @param  string  $setUpId  The set-up's id.
     * @param  PasskeyCeremony  $ceremony  The registration's ceremony.
     */
    public static function of(string $setUpId, PasskeyCeremony $ceremony): self
    {
        return new self($setUpId, json_encode($ceremony->forBrowser, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
