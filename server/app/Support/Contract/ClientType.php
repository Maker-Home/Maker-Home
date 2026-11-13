<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * How the generated client carries one schema in PHP: its native type and doc type, how a decoded JSON
 * value becomes it, and how it becomes JSON again. In each template `{v}` stands for the value.
 */
final readonly class ClientType
{
    /**
     * @param  string  $native  The native type, such as `?string` or `Plan`.
     * @param  string  $doc  The doc comment type, such as `list<Plan>`.
     * @param  string  $decode  The expression that makes it from a decoded JSON value `{v}`.
     * @param  string  $encode  The expression that makes JSON of it, `{v}`; `{v}` when it is JSON already.
     * @param  string  $encodedNative  The native type of what {@see $encode} gives.
     * @param  bool  $nullable  Whether it may be null.
     * @param  ?string  $enum  The generated enum it is, if it is one.
     */
    public function __construct(
        public string $native,
        public string $doc,
        public string $decode,
        public string $encode,
        public string $encodedNative,
        public bool $nullable = false,
        public ?string $enum = null,
    ) {}

    /**
     * The same type as an answer carries it: an enum also takes a value it does not know, kept as the
     * value, since within a version an answer's list of values may grow and a client ignores a value it
     * does not know. Any other type is as it is.
     */
    public function orUnknownValue(): self
    {
        if ($this->enum === null || $this->nullable) {
            return $this;
        }
        $native = $this->enum.'|'.$this->encodedNative;

        return new self(
            $native,
            $native,
            'Decode::caseOrValue('.$this->enum.'::class, Decode::as'.ucfirst($this->encodedNative).'({v}))',
            '({v} instanceof '.$this->enum.' ? {v}->value : {v})',
            $this->encodedNative,
        );
    }

    /**
     * The same type, which may also be null.
     */
    public function orNull(): self
    {
        if ($this->nullable) {
            return $this;
        }
        $native = str_contains($this->native, '|') ? $this->native.'|null' : '?'.$this->native;
        $encoded = str_contains($this->encodedNative, '|') || $this->encodedNative === 'mixed' ? $this->encodedNative.'|null' : '?'.$this->encodedNative;

        return new self(
            $native,
            $this->doc.'|null',
            '({v}) === null ? null : '.$this->decode,
            $this->encode === '{v}' ? '{v}' : '{v} === null ? null : '.$this->encode,
            $encoded,
            true,
        );
    }

    /**
     * The decoding expression for one value.
     *
     * @param  string  $value  The value's expression.
     */
    public function decodes(string $value): string
    {
        return str_replace('{v}', $value, $this->decode);
    }

    /**
     * The encoding expression for one value.
     *
     * @param  string  $value  The value's expression.
     */
    public function encodes(string $value): string
    {
        return str_replace('{v}', $value, $this->encode);
    }
}
