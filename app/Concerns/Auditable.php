<?php

declare(strict_types=1);

namespace App\Concerns;

use App\Observers\AuditableObserver;
use Illuminate\Database\Eloquent\Model;

trait Auditable
{
    public static function bootAuditable(): void
    {
        static::created(static function (Model $model): void {
            app(AuditableObserver::class)->created($model);
        });

        static::updated(static function (Model $model): void {
            app(AuditableObserver::class)->updated($model);
        });

        static::deleted(static function (Model $model): void {
            app(AuditableObserver::class)->deleted($model);
        });

        if (method_exists(static::class, 'restored')) {
            static::restored(static function (Model $model): void {
                app(AuditableObserver::class)->restored($model);
            });
        }
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function withoutAuditing(callable $callback): mixed
    {
        $wasPaused = AuditableObserver::isPaused();
        AuditableObserver::pause();

        try {
            return $callback();
        } finally {
            if (! $wasPaused) {
                AuditableObserver::resume();
            }
        }
    }
}
