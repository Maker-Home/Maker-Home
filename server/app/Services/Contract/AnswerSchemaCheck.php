<?php

declare(strict_types=1);

namespace App\Services\Contract;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Contract\ContractError;
use App\Support\Contract\ContractFrame;
use App\Support\Contract\SchemaRegistry;
use Illuminate\Routing\Route;

/**
 * Checks an answer against what its operation declares in the contract (docs/design.md API-1,
 * codingStandards.md Tests): a success has a status the operation answers, and its body is that
 * answer's schema; a refusal is the one envelope, with a code the answer for its status names. The API
 * layer can refuse any operation for a few reasons the contract writes under no operation, only as
 * entries of `x-catalogues.refusalCodes`: those codes pass under any status, and a repeated or
 * unfinished idempotency key only where the operation takes one. Malformed input and a missing
 * credential are declared per operation, and pass only where the operation declares them.
 *
 * `ApiTestCase` applies it to every answer a test receives, so a test of an operation fails when the
 * operation answers something its contract does not say.
 */
final readonly class AnswerSchemaCheck
{
    /** The refusals the API layer can give any operation, which the contract writes under none. */
    private const array LAYER_WIDE = [RefusalCode::AddressBlocked, RefusalCode::RequestTooLarge, RefusalCode::Unexpected, RefusalCode::Unavailable];

    /** The refusals of an idempotency key, which only an operation that takes one can give. */
    private const array IDEMPOTENCY = [RefusalCode::IdempotencyKeyReused, RefusalCode::IdempotencyKeyInFlight];

    /**
     * @param  OperationDescriber  $describer  Writes the operation's contract.
     * @param  SchemaValidator  $validator  Checks a body against a schema.
     */
    public function __construct(
        private OperationDescriber $describer,
        private SchemaValidator $validator,
    ) {}

    /**
     * Everything about an answer that its operation's contract does not allow.
     *
     * @param  Route  $route  The operation's route.
     * @param  int  $status  The answer's status.
     * @param  string  $content  The answer's body as sent.
     * @return list<string>
     */
    public function problems(Route $route, int $status, string $content): array
    {
        $registry = new SchemaRegistry(ContractFrame::SCHEMAS);
        try {
            $operation = $this->describer->describe($route, $registry)['operation'];
        } catch (ContractError $error) {
            return ['the operation cannot be written into the contract: '.implode('; ', $error->problems)];
        }
        $schemas = $registry->all();
        /** @var array<int|string, array<string, mixed>> $responses */
        $responses = $operation['responses'];
        $response = $responses[$status] ?? null;
        if (is_array($response) && isset($response['$ref'])) {
            $response = ContractFrame::RESPONSES[substr((string) $response['$ref'], strlen('#/components/responses/'))] ?? null;
        }
        $label = $this->describer->label($route);

        if ($status < 400) {
            if (! is_array($response)) {
                return ["{$label} answered {$status}, which it does not declare"];
            }
            if (($response['content']['*/*']['x-opaqueBody'] ?? false) === true) {
                // A provider's own body: the contract says nothing of its shape.
                return [];
            }
            $schema = $response['content']['application/json']['schema'] ?? null;
            if (! is_array($schema)) {
                return $content === '' ? [] : ["{$label} answered {$status} with a body, where it declares none"];
            }

            /** @var array<string, mixed> $schema */
            return $this->bodyProblems($content, $schema, $schemas);
        }

        $problems = $this->bodyProblems($content, SchemaRegistry::refTo(ContractFrame::REFUSAL_SCHEMA), $schemas);
        if ($problems !== []) {
            return $problems;
        }
        $decoded = json_decode($content, true);
        $code = is_array($decoded) && is_array($decoded['error'] ?? null) ? RefusalCode::tryFrom((string) ($decoded['error']['code'] ?? '')) : null;
        $declared = is_array($response) && is_array($response['x-refusalCodes'] ?? null) ? $response['x-refusalCodes'] : [];
        $layerWide = in_array($code, self::LAYER_WIDE, true) || (in_array($code, self::IDEMPOTENCY, true) && self::takesIdempotencyKey($operation));
        if ($code === null || (! in_array($code->value, $declared, true) && ! $layerWide)) {
            return ["{$label} refused with ".($code->value ?? 'an unknown code')." under {$status}, which its contract does not name there"];
        }

        return [];
    }

    /**
     * Whether an operation takes an idempotency key.
     *
     * @param  array<string, mixed>  $operation  The operation as the contract writes it.
     */
    private static function takesIdempotencyKey(array $operation): bool
    {
        $parameters = is_array($operation['parameters'] ?? null) ? $operation['parameters'] : [];

        return in_array(['$ref' => '#/components/parameters/'.ContractFrame::IDEMPOTENCY_KEY], $parameters, true);
    }

    /**
     * What is wrong with a body.
     *
     * @param  string  $content  The body as sent.
     * @param  array<string, mixed>  $schema  Its schema.
     * @param  array<string, array<string, mixed>>  $schemas  The named schemas.
     * @return list<string>
     */
    private function bodyProblems(string $content, array $schema, array $schemas): array
    {
        try {
            /** @var \stdClass|array<mixed>|scalar|null $value */
            $value = json_decode($content, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['body: is not JSON'];
        }

        return $this->validator->problems($value, $schema, $schemas);
    }
}
