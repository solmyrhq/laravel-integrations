<?php

declare(strict_types=1);

namespace Integrations\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Sanctum\Contracts\HasApiTokens;

interface ServiceAccount extends Authenticatable, HasApiTokens
{
    public function isEnabled(): bool;
}
