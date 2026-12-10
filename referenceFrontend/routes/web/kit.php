<?php

/*
 * The component pages: the overview of the kit's groups, in each face's layout (/components,
 * /components/portal, /components/admin), and each group's page of parts in each face's layout
 * (/components/{group}, /components/{group}/{face}, App\Enums\KitGroup), and each group's page of the
 * theme's elements (/components/theme/{group}, /components/theme/{group}/{face}, App\Enums\ThemeGroup),
 * registered after the kit's other pages so each keeps its own address; and
 * the overview in the kit's own shell in each area (/components/shell/public, member, admin), with a sample form's
 * page that it opens in the modal (/components/modal), and the approved sketches drawn whole from the
 * kit's parts (/components/sketches/visitorHome, visitorPanel, memberPanel, memberHome, badge), and the
 * roster's parts with the addresses their sample forms and their live scan panel send to (/components/roster), and onboarding's list of steps (/components/onboarding), and the registration panel in each face's
 * layout (/components/register, /components/register/{face}),
 * and a sample guided tour over the sample form
 * (/components/tour), and a strip of tabs that switch in place (/components/tabs, /components/tabs/reading), and a record's page in
 * sections that is no form (/components/record), and one that is its form and is saved in several ways (/components/record/saves), and the parts that act in place with the addresses their presses send to, the
 * note's form and the guests' sheet (/components/inPlace), and the permissions with the address their sample form sends to (/components/permissions), and the combobox in each of its states, which answers its live sample's rows by POST (/components/combobox), served on every site
 * (App\Http\Controllers\Kit\ShowComponents, ShowComponentGroup, ShowThemeGroup, ShowComponentShell,
 * ShowSampleForm, SaveSampleForm, ShowSketch, ShowRosterParts, SendRosterSample, SendScanSample,
 * ShowOnboardingParts, ShowRegisterParts, ShowTourParts, ShowTabParts, ShowRecordParts, ShowRecordSavesParts, ShowInPlaceParts, ShowInPlaceNote, ShowInPlaceGuests, ShowInPlaceMark, SendInPlaceSample, ShowPermissionParts, SendPermissionsSample, ShowComboboxParts).
 */

declare(strict_types=1);

use App\Enums\KitGroup;
use App\Enums\KitInPlacePress;
use App\Enums\KitSketch;
use App\Enums\PageArea;
use App\Enums\ThemeGroup;
use App\Http\Controllers\Kit\SaveSampleForm;
use App\Http\Controllers\Kit\SendInPlaceSample;
use App\Http\Controllers\Kit\SendPermissionsSample;
use App\Http\Controllers\Kit\SendRosterSample;
use App\Http\Controllers\Kit\SendScanSample;
use App\Http\Controllers\Kit\ShowComboboxParts;
use App\Http\Controllers\Kit\ShowComponentGroup;
use App\Http\Controllers\Kit\ShowComponents;
use App\Http\Controllers\Kit\ShowComponentShell;
use App\Http\Controllers\Kit\ShowInPlaceGuests;
use App\Http\Controllers\Kit\ShowInPlaceMark;
use App\Http\Controllers\Kit\ShowInPlaceNote;
use App\Http\Controllers\Kit\ShowInPlaceParts;
use App\Http\Controllers\Kit\ShowOnboardingParts;
use App\Http\Controllers\Kit\ShowPermissionParts;
use App\Http\Controllers\Kit\ShowRecordParts;
use App\Http\Controllers\Kit\ShowRecordSavesParts;
use App\Http\Controllers\Kit\ShowRegisterParts;
use App\Http\Controllers\Kit\ShowRosterParts;
use App\Http\Controllers\Kit\ShowSampleForm;
use App\Http\Controllers\Kit\ShowSketch;
use App\Http\Controllers\Kit\ShowTabParts;
use App\Http\Controllers\Kit\ShowThemeGroup;
use App\Http\Controllers\Kit\ShowTourParts;
use Illuminate\Support\Facades\Route;

Route::get('/components/shell/{area}', ShowComponentShell::class)
    ->whereIn('area', array_map(static fn (PageArea $area): string => $area->value, PageArea::cases()))
    ->name('kit.shell');
Route::get('/components/sketches/{sketch}', ShowSketch::class)
    ->whereIn('sketch', array_map(static fn (KitSketch $sketch): string => $sketch->value, KitSketch::cases()))
    ->name('kit.sketch');
Route::get('/components/modal', ShowSampleForm::class)->name('kit.modal');
Route::post('/components/modal', SaveSampleForm::class)->name('kit.modal.save');
Route::get('/components/roster', ShowRosterParts::class)->name('kit.roster');
Route::match(['POST', 'PUT', 'PATCH', 'DELETE'], '/components/roster/sample', SendRosterSample::class)->name('kit.roster.send');
Route::post('/components/roster/scan', SendScanSample::class)->name('kit.roster.scan');
Route::get('/components/onboarding', ShowOnboardingParts::class)->name('kit.onboarding');
Route::get('/components/tour', ShowTourParts::class)->name('kit.tour');
Route::get('/components/register/{face?}', ShowRegisterParts::class)->whereIn('face', ShowComponents::FACES)->name('kit.register');
Route::get('/components/tabs', ShowTabParts::class)->name(ShowTabParts::OVERVIEW);
Route::get('/components/tabs/reading', ShowTabParts::class)->name(ShowTabParts::READING);
Route::get('/components/record', ShowRecordParts::class)->name('kit.record');
Route::get('/components/record/saves', ShowRecordSavesParts::class)->name('kit.record.saves');
Route::get('/components/inPlace', ShowInPlaceParts::class)->name('kit.inPlace');
Route::get('/components/inPlace/note', ShowInPlaceNote::class)->name('kit.inPlace.note');
Route::get('/components/inPlace/guests', ShowInPlaceGuests::class)->name('kit.inPlace.guests');
Route::get('/components/inPlace/mark.js', ShowInPlaceMark::class)->name('kit.inPlace.mark');
Route::post('/components/inPlace/{press}', SendInPlaceSample::class)
    ->whereIn('press', array_map(static fn (KitInPlacePress $press): string => $press->value, KitInPlacePress::cases()))
    ->name('kit.inPlace.send');
Route::get('/components/permissions', ShowPermissionParts::class)->name('kit.permissions');
Route::post('/components/permissions', SendPermissionsSample::class)->name('kit.permissions.send');
Route::match(['GET', 'POST'], '/components/combobox', ShowComboboxParts::class)->name('kit.combobox');
Route::get('/components/theme/{group}/{face?}', ShowThemeGroup::class)
    ->whereIn('group', array_map(static fn (ThemeGroup $group): string => $group->value, ThemeGroup::cases()))
    ->whereIn('face', ShowComponents::FACES)
    ->name('kit.theme');
Route::get('/components/{group}/{face?}', ShowComponentGroup::class)
    ->whereIn('group', KitGroup::withPages())
    ->whereIn('face', ShowComponents::FACES)
    ->name('kit.group');
Route::get('/components/{face?}', ShowComponents::class)->whereIn('face', ShowComponents::FACES)->name('kit.components');
