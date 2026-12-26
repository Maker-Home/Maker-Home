<?php

declare(strict_types=1);

namespace App\Services\Contract;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Api\OperationDeclaration;
use App\Support\Contract\ContractError;
use App\Support\Contract\ContractFrame;
use App\Support\Contract\DescribedOperation;
use App\Support\Contract\SchemaRegistry;
use Illuminate\Routing\Route;

/**
 * Checks an answer against what its operation declares in the contract (API-1): a success has a status
 * the operation answers, and its body is that answer's schema; a refusal is the one envelope, with a
 * code the answer for its status names. Every refusal an operation can give, the API layer's among them,
 * is written under the operation ({@see OperationDeclaration::answerableRefusals()}), so a code passes
 * only where its status names it.
 */
final readonly class ResponseSchemaCheck
{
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
        try {
            $described = $this->describe($route);
        } catch (ContractError $error) {
            return ['the operation cannot be written into the contract: '.implode('; ', $error->problems)];
        }

        return $this->problemsOf($described, $status, $content);
    }

    /**
     * The operation as the contract writes it, read from the code. A caller that checks many answers of
     * one operation keeps what this gives and asks {@see problemsOf()} with it.
     *
     * @param  Route  $route  The operation's route.
     *
     * @throws ContractError When the operation cannot be written into the contract.
     */
    public function describe(Route $route): DescribedOperation
    {
        $registry = new SchemaRegistry(ContractFrame::SCHEMAS);
        $operation = $this->describer->describe($route, $registry)['operation'];

        return new DescribedOperation($this->describer->label($route), $operation, $registry->all());
    }

    /**
     * Everything about an answer that its operation, as described, does not allow.
     *
     * @param  DescribedOperation  $described  The operation as the contract writes it.
     * @param  int  $status  The answer's status.
     * @param  string  $content  The answer's body as sent.
     * @return list<string>
     */
    public function problemsOf(DescribedOperation $described, int $status, string $content): array
    {
        $schemas = $described->schemas;
        $label = $described->label;
        /** @var array<int|string, array<string, mixed>> $responses */
        $responses = $described->operation['responses'];
        $response = $responses[$status] ?? null;
        if (is_array($response) && isset($response['$ref'])) {
            $response = ContractFrame::responses()[substr((string) $response['$ref'], strlen('#/components/responses/'))] ?? null;
        }

        if ($status < 400) {
            if (! is_array($response)) {
                return ["{$label} answered {$status}, which it does not declare"];
            }
            $text = null;
            foreach (is_array($response['content'] ?? null) ? $response['content'] : [] as $mediaType => $media) {
                if (str_starts_with((string) $mediaType, 'text/') && is_array($media) && is_array($media['schema'] ?? null)) {
                    $text ??= $media['schema'];
                }
            }
            if (is_array($text)) {
                // A plugin's own short text, or a text document, checked as the text it is.
                /** @var array<string, mixed> $text */
                return $this->validator->problems($content, $text, []);
            }
            if (($response['content']['*/*']['schema']['format'] ?? null) === 'binary') {
                // A stored file, whose bytes are the file's own: an answer of them is not empty.
                return $content === '' ? ["{$label} answered {$status} with no file, where it declares one"] : [];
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
        if ($code === null || ! in_array($code->value, $declared, true)) {
            return ["{$label} refused with ".($code->value ?? 'an unknown code')." under {$status}, which its contract does not name there"];
        }

        return [];
    }

    /**
     * Each header of an answer that its response does not declare (API-1): one the response names, one the frame
     * says every answer carries ({@see ContractFrame::EVERY_ANSWER_HEADERS}), the rate limit's ({@see ContractFrame::RATE_LIMIT_HEADERS}), the origin rule's on an answer of a
     * public operation not marked `x-firstParty` ({@see ContractFrame::ORIGIN_HEADER}), or one HTTP gives every
     * answer ({@see ContractFrame::HTTP_HEADERS}) passes; any other is named. Names are compared without case.
     *
     * @param  DescribedOperation  $described  The operation as the contract writes it.
     * @param  int  $status  The answer's status.
     * @param  list<string>  $names  The names of the headers the answer carries.
     * @return list<string>
     */
    public function headerProblemsOf(DescribedOperation $described, int $status, array $names): array
    {
        /** @var array<int|string, array<string, mixed>> $responses */
        $responses = $described->operation['responses'];
        $response = $responses[$status] ?? null;
        if (is_array($response) && isset($response['$ref'])) {
            $response = ContractFrame::responses()[substr((string) $response['$ref'], strlen('#/components/responses/'))] ?? null;
        }
        $declared = array_keys(is_array($response) && is_array($response['headers'] ?? null) ? $response['headers'] : []);
        $readable = ($described->operation['x-permission'] ?? null) === 'public' && ! isset($described->operation['x-firstParty']);
        $allowed = array_map('strtolower', [...array_map('strval', $declared), ...ContractFrame::EVERY_ANSWER_HEADERS, ...ContractFrame::RATE_LIMIT_HEADERS, ...ContractFrame::HTTP_HEADERS, ...($readable ? [ContractFrame::ORIGIN_HEADER] : [])]);
        $problems = [];
        foreach ($names as $name) {
            if (! in_array(strtolower($name), $allowed, true)) {
                $problems[] = "{$described->label} answered {$status} with the header {$name}, which it does not declare";
            }
        }

        return $problems;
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
