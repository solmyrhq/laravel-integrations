<?php

declare(strict_types=1);

namespace Integrations\Tests\Fixtures;

use Illuminate\Foundation\Auth\User;
use Laravel\Sanctum\HasApiTokens;

final class InboundUser extends User
{
    use HasApiTokens;

    public $timestamps = false;
}
