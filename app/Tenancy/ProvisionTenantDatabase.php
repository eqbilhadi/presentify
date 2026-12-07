<?php

declare(strict_types=1);

namespace App\Tenancy;

use Illuminate\Bus\Queueable;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\ParallelTesting;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Jobs\CreateDatabase;
use Stancl\Tenancy\Jobs\MigrateDatabase;
use Stancl\Tenancy\Jobs\SeedDatabase;

class ProvisionTenantDatabase
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly TenantWithDatabase $tenant,
    ) {}

    public function handle(): void
    {
        if ($this->canUseSqliteTestTemplate()) {
            $this->provisionFromSqliteTemplate();

            return;
        }

        $this->provisionNormally();
    }

    private function provisionNormally(): void
    {
        CreateDatabase::dispatchSync($this->tenant);
        MigrateDatabase::dispatchSync($this->tenant);
        SeedDatabase::dispatchSync($this->tenant);
    }

    private function canUseSqliteTestTemplate(): bool
    {
        if (! app()->runningUnitTests()) {
            return false;
        }

        $centralConnection = (string) config('tenancy.database.central_connection', 'sqlite');
        $driver = config("database.connections.{$centralConnection}.driver");

        return $driver === 'sqlite';
    }

    private function provisionFromSqliteTemplate(): void
    {
        $templatePath = $this->resolveTemplatePath();
        $targetPath = database_path($this->tenant->database()->getName());

        File::ensureDirectoryExists(dirname($targetPath));

        if (is_file($templatePath) && filesize($templatePath) > 0) {
            File::copy($templatePath, $targetPath);

            return;
        }

        $this->provisionNormally();

        // Flush any open SQLite handle before snapshotting the template file.
        DB::purge('tenant');

        if (is_file($targetPath)) {
            File::ensureDirectoryExists(dirname($templatePath));
            $tmpTemplatePath = $templatePath.'.'.getmypid().'.tmp';
            File::copy($targetPath, $tmpTemplatePath);
            @rename($tmpTemplatePath, $templatePath);
        }
    }

    private function resolveTemplatePath(): string
    {
        $workerToken = (string) (ParallelTesting::token() ?: 'serial');
        $schemaHash = $this->computeSchemaHash();

        return storage_path("framework/testing/tenant_tpl_{$workerToken}_{$schemaHash}.sqlite");
    }

    private function computeSchemaHash(): string
    {
        $fingerprintParts = [];

        $migrationFiles = File::glob(database_path('migrations/tenant/*.php')) ?: [];
        sort($migrationFiles);

        foreach ($migrationFiles as $file) {
            $fingerprintParts[] = basename($file).':'.filemtime($file).':'.filesize($file);
        }

        $seederFiles = [
            database_path('seeders/TenantDatabaseSeeder.php'),
            database_path('seeders/TenantRolesAndPermissionsSeeder.php'),
            database_path('seeders/TenantMenuSeeder.php'),
        ];

        foreach ($seederFiles as $file) {
            if (is_file($file)) {
                $fingerprintParts[] = basename($file).':'.filemtime($file).':'.filesize($file);
            }
        }

        return substr(md5(implode('|', $fingerprintParts)), 0, 12);
    }
}
