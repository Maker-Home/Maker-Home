<?php

declare(strict_types=1);

namespace Tests\Support;

use App\ApiClient\ApiTransport;
use App\ApiClient\PermissionKey;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * A transport that answers any call the contract has with a success built from the operation's own
 * schema, for a walk of every page that scripts nothing by hand ({@see PageReadWalk}): each field the
 * schema names is given, a field that may be null is null, a list holds the fewest items it may, a choice
 * takes its first value, every currency is one, and every other text is a sample id made once in the walk ({@see SAMPLE}), so
 * that a call whose path or query carries one tells which earlier answer it was read from. The read of
 * who is calling answers a person who holds every permission there is, with their role's powers live, so
 * every admin page reads what it would read for an admin who may do everything.
 */
final class SampleResponsesTransport implements ApiTransport
{
    use RespondsTogetherInTurn;

    /** A sample id as the answers give them: 22 letters and digits, one number each, never given twice. */
    public const string SAMPLE = '/Smp[0-9]{19}/';

    /** The one currency every amount is given in. */
    private const string CURRENCY = 'USD';

    /** How deep a record is built; a record nested deeper is given as null where it may be, and empty where not. */
    private const int DEEPEST = 9;

    /** The texts tried, in order, for a text whose pattern a sample id does not meet. */
    private const array TEXTS = ['USD', 'sample', 'https://example.org/sample', 'sample.key', '1', '192.0.2.1', 'Sample text', 'sampleKeySampleKey01'];

    /** The number of the last sample id given. */
    private int $made = 0;

    /**
     * @param  \DateTimeImmutable  $now  The moment every moment and day of an answer is given as.
     */
    public function __construct(private readonly \DateTimeImmutable $now) {}

    /** @var list<array{method: string, path: string, query: array<string, string>, answer: string}> The calls made, in order, each with the body it was answered. */
    public array $calls = [];

    /**
     * Answer the call with a success its operation gives, and record it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path.
     * @param  array<string, string>  $query  The query's fields.
     * @param  array<string, mixed>|string|null  $body  The body, which is not read.
     * @param  array<string, string>  $headers  The operation's headers, which are not read.
     *
     * @throws \LogicException When the contract has no operation at the method and path.
     */
    #[\Override]
    public function send(string $method, string $path, array $query, #[\SensitiveParameter] array|string|null $body, array $headers): Response
    {
        $operation = ContractAnswers::operation(strtolower($method), $path) ?? throw new \LogicException("The contract has no operation at {$method} {$path}.");
        $answer = $this->getResponse($operation, $path);
        $this->calls[] = ['method' => $method, 'path' => $path, 'query' => $query, 'answer' => (string) $answer->getBody()];

        return new Response($answer);
    }

    /**
     * The success an operation answers, built from its schema.
     *
     * @param  array<array-key, mixed>  $operation  The operation, as the contract has it.
     * @param  string  $path  The path called.
     */
    private function getResponse(array $operation, string $path): ResponseInterface
    {
        $responses = is_array($operation['responses'] ?? null) ? $operation['responses'] : [];
        foreach ($responses as $status => $response) {
            if ((int) $status < 200 || (int) $status > 299 || ! is_array($response)) {
                continue;
            }
            $content = is_array($response['content'] ?? null) ? $response['content'] : [];
            if ($content === []) {
                return new PsrResponse((int) $status);
            }
            $type = (string) array_key_first($content);
            if ($type !== 'application/json') {
                return new PsrResponse((int) $status, ['Content-Type' => $type === '*/*' ? 'application/octet-stream' : $type, 'Content-Disposition' => 'attachment; filename="sample"'], 'sample');
            }
            $schema = is_array($content[$type]['schema'] ?? null) ? $content[$type]['schema'] : [];
            $value = $this->value($schema, 0);
            if ($path === '/api/v1/tokens/current' && $value instanceof \stdClass) {
                $value->grantedPermissions = array_map(static fn (PermissionKey $key): string => $key->value, PermissionKey::cases());
                $value->rolePowersLive = true;
            }

            return new PsrResponse((int) $status, ['Content-Type' => 'application/json'], json_encode($value, JSON_THROW_ON_ERROR));
        }

        return new PsrResponse(204);
    }

    /**
     * A value a schema describes.
     *
     * @param  array<array-key, mixed>  $schema  The schema.
     * @param  int  $depth  How deep in the answer it stands.
     * @return string|int|float|bool|list<mixed>|\stdClass|null
     */
    private function value(array $schema, int $depth): string|int|float|bool|array|\stdClass|null
    {
        if (is_string($schema['$ref'] ?? null)) {
            return $this->value(ContractAnswers::resolve($schema['$ref']), $depth);
        }
        if (is_array($schema['oneOf'] ?? null) || is_array($schema['anyOf'] ?? null)) {
            /** @var list<array<array-key, mixed>> $choices */
            $choices = array_values(array_filter($schema['oneOf'] ?? $schema['anyOf'], 'is_array'));
            foreach ($choices as $choice) {
                if (($choice['type'] ?? null) === 'null') {
                    return null;
                }
            }

            return $choices === [] ? null : $this->value($choices[0], $depth);
        }
        if (array_key_exists('const', $schema)) {
            /** @var string|int|float|bool|null $const */
            $const = $schema['const'];

            return $const;
        }
        $type = $schema['type'] ?? null;
        if (is_array($type)) {
            if (in_array('null', $type, true)) {
                return null;
            }
            $type = $type[0] ?? null;
        }
        if (is_array($schema['enum'] ?? null) && $schema['enum'] !== []) {
            /** @var string|int $first */
            $first = $schema['enum'][0];

            return $first;
        }

        return match ($type) {
            'object' => $this->record($schema, $depth),
            'array' => $this->items($schema, $depth),
            'integer' => (int) ($schema['minimum'] ?? 0) === 0 ? 1 : (int) $schema['minimum'],
            'number' => 1.0,
            'boolean' => false,
            'string' => $this->text($schema),
            default => null,
        };
    }

    /**
     * A record with every field its schema names.
     *
     * @param  array<array-key, mixed>  $schema  The schema.
     * @param  int  $depth  How deep in the answer it stands.
     */
    private function record(array $schema, int $depth): \stdClass
    {
        $record = new \stdClass;
        if ($depth >= self::DEEPEST) {
            return $record;
        }
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        foreach ($properties as $name => $property) {
            $value = is_array($property) ? $this->value($property, $depth + 1) : null;
            // Every amount is in one currency, as the organization's is.
            $record->{(string) $name} = $name === 'currency' && is_string($value) ? self::CURRENCY : $value;
        }

        return $record;
    }

    /**
     * The fewest items a list may hold.
     *
     * @param  array<array-key, mixed>  $schema  The schema.
     * @param  int  $depth  How deep in the answer it stands.
     * @return list<mixed>
     */
    private function items(array $schema, int $depth): array
    {
        $items = [];
        $item = is_array($schema['items'] ?? null) ? $schema['items'] : [];
        for ($count = (int) ($schema['minItems'] ?? 0); $count > 0; $count--) {
            $items[] = $this->value($item, $depth + 1);
        }

        return $items;
    }

    /**
     * A text its schema allows: a moment or a day for those, else a new sample id, or a text tried in turn
     * where the schema's pattern refuses one.
     *
     * @param  array<array-key, mixed>  $schema  The schema.
     */
    private function text(array $schema): string
    {
        $format = $schema['format'] ?? null;
        if ($format === 'date-time') {
            return $this->now->format(\DateTimeInterface::ATOM);
        }
        if ($format === 'date') {
            return $this->now->format('Y-m-d');
        }
        if ($format === 'email') {
            return 'person@example.org';
        }
        if ($format === 'uri') {
            return 'https://example.org/sample';
        }
        $sample = sprintf('Smp%019d', ++$this->made);
        $pattern = is_string($schema['pattern'] ?? null)
            ? '/'.str_replace('/', '\/', (string) preg_replace('/\\\\u([0-9A-Fa-f]{4})/', '\\x{$1}', $schema['pattern'])).'/u'
            : null;
        if ($pattern === null || preg_match($pattern, $sample) === 1) {
            return $sample;
        }
        foreach (self::TEXTS as $text) {
            if (preg_match($pattern, $text) === 1) {
                return $text;
            }
        }

        return $sample;
    }
}
