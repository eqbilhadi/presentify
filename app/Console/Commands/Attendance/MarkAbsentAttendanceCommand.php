<?php

declare(strict_types=1);

namespace App\Console\Commands\Attendance;

use App\Models\AttendancePolicy;
use App\Models\Tenant;
use App\Services\Attendance\AttendanceAbsenceService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class MarkAbsentAttendanceCommand extends Command
{
    protected $signature = 'attendance:mark-absent
        {--date= : Tanggal target (YYYY-MM-DD, default kemarin)}
        {--tenant= : Slug atau ID tenant tertentu}
        {--include-weekends : Tetap proses pegawai terjadwal akhir pekan meski hanya memakai kebijakan fallback}';

    protected $description = 'Menandai pegawai aktif terjadwal kerja tanpa catatan kehadiran/izin sebagai alpa (absent) pada setiap tenant aktif.';

    public function __construct(
        private readonly AttendanceAbsenceService $absenceService,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $dateOption = $this->option('date');
        $timezone = AttendancePolicy::resolveTimezone();

        $targetDate = is_string($dateOption) && trim($dateOption) !== ''
            ? CarbonImmutable::parse($dateOption, $timezone)->startOfDay()
            : CarbonImmutable::now($timezone)->subDay()->startOfDay();

        // Per-member ResolvedDaySchedule determines weekend working vs off status;
        // --include-weekends is kept for CLI backward compatibility.
        $skipWeekends = false;
        $tenantFilter = $this->option('tenant');

        $query = Tenant::query()->where('is_active', true);

        if (is_string($tenantFilter) && trim($tenantFilter) !== '') {
            $filter = trim($tenantFilter);
            $query->where(static function ($builder) use ($filter): void {
                $builder->where('id', $filter)->orWhere('slug', $filter);
            });
        }

        $tenants = $query->get()->filter(static fn (mixed $item): bool => $item instanceof Tenant)->values();

        if ($tenants->count() === 0) {
            $this->warn('Tidak ada tenant aktif yang cocok untuk diproses.');

            return self::SUCCESS;
        }

        $totalMarked = 0;

        foreach ($tenants as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            tenancy()->initialize($tenant);

            try {
                $result = $this->absenceService->markAbsentForDate($targetDate, $skipWeekends);
                $totalMarked += $result['marked'];

                $this->line(sprintf(
                    '[%s] %s -> alpa: %d, izin tersinkron: %d, libur: %d, off: %d, dilewati: %d',
                    $tenant->slug,
                    $result['date'],
                    $result['marked'],
                    $result['leave_synced'],
                    $result['holiday_skipped'],
                    $result['off_skipped'],
                    $result['skipped'],
                ));
            } finally {
                tenancy()->end();
            }
        }

        $this->info("Selesai. Total pegawai ditandai alpa: {$totalMarked}.");

        return self::SUCCESS;
    }
}
