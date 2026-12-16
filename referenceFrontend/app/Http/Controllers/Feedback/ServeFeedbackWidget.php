<?php

declare(strict_types=1);

namespace App\Http\Controllers\Feedback;

use App\Http\Controllers\Pictures\ShowPublicPicture;
use App\Support\FeedbackWidget;
use Illuminate\Http\Response;

/**
 * `GET /feedback-widget/{file}`: one of the Feedback widget's two script files (docs/design.md ADM-19), read
 * from the package's folder and served from the frontend's own address, so the page's policy allows it as
 * any script of the frontend. Any other name is not found. Its address carries its version, so it is kept
 * for a year. The route stands outside the steps of the web group: it starts and reads no session.
 */
final readonly class ServeFeedbackWidget
{
    /**
     * @param  FeedbackWidget  $widget  Where the files are kept.
     */
    public function __construct(private FeedbackWidget $widget) {}

    /**
     * The file.
     *
     * @param  string  $file  The file's name, from the path.
     */
    public function __invoke(string $file): Response
    {
        $path = $this->widget->path($file);
        $script = $path !== null && is_file($path) ? file_get_contents($path) : false;
        if ($script === false) {
            return new Response('', 404, ['Cache-Control' => 'no-store']);
        }

        return new Response($script, 200, ['Content-Type' => 'text/javascript; charset=utf-8', 'Cache-Control' => ShowPublicPicture::KEPT_PUBLIC]);
    }
}
