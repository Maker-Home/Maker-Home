<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\System;

use App\ApiClient\ApiPool;
use App\ApiClient\MigrationList as Migrations;
use App\ApiClient\MigrationState;
use App\ApiClient\MigrationStepsState;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\SystemWords;

/**
 * The migrations of the System status page as they declare themselves (ADM-17, listMigrations): whether
 * a migration has applied or waits, and how its deferred steps stand, both shown from the start. It has
 * no search, no orders, no report and no stepping, since the operation takes no search or order and the
 * server has no report of it and no read of a migration's neighbors. Its built-in views are each status,
 * Applied and Waiting, and Steps failed.
 */
final readonly class MigrationList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.system';

    /** The operation that answers the list. */
    public const string OPERATION = 'listMigrations';

    /** The address's field of whether a migration has applied. */
    public const string STATE = 'state';

    /** The address's field of how a migration's deferred steps stand. */
    public const string STEPS_STATE = 'stepsState';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /** The list's declaration, as it is registered. */
    public static function declaration(): ListDeclaration
    {
        $states = [];
        $views = [];
        foreach (MigrationState::cases() as $state) {
            $states[$state->value] = SystemWords::migrationState($state);
            $views[] = new BuiltInView(SystemWords::migrationState($state), [self::STATE => $state->value]);
        }
        $stepsStates = [];
        foreach (MigrationStepsState::cases() as $state) {
            $stepsStates[$state->value] = SystemWords::stepsState($state);
        }
        $views[] = new BuiltInView('Steps failed', [self::STEPS_STATE => MigrationStepsState::Failed->value]);

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::choice(self::STATE, 'Status', $states)->shownFromStart(),
                ListFilter::choice(self::STEPS_STATE, 'Deferred steps', $stepsStates)->shownFromStart(),
            ],
            views: $views,
        );
    }

    /** A page of the list, at the page and under the filters the query names. */
    public function page(ListQuery $query): Migrations|Refusal
    {
        return $this->pool->listMigrations(
            state: MigrationState::tryFrom($query->get(self::STATE) ?? ''),
            stepsState: MigrationStepsState::tryFrom($query->get(self::STEPS_STATE) ?? ''),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }
}
