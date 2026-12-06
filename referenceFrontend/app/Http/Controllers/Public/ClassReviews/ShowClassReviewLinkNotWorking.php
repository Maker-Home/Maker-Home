<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\ClassReviews;

use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /classReviews/notWorking`: the page a class review's link leads to when it no longer stands
 * (docs/design.md EVT-47, SEC-32), whatever the cause: the review was sent with it, it closed, or it was
 * never one. It calls nothing, and offers to sign in to the person's registrations, where a review they
 * sent is read back.
 */
final readonly class ShowClassReviewLinkNotWorking
{
    /** What the page says. */
    public const string WORDS = 'This link can\'t be used any more. If you already sent your review, you can sign in to see it with your registrations.';

    /**
     * @param  Factory  $views  Blade.
     */
    public function __construct(private Factory $views) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        return new Response($this->views->make('public.classReviews.notWorking')->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
