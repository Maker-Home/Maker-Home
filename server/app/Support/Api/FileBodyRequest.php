<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\ApiRequest;
use App\Services\Files\StoredFiles;
use App\Support\Refusal;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\InputBag;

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
 *
 * It is made from the request by {@see taken()}, never by Laravel's own copy of a request, which reads
 * the whole body into a string and tries it as JSON: it holds the body as the stream PHP gives, and
 * {@see sentFile()} reads it once, no further than one byte past the purpose's largest file. A body
 * that arrives shorter than its stated length is one PHP could not hold, its requests' memory folder
 * being full, and is answered as unavailable for now, never as an empty or a cut file.
 */
abstract class FileBodyRequest extends ApiRequest
{
    /** How long a caller whose body could not be held waits before sending it again, in seconds. */
    public const int RETRY_SECONDS = 10;

    /** How many bytes of the body are copied at a time. */
    private const int CHUNK_BYTES = 65536;

    /**
     * The form request of a file body, made from the request with the body as its stream, and checked.
     *
     * @param  Request  $request  The request as it reached the layer.
     * @param  Container  $container  Laravel's container, which the checking uses.
     *
     * @throws ValidationException When the input is refused.
     * @throws \ReflectionException When the class cannot be made.
     */
    public static function taken(Request $request, Container $container): static
    {
        $made = (new \ReflectionClass(static::class))->newInstance();
        $made->initialize($request->query->all(), [], $request->attributes->all(), $request->cookies->all(), [], $request->server->all(), $request->getContent(true));
        $made->headers->replace($request->headers->all());
        $made->setRequestLocale($request->getLocale());
        $made->setDefaultRequestLocale($request->getDefaultLocale());
        $made->setJson(new InputBag);
        $made->setUserResolver($request->getUserResolver());
        $made->setRouteResolver($request->getRouteResolver());
        $made->setContainer($container);
        $made->validateResolved();

        return $made;
    }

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
     * to a disk here, and read no further than one byte past the largest file its purpose takes, which
     * the part that keeps it then refuses as too large.
     *
     * @param  int  $largestBytes  The largest file the purpose takes, in bytes.
     * @return \SplFileObject|Refusal A refusal with code `requestTooLarge` for a POST whose stated length
     *                                is past what PHP reads of a POST; `unavailable`, saying how long to
     *                                wait, when fewer bytes arrived than the length stated.
     *
     * @throws \RuntimeException When the body cannot be read.
     */
    public function sentFile(int $largestBytes): \SplFileObject|Refusal
    {
        $header = $this->headers->get('Content-Length');
        $stated = is_string($header) && ctype_digit($header) ? (int) $header : null;
        $postLimit = ini_parse_quantity((string) ini_get('post_max_size'));
        // PHP drops the whole of a POST body past this, with only a warning of its own.
        if ($stated !== null && $this->isMethod('POST') && $postLimit > 0 && $stated > $postLimit) {
            return StandardRefusals::requestTooLarge($postLimit);
        }
        $wanted = max(0, $largestBytes) + 1;
        $file = new \SplTempFileObject(-1);
        $body = $this->getContent(true);
        if (! is_resource($body)) {
            throw new \RuntimeException('The body sent could not be read.');
        }
        $read = 0;
        while ($read < $wanted && ! feof($body)) {
            $chunk = fread($body, max(1, min(self::CHUNK_BYTES, $wanted - $read)));
            if ($chunk === false) {
                throw new \RuntimeException('The body sent could not be read.');
            }
            $file->fwrite($chunk);
            $read += strlen($chunk);
        }
        if ($stated !== null && $read < min($stated, $wanted)) {
            $this->container->make(LoggerInterface::class)->warning('A file sent arrived shorter than its stated length: the requests\' memory folder may be full', ['statedBytes' => $stated, 'arrivedBytes' => $read]);

            return new Refusal(
                RefusalCode::Unavailable,
                'The file could not be accepted just now. Send it again in '.self::RETRY_SECONDS.' seconds.',
                'Fewer bytes of the body arrived than its Content-Length states, so the server could not hold it now; send it again in '.self::RETRY_SECONDS.' seconds.',
            );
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
