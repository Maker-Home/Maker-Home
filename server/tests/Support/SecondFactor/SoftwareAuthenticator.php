<?php

declare(strict_types=1);

namespace Tests\Support\SecondFactor;

use ParagonIE\ConstantTime\Base64UrlSafe;

/**
 * A passkey made in software, as a browser's authenticator answers the WebAuthn calls (W3C Web
 * Authentication, level 3): one P-256 key pair and a credential id of its own. It answers a registration
 * with attestation `none` and a challenge with an ES256 signature over the authenticator data and the
 * hash of the client data, its signature counter moving up by one each time. What it answers is the JSON
 * a page's script would send. A test can have it answer as a key that does not verify the person, a
 * security key with no PIN, or as one whose counter did not move, as a copied key's would not. It can say
 * at registration whether its credential is discoverable, as a browser's `credProps` answer does, or say
 * nothing; and it can answer a challenge with no user handle, or with another one.
 */
final class SoftwareAuthenticator
{
    /** The flag that says the person was present. */
    private const int PRESENT = 0x01;

    /** The flag that says the person was verified. */
    private const int VERIFIED = 0x04;

    /** The flag that says attested credential data follows. */
    private const int ATTESTED = 0x40;

    private \OpenSSLAsymmetricKey $key;

    private string $credentialId;

    private int $counter = 0;

    /** Whether its answers say the person was verified. */
    public bool $verifiesPerson = true;

    /** Whether its counter moves up with each answer. */
    public bool $raisesCounter = true;

    /** What it says at registration of whether its credential is discoverable (`credProps.rk`); null to say nothing. */
    public ?bool $discoverable = true;

    /** The user handle an answer to a challenge returns, base64url, in place of its own; null for its own, empty for none. */
    public ?string $answersAs = null;

    /** The user handle the registration options gave, which an answer to a challenge returns. */
    private string $userHandle = '';

    /**
     * @param  string  $origin  The origin the browser reports, such as `https://server.example.org`.
     */
    public function __construct(private readonly string $origin)
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false) {
            throw new \RuntimeException('No key pair could be made.');
        }
        $this->key = $key;
        $this->credentialId = random_bytes(32);
    }

    /**
     * The credential's id, as the server names it: base64url without padding.
     */
    public function credentialId(): string
    {
        return Base64UrlSafe::encodeUnpadded($this->credentialId);
    }

    /**
     * Answer registration options, as `navigator.credentials.create()` would.
     *
     * @param  array<array-key, mixed>  $options  The options for the browser.
     * @return string The public-key credential, as JSON.
     */
    public function register(array $options): string
    {
        $rp = $options['rp'] ?? null;
        $user = $options['user'] ?? null;
        if (! is_array($rp) || ! is_array($user) || ! is_string($rp['id'] ?? null) || ! is_string($user['id'] ?? null) || ! is_string($options['challenge'] ?? null)) {
            throw new \InvalidArgumentException('Registration options name a relying party, a user and a challenge.');
        }
        $this->userHandle = $user['id'];
        $clientData = $this->clientData('webauthn.create', $options['challenge']);
        $authenticatorData = $this->authenticatorData($rp['id'], true);
        $attestation = self::cbor(new CborMap([['fmt', 'none'], ['attStmt', new CborMap([])], ['authData', new CborBytes($authenticatorData)]]));

        return $this->credential([
            'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
            'attestationObject' => Base64UrlSafe::encodeUnpadded($attestation),
            'transports' => ['internal'],
        ], $this->discoverable === null ? new \stdClass : ['credProps' => ['rk' => $this->discoverable]]);
    }

    /**
     * Answer a challenge, as `navigator.credentials.get()` would.
     *
     * @param  array<array-key, mixed>  $options  The challenge's options for the browser.
     * @param  ?string  $origin  The origin to report, where it is not the authenticator's own.
     * @return string The public-key credential, as JSON.
     */
    public function answer(array $options, ?string $origin = null): string
    {
        if (! is_string($options['rpId'] ?? null) || ! is_string($options['challenge'] ?? null)) {
            throw new \InvalidArgumentException('A challenge names its relying party and its challenge.');
        }
        $clientData = $this->clientData('webauthn.get', $options['challenge'], $origin);
        $authenticatorData = $this->authenticatorData($options['rpId'], false);
        if (! openssl_sign($authenticatorData.hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('The answer could not be signed.');
        }

        $response = [
            'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
            'authenticatorData' => Base64UrlSafe::encodeUnpadded($authenticatorData),
            'signature' => Base64UrlSafe::encodeUnpadded($signature),
        ];
        $handle = $this->answersAs ?? $this->userHandle;
        if ($handle !== '') {
            $response['userHandle'] = $handle;
        }

        return $this->credential($response);
    }

    /**
     * The credential around a response.
     *
     * @param  array<string, mixed>  $response  The response.
     * @param  array<string, mixed>|\stdClass  $extensions  The client's extension results.
     */
    private function credential(array $response, array|\stdClass $extensions = new \stdClass): string
    {
        return json_encode([
            'id' => $this->credentialId(),
            'rawId' => $this->credentialId(),
            'type' => 'public-key',
            'response' => $response,
            'clientExtensionResults' => $extensions,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The client data a browser writes.
     *
     * @param  string  $type  `webauthn.create` or `webauthn.get`.
     * @param  string  $challenge  The challenge, base64url.
     * @param  ?string  $origin  The origin, where it is not the authenticator's own.
     */
    private function clientData(string $type, string $challenge, ?string $origin = null): string
    {
        return json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $origin ?? $this->origin, 'crossOrigin' => false], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The authenticator data: the hash of the relying party's id, the flags, the counter and, at
     * registration, the credential with its public key.
     *
     * @param  string  $rpId  The relying party's id.
     * @param  bool  $withCredential  Whether the credential follows, as it does at registration.
     */
    private function authenticatorData(string $rpId, bool $withCredential): string
    {
        if ($this->raisesCounter) {
            $this->counter++;
        }
        $flags = self::PRESENT | ($this->verifiesPerson ? self::VERIFIED : 0) | ($withCredential ? self::ATTESTED : 0);
        $data = hash('sha256', $rpId, true).chr($flags).pack('N', $this->counter);
        if (! $withCredential) {
            return $data;
        }
        $details = openssl_pkey_get_details($this->key);
        if ($details === false || ! isset($details['ec']['x'], $details['ec']['y'])) {
            throw new \RuntimeException('The key pair has no public point.');
        }
        $x = str_pad((string) $details['ec']['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad((string) $details['ec']['y'], 32, "\0", STR_PAD_LEFT);
        $publicKey = self::cbor(new CborMap([[1, 2], [3, -7], [-1, 1], [-2, new CborBytes($x)], [-3, new CborBytes($y)]]));

        return $data.str_repeat("\0", 16).pack('n', strlen($this->credentialId)).$this->credentialId.$publicKey;
    }

    /**
     * The CBOR encoding (RFC 8949) of the few types a WebAuthn answer needs: integers, text, byte
     * strings, and maps keyed by text or integers.
     *
     * @param  int|string|CborBytes|CborMap  $value  The value.
     */
    private static function cbor(int|string|CborBytes|CborMap $value): string
    {
        return match (true) {
            is_int($value) => $value >= 0 ? self::head(0, $value) : self::head(1, -1 - $value),
            is_string($value) => self::head(3, strlen($value)).$value,
            $value instanceof CborBytes => self::head(2, strlen($value->bytes)).$value->bytes,
            default => self::head(5, count($value->pairs)).implode('', array_map(
                static fn (array $pair): string => self::cbor($pair[0]).self::cbor($pair[1]),
                $value->pairs,
            )),
        };
    }

    /**
     * A CBOR item's head: its major type and its length or value.
     *
     * @param  int  $major  The major type.
     * @param  int  $length  The length or the value.
     */
    private static function head(int $major, int $length): string
    {
        return match (true) {
            $length < 24 => pack('C', ($major << 5) | $length),
            $length < 0x100 => pack('CC', ($major << 5) | 24, $length),
            $length < 0x10000 => pack('Cn', ($major << 5) | 25, $length),
            default => pack('CN', ($major << 5) | 26, $length),
        };
    }
}
