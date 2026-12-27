<?php

declare(strict_types=1);

namespace Integrations\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

class UntimestampedTestModel extends Model
{
    public $timestamps = false;

    protected $table = 'integrations';
}
