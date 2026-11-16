<?php

declare(strict_types=1);

namespace App\Support\Api;

/**
 * The body of a request or a response that the development bar opens (docs/design.md D275, R665), as it
 * is kept: masked ({@see ApiCallMasking}), and cut at the bound of what is kept. A body that is not text,
 * a file or a photo, is not kept: its type and its size are.
 */
final readonly class ApiCallBody
{
    /**
     * @param  string  $type  Its media type as the call named it; empty where it named none.
     * @param  int  $bytes  Its size as it was sent, in bytes.
     * @param  ?string  $text  The body as kept, masked; null where it is not kept.
     * @param  int  $cutBytes  How many bytes of the masked body were cut at the bound; 0 for none.
     */
    public function __construct(
        public string $type,
        public int $bytes,
        public ?string $text,
        public int $cutBytes = 0,
    ) {}

    /**
     * Whether the body is kept, as text.
     */
    public function kept(): bool
    {
        return $this->text !== null;
    }

    /**
     * Whether the body is empty.
     */
    public function isEmpty(): bool
    {
        return $this->bytes === 0;
    }

    /**
     * The body as it is drawn: a JSON body that was kept whole is indented, and anything else is as kept.
     *
     * @return string Empty where it is not kept.
     */
    public function shown(): string
    {
        if ($this->text === null) {
            return '';
        }
        if ($this->cutBytes === 0 && ApiCallMasking::isJson($this->type)) {
            try {
                $decoded = json_decode($this->text, false, 512, JSON_THROW_ON_ERROR);

                return json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return $this->text;
            }
        }

        return $this->text;
    }

    /**
     * The body as plain values, to keep.
     *
     * @return array{type: string, bytes: int, text: ?string, cutBytes: int}
     */
    public function toArray(): array
    {
        return ['type' => $this->type, 'bytes' => $this->bytes, 'text' => $this->text, 'cutBytes' => $this->cutBytes];
    }

    /**
     * A body read back from what {@see toArray()} wrote.
     *
     * @param  array<array-key, mixed>|scalar|null  $kept  What was kept.
     * @return ?self Null for anything not of that shape.
     */
    public static function fromStored(mixed $kept): ?self
    {
        if (! is_array($kept) || ! is_string($kept['type'] ?? null) || ! is_int($kept['bytes'] ?? null) || ! is_int($kept['cutBytes'] ?? null)) {
            return null;
        }
        $text = $kept['text'] ?? null;

        return new self($kept['type'], $kept['bytes'], is_string($text) ? $text : null, $kept['cutBytes']);
    }
}
