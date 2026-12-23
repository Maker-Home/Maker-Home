<?php

declare(strict_types=1);

namespace App\Services\Areas;

use App\Contracts\Authorizer;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Controllers\Api\Areas\ChangeArea;
use App\Http\Controllers\Api\Areas\SetAreaAgeLines;
use App\Http\Controllers\Api\Certifications\ChangeCertification;
use App\Http\Controllers\Api\Hardware\SetHardwareLocation;
use App\Http\Controllers\Api\Programs\ChangeProgram;
use App\Http\Controllers\Api\Sessions\ChangeSession;
use App\Http\Controllers\Api\Tools\ChangeTool;
use App\Models\Areas\Area;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclaration;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\StandardRefusals;
use App\Support\Areas\AreaRetirement;
use App\Support\Refusal;
use Illuminate\Routing\Router;

/**
 * Whether a caller may move what uses an area as it is retired (ACC-29, HW-5, PRM-7, P12): nobody does
 * through retiring what they could not do by itself.
 *
 * Each type of thing that moves asks what the operation that moves one of it by hand declares, read from
 * that operation's own route and never copied. Its permission is asked of each record that moves and of the
 * area that takes them, the age lines' of that area alone, and its reauthentication is asked once where any
 * of that type moves. A permission the caller lacks for any of them is refused `permissionMissing`, naming
 * it; a missing reauthentication is refused `reauthenticationNeeded`.
 */
final readonly class RetireMoves
{
    /** The operation the reauthentication is asked for, as the contract names it. */
    private const string OPERATION_ID = 'retireArea';

    /**
     * @param  Router  $router  The routes of the operations that move each type by hand.
     * @param  OperationDeclarations  $operations  Reads what each declares.
     * @param  Authorizer  $permissions  Whether the caller holds each permission for each record.
     * @param  ReauthenticationVerifier  $reauthentications  Whether a reauthentication that counts is there.
     */
    public function __construct(
        private Router $router,
        private OperationDeclarations $operations,
        private Authorizer $permissions,
        private ReauthenticationVerifier $reauthentications,
    ) {}

    /**
     * The check of what is about to move from the retired area to the area that takes it.
     *
     * @return \Closure(AreaRetirement): ?Refusal Null where the caller may move it all.
     */
    public function check(Caller $caller, Area $retired, Area $moveTo): \Closure
    {
        return function (AreaRetirement $contents) use ($caller, $retired, $moveTo): ?Refusal {
            $types = [
                [ChangeArea::class, $contents->areas],
                [ChangeTool::class, $contents->tools],
                [SetHardwareLocation::class, $contents->hardware],
                [ChangeSession::class, $contents->comingSessions],
                [ChangeSession::class, $contents->sessionAccess],
                [ChangeProgram::class, $contents->programAccess],
                [ChangeCertification::class, $contents->certifications],
            ];
            foreach ($types as [$controller, $moving]) {
                if ($moving !== []) {
                    $refused = $this->mayMove($caller, $this->declared($controller), $moving, $moveTo, $retired);
                    if ($refused !== null) {
                        return $refused;
                    }
                }
            }

            // Age lines are written on the area that takes them alone, so its permission is the one asked.
            return $contents->ageLines === null ? null : $this->mayMove($caller, $this->declared(SetAreaAgeLines::class), [], $moveTo, $retired);
        };
    }

    /**
     * Null where the caller may move these records of one type as the operation that moves one by hand
     * would let them.
     *
     * @param  array<object>  $moving  The records that move, of one type.
     * @param  Area  $retired  The area retired, which the reauthentication names.
     */
    private function mayMove(Caller $caller, OperationDeclaration $declared, array $moving, Area $moveTo, Area $retired): ?Refusal
    {
        $permission = $declared->permission ?? throw new \LogicException('A move by hand is never public.');
        foreach ([...$moving, $moveTo] as $record) {
            $result = $this->permissions->checkRecord($caller, $permission, $record);
            if ($result instanceof Refusal) {
                return $result->code === RefusalCode::SecondFactorNeeded ? $result : StandardRefusals::permissionMissing($permission);
            }
        }
        $asked = $declared->reauthentication === Reauthentication::RecentForOthers ? Reauthentication::Recent : $declared->reauthentication;
        if ($asked !== Reauthentication::None && ! $this->reauthentications->hasReauthentication($caller, $asked, self::OPERATION_ID, [$retired->public_id])) {
            return StandardRefusals::reauthenticationNeeded();
        }

        return null;
    }

    /**
     * What the operation of a controller declares, read from its route.
     *
     * @param  class-string  $controller
     *
     * @throws \LogicException Where no route serves it.
     */
    private function declared(string $controller): OperationDeclaration
    {
        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            if ($route->getControllerClass() === $controller) {
                return $this->operations->read($route);
            }
        }

        throw new \LogicException("No route serves {$controller}.");
    }
}
