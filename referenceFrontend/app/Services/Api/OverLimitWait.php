<?php

declare(strict_types=1);

namespace App\Services\Api;

use Illuminate\Container\Attributes\Scoped;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;

/**
 * Whether a call of this request was refused for a rate limit (`overLimit`, docs/design.md SEC-48), and the longest
 * wait the server gave with such a refusal, in seconds, from its `Retry-After` ({@see OverLimitTransport}). The page
 * shell reads it to say once, at the top, that the person made too many requests and how long to wait, and every
 * refusal of the same code drawn in the page then says nothing of its own. Only a page's load is said so: a form sent
 * that is refused for a rate limit says it beside the form in the server's words, as any refusal of it is.
 *
 * It is bound for the request.
 */
#[Scoped]
final class OverLimitWait
{
    /** How long to wait where a refusal for a rate limit named no wait the frontend can read. */
    public const int UNKNOWN_SECONDS = 60;

    /** The longest wait noted, in seconds; null while no call was refused for a rate limit. */
    private ?int $seconds = null;

    /** The page's load the wait was noted in; null while none was noted. */
    private ?Request $noted = null;

    /**
     * @param  Container  $container  The request being answered, asked at each use whether it is a page's load.
     */
    public function __construct(private readonly Container $container) {}

    /**
     * Note one refusal for a rate limit.
     *
     * @param  ?int  $seconds  The wait it gave, in seconds; null where it named none the frontend can read.
     */
    public function note(?int $seconds): void
    {
        $request = $this->loading();
        if ($request === null) {
            return;
        }
        $this->seconds = $this->noted === $request ? max($this->seconds ?? 0, $seconds ?? self::UNKNOWN_SECONDS) : $seconds ?? self::UNKNOWN_SECONDS;
        $this->noted = $request;
    }

    /**
     * The longest wait noted, in seconds; null while no call of this request was refused for a rate limit, and for a
     * request that is not a page's load.
     */
    public function seconds(): ?int
    {
        $request = $this->loading();

        return $request !== null && $request === $this->noted ? $this->seconds : null;
    }

    /**
     * The request being answered where it is a page's load; null for a form sent, or where there is none.
     */
    private function loading(): ?Request
    {
        $request = $this->container->make('request');

        return $request->isMethodSafe() ? $request : null;
    }

    /**
     * What the page says once at the top while a call of this request was refused for a rate limit; null while none was.
     */
    public function sentence(): ?string
    {
        $seconds = $this->seconds();

        return $seconds === null ? null : 'Too many requests. Wait '.$seconds.' '.($seconds === 1 ? 'second' : 'seconds').' and reload.';
    }
}
