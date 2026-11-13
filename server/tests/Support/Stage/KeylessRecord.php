<?php

declare(strict_types=1);

namespace Tests\Support\Stage;

use Illuminate\Database\Eloquent\Model;

/**
 * A model with no public id, whose route key is its row key: the fixture caller refuses to answer with it.
 */
final class KeylessRecord extends Model {}
