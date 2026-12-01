<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\AuditTrail;
use App\Services\Audit\AuditTrailService;
use Illuminate\Database\Eloquent\Model;

class AuditableObserver
{
    private static bool $paused = false;

    public function __construct(
        private readonly AuditTrailService $auditTrailService,
    ) {}

    public static function pause(): void
    {
        self::$paused = true;
    }

    public static function resume(): void
    {
        self::$paused = false;
    }

    public static function isPaused(): bool
    {
        return self::$paused;
    }

    public function created(Model $model): void
    {
        if (! $this->shouldAudit()) {
            return;
        }

        $after = $this->filterAttributes($model, $model->getAttributes());

        $this->auditTrailService->recordModelEvent(
            model: $model,
            action: AuditTrail::ACTION_CREATED,
            before: null,
            after: $after,
        );
    }

    public function updated(Model $model): void
    {
        if (! $this->shouldAudit()) {
            return;
        }

        $excluded = $this->excludedAttributes($model);
        $changes = array_diff_key($model->getChanges(), array_flip($excluded));

        if ($changes === []) {
            return;
        }

        $before = [];
        $after = [];

        foreach ($changes as $key => $newValue) {
            $before[$key] = $model->getOriginal($key);
            $after[$key] = $newValue;
        }

        $this->auditTrailService->recordModelEvent(
            model: $model,
            action: AuditTrail::ACTION_UPDATED,
            before: $before,
            after: $after,
        );
    }

    public function deleted(Model $model): void
    {
        if (! $this->shouldAudit()) {
            return;
        }

        $before = $this->filterAttributes($model, $model->getOriginal());

        $this->auditTrailService->recordModelEvent(
            model: $model,
            action: AuditTrail::ACTION_DELETED,
            before: $before,
            after: null,
        );
    }

    public function restored(Model $model): void
    {
        if (! $this->shouldAudit()) {
            return;
        }

        $after = $this->filterAttributes($model, $model->getAttributes());

        $this->auditTrailService->recordModelEvent(
            model: $model,
            action: AuditTrail::ACTION_RESTORED,
            before: null,
            after: $after,
        );
    }

    private function shouldAudit(): bool
    {
        return tenancy()->initialized && ! self::$paused;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function filterAttributes(Model $model, array $attributes): array
    {
        return array_diff_key($attributes, array_flip($this->excludedAttributes($model)));
    }

    /**
     * @return array<int, string>
     */
    private function excludedAttributes(Model $model): array
    {
        $base = [
            $model->getUpdatedAtColumn(),
            'created_at',
            'deleted_at',
            ...$model->getHidden(),
        ];

        $filtered = array_filter($base, static fn (mixed $col): bool => is_string($col) && $col !== '');

        return array_values($filtered);
    }
}
