<?php

declare(strict_types=1);

namespace App\Services\Contract;

use App\Support\Api\RecordTag;

/**
 * Where the contract's files are, and how a contract is written as bytes: the same document always gives
 * the same bytes, so a committed file can be compared with what the code would write.
 *
 * `api/openapi.json` is the contract, written from the code by `mh api generate` and by nothing else.
 * `api/openapi.released.json` is the last released contract, written only by `mh api release`. The
 * reference frontend's client is generated from the contract into `referenceFrontend/app/ApiClient`. The
 * map of the records the reads answer, which the server's version tags read, is generated from the routes
 * into `server/bootstrap/recordResources.php` ({@see RecordTag}).
 *
 * Whether a contract has been released is recorded here, in {@see self::RELEASED}, and not read from
 * whether the released file is there: a deleted released file then fails the breaking-change test and
 * refuses a release, where it would otherwise read as never released.
 */
final readonly class ContractFiles
{
    /** How a contract is encoded. */
    public const int JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /**
     * Whether a contract has been released. It is set to true by hand, in the change that commits the
     * first `api/openapi.released.json`, as `mh api release` says when it writes that file.
     */
    public const bool RELEASED = false;

    /**
     * @param  string  $repositoryRoot  The repository's root, which holds `api/`, `server/` and `referenceFrontend/`.
     * @param  bool  $released  Whether a contract has been released: {@see self::RELEASED}, but where a test stands for another repository.
     */
    public function __construct(private string $repositoryRoot, private bool $released = self::RELEASED) {}

    /**
     * Whether a contract has been released, so `api/openapi.released.json` must be there.
     */
    public function released(): bool
    {
        return $this->released;
    }

    /**
     * The contract's path.
     */
    public function contractPath(): string
    {
        return $this->repositoryRoot.'/api/openapi.json';
    }

    /**
     * The released contract's path.
     */
    public function releasedPath(): string
    {
        return $this->repositoryRoot.'/api/openapi.released.json';
    }

    /**
     * The generated map of the records the reads answer.
     */
    public function recordResourcesPath(): string
    {
        return $this->repositoryRoot.'/server/bootstrap/recordResources.php';
    }

    /**
     * The folder of the catalogue enums, where the two enums of the permissions are generated.
     */
    public function enumsFolder(): string
    {
        return $this->repositoryRoot.'/server/app/Enums/Catalogue';
    }

    /**
     * The folder of the reference frontend's generated client.
     */
    public function clientFolder(): string
    {
        return $this->repositoryRoot.'/referenceFrontend/app/ApiClient';
    }

    /**
     * A contract as bytes.
     *
     * @param  array<string, mixed>  $contract  The document; an empty JSON object is a `\stdClass`.
     */
    public static function encode(array $contract): string
    {
        return json_encode($contract, self::JSON_FLAGS)."\n";
    }

    /**
     * A contract file, decoded.
     *
     * @param  string  $path  The file.
     * @return array<string, mixed>
     *
     * @throws \RuntimeException When it cannot be read or is not a JSON object.
     */
    public static function read(string $path): array
    {
        $text = is_file($path) ? file_get_contents($path) : false;
        if ($text === false) {
            throw new \RuntimeException("The contract {$path} cannot be read.");
        }

        return self::decode($text);
    }

    /**
     * Contract bytes, decoded.
     *
     * @param  string  $text  The bytes.
     * @return array<string, mixed>
     *
     * @throws \RuntimeException When they are not a JSON object.
     */
    public static function decode(string $text): array
    {
        try {
            $decoded = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \RuntimeException('A contract is not JSON: '.$exception->getMessage(), 0, $exception);
        }
        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new \RuntimeException('A contract is a JSON object.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
