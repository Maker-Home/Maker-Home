<?php

declare(strict_types=1);

namespace App\Contracts\Stubs;

/**
 * The mark of a stub: the class that answers a contract until the part that fulfils it binds its
 * own, so that a contract is bound before it is fulfilled. A contract still answered by a class with this mark
 * is waiting for its part, and `mh stubs waiting` names it, so a part that never binds, or binds another
 * contract, is seen and is not left serving the default for good.
 */
interface StubBinding {}
