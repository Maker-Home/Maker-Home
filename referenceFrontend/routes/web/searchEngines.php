<?php

/*
 * What a search engine reads beside the pages (docs/design.md POR-24): the robots file and the sitemap,
 * each drawn by a controller (App\Http\Controllers\Public\SearchEngines). Anyone may fetch them; they pass no
 * sign-in door and open no session, since their answers may be kept by anyone for an hour (SEC-62).
 */

declare(strict_types=1);

use App\Http\Controllers\Public\SearchEngines\ShowRobots;
use App\Http\Controllers\Public\SearchEngines\ShowSitemap;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get(ShowRobots::URL, ShowRobots::class)->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class])->name('public.robots');
Route::get(ShowSitemap::URL, ShowSitemap::class)->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class])->name('public.sitemap');
