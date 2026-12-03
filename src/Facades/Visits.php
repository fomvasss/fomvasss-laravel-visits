<?php

declare(strict_types=1);

namespace Fomvasss\Visits\Facades;

use Fomvasss\Visits\VisitsManager;
use Illuminate\Support\Facades\Facade;

/**
 * @method static void track(string $name, ?\Illuminate\Database\Eloquent\Model $eventable = null, ?array $meta = null, ?string $inheritFrom = null)
 * @method static void identify(\Illuminate\Contracts\Auth\Authenticatable $user, ?\Illuminate\Database\Eloquent\Model $eventable = null, ?string $inheritFrom = null)
 * @method static array whoami(?\Illuminate\Http\Request $request = null, ?string $ip = null)
 * @method static array|null attributionFor(\Illuminate\Database\Eloquent\Model $model, ?string $event = null)
 */
class Visits extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return VisitsManager::class;
    }
}
