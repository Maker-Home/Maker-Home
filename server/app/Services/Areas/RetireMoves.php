<?php

declare(strict_types=1);

namespace App\Services\Areas;

use App\Contracts\PermissionAnswer;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Controllers\Api\Areas\ChangeArea;
use App\Http\Controllers\Api\Hardware\SetHardwareLocation;
use App\Http\Controllers\Api\Tools\ChangeTool;
use App\Models\Areas\Area;
use App\Models\Hardware\Hardware;
use App\Models\Tools\Tool;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclaration;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Routing\Router;

/**
 * Whether a caller may move what is inside an area as it is retired (docs/design.md ACC-29, HW-5, PRM-7,
 * P12): nobody does through retiring what they could not do by itself. Each type of thing that moves asks
 * what the operation that moves one of it by hand declares, read from that operation's own route and never
 * copied: an area inside what changing an area declares, a tool what changing a tool declares, a piece of
 * hardware what locating it declares. Its permission is asked of each record that moves and of the area
 * that takes them, and its reauthentication is asked once where any of that type moves. A permission the
 * caller lacks for any of them is refused `permissionMissing`, naming it; a missing reauthentication is
 * refused `reauthenticationNeeded`.
 */
final readonly class RetireMoves
{
    /** The operation the reauthentication is asked for, as the contract names it. */
    private const string OPERATION_ID = 'retireArea';

    /**
     * @param  Router  $router  The routes of the operations that move each type by hand.
     * @param  OperationDeclarations  $operations  Reads what each declares.
     * @param  PermissionAnswer  $permissions  Whether the caller holds each permission for each record.
     * @param  ReauthenticationVerifier  $reauthentications  Whether a reauthentication that counts is there.
     */
    public function __construct(
        private Router $router,
        private OperationDeclarations $operations,
        private PermissionAnswer $permissions,
        private ReauthenticationVerifier $reauthentications,
    ) {}

    /**
     * The check that {@see Areas::retire()} asks of what is about to move.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Area  $retired  The area retired.
     * @param  Area  $moveTo  The area that takes what is inside.
     * @return \Closure(list<Area>, list<Tool>, list<Hardware>): ?Refusal Null where the caller may move it all.
     */
    public function check(Caller $caller, Area $retired, Area $moveTo): \Closure
    {
        return function (array $areas, array $tools, array $hardware) use ($caller, $retired, $moveTo): ?Refusal {
            foreach ([ChangeArea::class => $areas, ChangeTool::class => $tools, SetHardwareLocation::class => $hardware] as $controller => $moving) {
                if ($moving !== []) {
                    $refused = $this->mayMove($caller, $this->declared($controller), $moving, $moveTo, $retired);
                    if ($refused !== null) {
                        return $refused;
                    }
                }
            }

            return null;
        };
    }

    /**
     * Null where the caller may move these records of one type as its own operation would let them.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  OperationDeclaration  $declared  What the operation that moves one by hand declares.
     * @param  array<object>  $moving  The records that move, of one type.
     * @param  Area  $moveTo  The area that takes them.
     * @param  Area  $retired  The area retired, which the reauthentication names.
     */
    private function mayMove(Caller $caller, OperationDeclaration $declared, array $moving, Area $moveTo, Area $retired): ?Refusal
    {
        $permission = $declared->permission ?? throw new \LogicException('A move by hand is never public.');
        foreach ([...$moving, $moveTo] as $record) {
            $answer = $this->permissions->forRecord($caller, $permission, $record);
            if ($answer instanceof Refusal) {
                return $answer->code === RefusalCode::SecondFactorNeeded ? $answer : StandardRefusals::permissionMissing($permission);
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
     * @param  class-string  $controller  The controller.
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
