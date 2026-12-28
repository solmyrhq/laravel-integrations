<?php

declare(strict_types=1);

namespace Integrations\Tests\Fixtures;

use Illuminate\Foundation\Auth\User;
use Integrations\Contracts\ServiceAccount;
use Laravel\Sanctum\HasApiTokens;

final class InboundAccount extends User implements ServiceAccount
{
    use HasApiTokens;

    public $timestamps = false;

    public function isEnabled(): bool
    {
        return $this->disabled_at === null;
    }
}
