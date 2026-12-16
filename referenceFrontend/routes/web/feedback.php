<?php

/*
 * The Feedback widget (docs/design.md ADM-19): its two script files, served from the frontend's own address
 * outside the steps of the web group, so they start and read no session; and the endpoint the widget sends a
 * report to, which passes it on to the server as the person signed in through this browser.
 */

declare(strict_types=1);

use App\Http\Controllers\Feedback\SendFeedback;
use App\Http\Controllers\Feedback\ServeFeedbackWidget;
use Illuminate\Support\Facades\Route;

Route::get('/feedback-widget/{file}', ServeFeedbackWidget::class)->where('file', 'feedback\.js|feedbackPanel\.js')
    ->withoutMiddleware('web')->name('feedback.widget');
Route::post('/feedback', SendFeedback::class)->name('feedback.send');
