<?php

declare(strict_types=1);

namespace Providers\AffiniPay;

/**
 * One answer of the payment gateway, read once (its API reference): the HTTP status, the body when it is
 * a JSON object, and the codes of its `messages`, which name why a call was refused (`card_declined`,
 * `resource_not_found`, `resource_exists`). A code is kept only when it is of the form the reference
 * gives, lower case words joined by underscores, so nothing else of a body reaches a refusal or a fault.
 */
final readonly class GatewayAnswer
{
    /** What a message's code looks like. */
    private const string CODE = '/^[a-z0-9_]{1,100}$/';

    /**
     * @param  int  $status  The HTTP status.
     * @param  ?array<array-key, mixed>  $body  The body, when it is a JSON object or list.
     * @param  list<string>  $codes  The codes of its messages, in order.
     */
    private function __construct(
        public int $status,
        public ?array $body,
        public array $codes,
    ) {}

    /**
     * Read an answer.
     *
     * @param  int  $status  The HTTP status.
     * @param  string  $body  The body as it came.
     */
    public static function of(int $status, string $body): self
    {
        try {
            $decoded = $body === '' ? null : json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $decoded = null;
        }
        $decoded = is_array($decoded) ? $decoded : null;
        $codes = [];
        $messages = $decoded['messages'] ?? null;
        foreach (is_array($messages) ? $messages : [] as $message) {
            $code = is_array($message) ? ($message['code'] ?? null) : null;
            if (is_string($code) && preg_match(self::CODE, $code) === 1) {
                $codes[] = $code;
            }
        }

        return new self($status, $decoded, $codes);
    }

    /**
     * Whether the gateway did what it was asked: a status of 200 to 299.
     */
    public function succeeded(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * Whether one of its messages carries one of some codes.
     *
     * @param  string  ...$codes  The codes.
     */
    public function hasCode(string ...$codes): bool
    {
        return array_intersect($this->codes, $codes) !== [];
    }

    /**
     * Its first code, or null when it carries none: for a refusal's words and an admin's detail.
     */
    public function firstCode(): ?string
    {
        return $this->codes[0] ?? null;
    }

    /**
     * Its body when it is a JSON object with an `id`, as every record of the gateway is; null otherwise.
     *
     * @return ?array<string, mixed>
     */
    public function record(): ?array
    {
        $body = $this->body;
        if ($body === null || array_is_list($body) || ! is_string($body['id'] ?? null) || $body['id'] === '') {
            return null;
        }

        /** @var array<string, mixed> $body A JSON object's keys are text. */
        return $body;
    }

    /**
     * A few words on what it was, for a refusal or a fault: its status and first code, never its body.
     */
    public function describe(): string
    {
        $code = $this->firstCode();

        return 'status '.$this->status.($code === null ? '' : " ({$code})");
    }
}
