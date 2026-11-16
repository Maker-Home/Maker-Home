<?php

declare(strict_types=1);

namespace App\Support\Api;

/**
 * One call to the API as the development bar opens it (docs/design.md D275, R665): the request as it was
 * sent and the response as it came back, each with its headers and its body, after masking, so that it
 * holds no credential ({@see ApiCallMasking}). It is kept on the frontend's own server for the session
 * that made the call (App\Services\Api\KeptApiCalls) and never reaches a page but the one that opens it.
 */
final readonly class ApiCallDetail
{
    /**
     * @param  string  $operation  The operation's id as the contract names it; empty where it is not known.
     * @param  string  $method  The HTTP method.
     * @param  string  $address  The path with its query and the query's values, masked.
     * @param  list<array{name: string, value: string}>  $requestHeaders  The request's headers, masked, one line for each value.
     * @param  ?ApiCallBody  $requestBody  The request's body; null where it had none.
     * @param  int  $status  The status of the response.
     * @param  int  $milliseconds  How long the call took, in whole milliseconds.
     * @param  list<array{name: string, value: string}>  $responseHeaders  The response's headers, masked, one line for each value.
     * @param  ApiCallBody  $responseBody  The response's body.
     */
    public function __construct(
        public string $operation,
        public string $method,
        public string $address,
        public array $requestHeaders,
        public ?ApiCallBody $requestBody,
        public int $status,
        public int $milliseconds,
        public array $responseHeaders,
        public ApiCallBody $responseBody,
    ) {}

    /**
     * The call as plain values, to keep.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'operation' => $this->operation,
            'method' => $this->method,
            'address' => $this->address,
            'requestHeaders' => $this->requestHeaders,
            'requestBody' => $this->requestBody?->toArray(),
            'status' => $this->status,
            'milliseconds' => $this->milliseconds,
            'responseHeaders' => $this->responseHeaders,
            'responseBody' => $this->responseBody->toArray(),
        ];
    }

    /**
     * A call read back from what {@see toArray()} wrote.
     *
     * @param  array<array-key, mixed>  $kept  What was kept.
     * @return ?self Null for anything not of that shape.
     */
    public static function fromStored(array $kept): ?self
    {
        $responseBody = ApiCallBody::fromStored($kept['responseBody'] ?? null);
        $requestBody = $kept['requestBody'] ?? null;
        if (! is_string($kept['operation'] ?? null) || ! is_string($kept['method'] ?? null) || ! is_string($kept['address'] ?? null)
            || ! is_int($kept['status'] ?? null) || ! is_int($kept['milliseconds'] ?? null) || $responseBody === null
            || ($requestBody !== null && ApiCallBody::fromStored($requestBody) === null)) {
            return null;
        }

        return new self(
            $kept['operation'],
            $kept['method'],
            $kept['address'],
            self::headers($kept['requestHeaders'] ?? null),
            $requestBody === null ? null : ApiCallBody::fromStored($requestBody),
            $kept['status'],
            $kept['milliseconds'],
            self::headers($kept['responseHeaders'] ?? null),
            $responseBody,
        );
    }

    /**
     * Whether the response was a refusal or a failure.
     */
    public function failed(): bool
    {
        return $this->status >= 400;
    }

    /**
     * Headers read back, each line that is not of the shape kept left out.
     *
     * @param  array<array-key, mixed>|scalar|null  $kept  What was kept.
     * @return list<array{name: string, value: string}>
     */
    private static function headers(mixed $kept): array
    {
        $headers = [];
        foreach (is_array($kept) ? $kept : [] as $line) {
            if (is_array($line) && is_string($line['name'] ?? null) && is_string($line['value'] ?? null)) {
                $headers[] = ['name' => $line['name'], 'value' => $line['value']];
            }
        }

        return $headers;
    }
}
