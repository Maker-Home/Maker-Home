<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Http\Requests\ApiRequest;
use App\Services\Files\StoredFiles;
use Illuminate\Contracts\Validation\Validator;

/**
 * The form request of an operation that takes a file as its body (docs/design.md SEC-17, API-1, decision
 * 51 of the plan): an upload is a PUT, or a POST, whose body is the file's bytes and nothing else. The
 * contract writes it as a binary body, and the generated client sends the bytes as they are.
 *
 * It declares no field, and any field of the query is refused. What the sender says the file is, its
 * Content-Type and any name, is never read: the part that keeps the file decides its type from its bytes
 * and holds it to its purpose's size ({@see StoredFiles::keep()}), and the size of
 * the whole request is the layer's limit. Unlike an opaque body, the caller is identified as any caller
 * is, so a file sent with a token is the person's doing.
 */
abstract class FileBodyRequest extends ApiRequest
{
    /** How many bytes of the body are copied at a time. */
    private const int CHUNK_BYTES = 65536;

    /**
     * No fields: the body is the file.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    final public function rules(): array
    {
        return [];
    }

    /**
     * The file, read from its start: a copy of the body kept in memory alone, so nothing of it is written
     * to a disk here.
     *
     * @throws \RuntimeException When the body cannot be read.
     */
    public function sentFile(): \SplFileObject
    {
        $file = new \SplTempFileObject(-1);
        $body = $this->getContent(true);
        if (! is_resource($body)) {
            throw new \RuntimeException('The body sent could not be read.');
        }
        while (! feof($body)) {
            $chunk = fread($body, self::CHUNK_BYTES);
            if ($chunk === false) {
                throw new \RuntimeException('The body sent could not be read.');
            }
            $file->fwrite($chunk);
        }
        $file->rewind();

        return $file;
    }

    /**
     * Refuse any field of the query. The body is the file, so none of it is a field.
     *
     * @param  Validator  $validator  The validation, which gains an error for each query field.
     */
    #[\Override]
    protected function validateNoUnknownFields(Validator $validator): void
    {
        foreach (array_keys($this->query->all()) as $field) {
            $validator->errors()->add((string) $field, 'The operation takes no such field.');
        }
    }
}
