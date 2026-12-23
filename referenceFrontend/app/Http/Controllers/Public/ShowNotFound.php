<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Every address no page has, answered inside the web group (bootstrap/app.php), so its 404 page is made with the
 * browser's session and is marked as any other page is for a signed-in person.
 */
final readonly class ShowNotFound
{
    /**
     * Answer that there is no page here.
     *
     * @throws NotFoundHttpException Always: the handler draws the 404 page.
     */
    public function __invoke(): never
    {
        throw new NotFoundHttpException;
    }
}
