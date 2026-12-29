# Rencana Implementasi Bertahap: Fase 6 (Jadwal Presensi Mingguan Dinamis, Roster Shift & Kalender Hari Libur)

Dokumen ini adalah rencana teknis siap eksekusi (dapat langsung dikerjakan oleh agen/model AI lain) untuk membangun fitur **Jadwal Presensi Mingguan Dinamis per Karyawan**, **Roster Override per Tanggal/Shift**, serta **Kalender Hari Libur Nasional/Instansi** pada **Presentify**, selaras dengan `docs/prd.md` (Fase 6: F6.1 s.d. F6.4) dan pedoman arsitektur wajib di `AGENTS.md`.

---

## 1. Ringkasan Keputusan Produk (Hasil Klarifikasi)

| Aspek | Keputusan Final |
| :--- | :--- |
| **Model Jadwal** | Kombinasi keduanya: **Template jam mingguan per hari (Senin sampai Minggu)** yang berulang + **Roster override per tanggal/shift**. |
| **Urutan Prioritas Resolusi** | `1.` **Roster Override Tanggal** (`att_schedule_overrides`) > `2.` **Kalender Hari Libur** (`att_holidays`) > `3.` **Jadwal Mingguan Individu** (`att_member_schedules`) > `4.` **Template Jadwal Unit** (`att_work_schedules` pada unit terdekat/leluhur, lalu default tenant) > `5.` **Fallback `att_policies`** (backward compatible penuh). |
| **Kontrol Akses (RBAC)** | **Admin Tenant** (`admin_tenant`, `superadmin_saas`): kelola seluruh unit, template jadwal, dan hari libur. **Verifier/Atasan** (`verifier`): kelola penugasan jadwal individu, roster override, bulk assign, salin minggu lalu, dan CSV **terbatas** pada unit dipimpin/sendiri + turunan aktif + unit delegasi aktif (`DelegationService`). **Karyawan** (`member`): lihat jadwal pribadi (*read-only*) di `/my-schedule`. |
| **Fitur Wajib Masuk Scope** | Matriks/kalender mingguan interaktif (`karyawan x 7 hari`), *bulk assign* per unit/minggu, **Salin dari Minggu Sebelumnya**, **Impor/Ekspor CSV**, **Kalender Hari Libur (`att_holidays`)**, serta integrasi penuh ke evaluasi check-in/check-out, dashboard harian, dan `attendance:mark-absent`. |
| **Out-of-Scope (Ditunda)** | Pengajuan **tukar jadwal/shift antar karyawan (*shift swap workflow*)** tidak dikerjakan pada Fase 6. |

---

## 2. Aturan Arsitektur & Operasional (Wajib Sesuai `AGENTS.md`)

1. **Database-per-Tenant:** Seluruh migrasi jadwal ditempatkan di `database/migrations/tenant/`. Model (`Holiday`, `WorkSchedule`, `MemberSchedule`, `ScheduleOverride`) **dilarang** memakai trait `CentralConnection`.
2. **3-Layer Routing Datar (Maksimal 1 Level Folder):**
   - Rute ditempatkan langsung di file datar `routes/tenant/schedule.php` (tanpa subfolder bertingkat, tanpa `Route::domain()`).
   - Setiap endpoint dilindungi middleware Spatie eksplisit (`permission:*`).
3. **Thin Controller, OOP Service & FormRequest:**
   - Controller di `app/Http/Controllers/Tenant/Schedule/` hanya memvalidasi via `FormRequest` di `app/Http/Requests/Tenant/Schedule/`, memanggil service di `app/Services/Schedule/`, lalu mengembalikan `Inertia::render` / `redirect` / `StreamedResponse`.
   - Seluruh logika bisnis, `DB::transaction`, scoping hierarki unit, dan audit log (`AuditTrailService`) wajib di Service.
4. **Standar Frontend & Anti-Slop UI:**
   - React 19 + TypeScript ketat (tanpa `any`), Inertia.js v3, shadcn/ui + Radix UI, Tailwind CSS v4, **Laravel Wayfinder** (tanpa hardcode URL), dan `tabular-nums` pada seluruh jam/tanggal/metrik.
   - Tidak menggunakan karakter em dash (`—`) di UI, copywriting, maupun komentar.
   - Selalu sediakan *loading state*, *empty state* informatif, *error/validation state* inline, responsif mobile/desktop (tabel matriks dengan sticky column atau tampilan kartu harian di mobile), dan aksesibilitas keyboard (`Esc` tutup dialog, `<label>` terhubung).
5. **1 Langkah per Giliran & Standar Verifikasi Wajib:**
   - Kerjakan **tepat 1 langkah checklist per turn**, centang `[x]` pada file ini dan catat ringkasan + bukti verifikasi di `docs/CHANGELOG.md` sebelum menunggu konfirmasi pengguna.
   - **Frontend Only:** `npm run types:check`, targeted `npx vp check <files>`, `npm run build`.
   - **Backend Only:** `php artisan test --parallel --processes=4`, `./vendor/bin/phpstan analyse --level=7 <touched files>`, `./vendor/bin/pint --test <touched files>`.
   - **Full-Stack:** Seluruh perintah Backend + Frontend di atas.
   - *(Catatan: 4 error PHPStan pra-eksis pada file OTP dan formatting pra-eksis pada `docs/prd.md` tidak perlu diubah; selalu jalankan PHPStan & `vp check` secara targeted pada file yang disentuh).*

---

## 3. Spesifikasi Skema Database Tenant (`database/migrations/tenant/`)

### 3.1 `att_holidays` (Kalender Hari Libur Nasional/Instansi)
| Kolom | Tipe | Catatan |
| :--- | :--- | :--- |
| `id` | `bigIncrements` | Primary key |
| `holiday_date` | `date` | Tanggal libur (`index`) |
| `name` | `string(150)` | Nama hari libur (mis. "Hari Kemerdekaan RI") |
| `holiday_type` | `string(30)` | `national`, `joint_leave`, `company` (default `national`) |
| `is_recurring` | `boolean` | Default `false`; jika `true`, cocokkan bulan-hari (`m-d`) setiap tahun |
| `unit_id` | `foreignId nullable` | FK `org_units.id` (`nullOnDelete`); `null` = berlaku seluruh instansi |
| `notes` | `string(500) nullable` | Keterangan tambahan |
| `created_by_member_id` | `foreignId nullable` | FK `org_members.id` (`nullOnDelete`) |
| `timestamps` | `timestamps` | |
- Indeks: `['holiday_date', 'unit_id']`, `['is_recurring', 'holiday_date']`.

### 3.2 `att_work_schedules` (Template Jadwal Mingguan)
| Kolom | Tipe | Catatan |
| :--- | :--- | :--- |
| `id` | `bigIncrements` | Primary key |
| `name` | `string(120)` | Nama template (mis. "Reguler 5 Hari (Jumat Pendek)") |
| `code` | `string(50) unique` | Kode unik uppercase |
| `description` | `string(500) nullable` | Deskripsi template |
| `unit_id` | `foreignId nullable` | FK `org_units.id` (`nullOnDelete`); `null` = global tenant |
| `policy_id` | `foreignId nullable` | FK `att_policies.id` (`nullOnDelete`); kebijakan metode/geofence pendamping |
| `weekly_days_json` | `json` | Struktur peta ISO weekday `"1"`..`"7"` (Senin..Minggu) |
| `is_default` | `boolean` | Default `false`; maksimal 1 template aktif sebagai default global |
| `is_active` | `boolean` | Default `true` |
| `timestamps` | `timestamps` | |

Struktur JSON `weekly_days_json` per hari (`"1"` = Senin, `"7"` = Minggu):
```json
{
  "1": {
    "is_working_day": true,
    "mode": "fixed",
    "start_time": "08:00",
    "end_time": "16:30",
    "break_minutes": 60,
    "crosses_midnight": false,
    "shift_code": null,
    "earliest_check_in": null,
    "latest_check_in": null,
    "required_daily_minutes": 450,
    "late_tolerance_minutes": null
  },
  "5": {
    "is_working_day": true,
    "mode": "fixed",
    "start_time": "08:00",
    "end_time": "15:00",
    "break_minutes": 90,
    "crosses_midnight": false,
    "shift_code": null,
    "earliest_check_in": null,
    "latest_check_in": null,
    "required_daily_minutes": 330,
    "late_tolerance_minutes": null
  },
  "6": { "is_working_day": false, "mode": "off" },
  "7": { "is_working_day": false, "mode": "off" }
}
```
*Aturan validasi:* `mode` bernilai `fixed | shift | flexi | off`. Jika `mode = 'off'`, `is_working_day` wajib `false`. Jika `mode = 'shift'`, `shift_code` wajib merujuk shift valid di `policy.rules_json.shifts` (atau mengisi `start_time` & `end_time`).

### 3.3 `att_member_schedules` (Penugasan Jadwal Mingguan Individu)
| Kolom | Tipe | Catatan |
| :--- | :--- | :--- |
| `id` | `bigIncrements` | Primary key |
| `member_id` | `foreignId` | FK `org_members.id` (`cascadeOnDelete`) |
| `work_schedule_id` | `foreignId nullable` | FK `att_work_schedules.id` (`nullOnDelete`) |
| `custom_weekly_days_json` | `json nullable` | Override mingguan kustom per individu jika tidak memakai template utuh |
| `effective_from` | `date` | Tanggal mulai berlaku |
| `effective_to` | `date nullable` | `null` = berlaku seterusnya sampai ada jadwal baru |
| `notes` | `string(255) nullable` | Catatan penugasan |
| `assigned_by_member_id` | `foreignId nullable` | FK `org_members.id` (`nullOnDelete`) |
| `timestamps` | `timestamps` | |
- Indeks: `['member_id', 'effective_from', 'effective_to']`.
- Invariant: Saat menetapkan jadwal baru untuk `member_id` dengan `effective_from = X` dan tanpa overlap ilegal, jadwal terbuka sebelumnya (`effective_to IS NULL` dan `effective_from < X`) ditutup otomatis ke `X - 1 hari` di dalam `DB::transaction`.

### 3.4 `att_schedule_overrides` (Roster Override Per Tanggal/Shift)
| Kolom | Tipe | Catatan |
| :--- | :--- | :--- |
| `id` | `bigIncrements` | Primary key |
| `member_id` | `foreignId` | FK `org_members.id` (`cascadeOnDelete`) |
| `schedule_date` | `date` | Tanggal spesifik |
| `override_type` | `string(20)` | `working`, `off`, `shift` |
| `shift_code` | `string(40) nullable` | Diisi saat `override_type = 'shift'` |
| `start_time` | `string(5) nullable` | Format `HH:MM` |
| `end_time` | `string(5) nullable` | Format `HH:MM` |
| `break_minutes` | `unsignedInteger` | Default `0` |
| `crosses_midnight` | `boolean` | Default `false` |
| `policy_id` | `foreignId nullable` | FK `att_policies.id` (`nullOnDelete`) |
| `reason` | `string(255) nullable` | Alasan perubahan roster |
| `assigned_by_member_id` | `foreignId nullable` | FK `org_members.id` (`nullOnDelete`) |
| `timestamps` | `timestamps` | |
- Unique: `['member_id', 'schedule_date']`.
- Indeks: `['schedule_date', 'override_type']`.

---

## 4. Kontrak Resolver Jadwal (`ScheduleResolverService`)

Service inti `App\Services\Schedule\ScheduleResolverService::resolveForMemberOnDate(Member $member, CarbonInterface $date): ResolvedDaySchedule` (gunakan Value Object `App\Data\Schedule\ResolvedDaySchedule` atau DTO readonly terketik ketat) mengembalikan:
- `date` (`YYYY-MM-DD`), `day_of_week_iso` (`1..7`)
- `source`: `'override' | 'holiday' | 'member_schedule' | 'unit_schedule' | 'default_schedule' | 'policy_fallback'`
- `is_working_day` (`bool`), `is_holiday` (`bool`), `holiday_name` (`?string`)
- `work_pattern`: `'fixed' | 'shift' | 'flexi' | 'off'`
- `shift_code` (`?string`), `shift_name` (`?string`)
- `start_time` (`?string`), `end_time` (`?string`), `crosses_midnight` (`bool`), `break_minutes` (`int`)
- `earliest_check_in` (`?string`), `latest_check_in` (`?string`), `required_daily_minutes` (`?int`)
- `late_tolerance_minutes` (`?int`, fallback ke `policy.rules_json.late_tolerance_minutes`)
- `policy` (`?AttendancePolicy`, prioritas: override `policy_id` -> template `policy_id` -> `PolicyManagementService::resolvePolicyForMember()`)

### Matriks Prioritas Eksak
1. **Roster Override (`att_schedule_overrides`)** untuk `(member_id, date)`:
   - Jika `off` -> `is_working_day = false`, `source = 'override'`.
   - Jika `working` atau `shift` -> `is_working_day = true`, `source = 'override'` (tetap wajib bertugas walau bertepatan dengan `att_holidays`).
2. **Kalender Hari Libur (`att_holidays`)**:
   - Cocok jika `unit_id IS NULL` atau `unit_id` ada di `UnitHierarchyService::ancestorIds($memberUnit, true)`, dan `(holiday_date = date)` atau `(is_recurring = true AND month-day = m-d)`.
   - Jika cocok -> `is_working_day = false`, `is_holiday = true`, `holiday_name = name`, `source = 'holiday'`.
3. **Jadwal Mingguan Individu (`att_member_schedules`)**:
   - Aktif pada `date` (`effective_from <= date` AND `(effective_to IS NULL OR effective_to >= date)`), urut `effective_from DESC, id DESC`.
   - Gunakan `custom_weekly_days_json[day]` atau `workSchedule.weekly_days_json[day]`, `source = 'member_schedule'`.
4. **Template Jadwal Unit (`att_work_schedules` aktif)**:
   - Cari pada `unit_id` terdekat dari leluhur unit member (`ancestorIds` dibalik dari unit sendiri ke root), `source = 'unit_schedule'`.
   - Bila tidak ada, cari template aktif global `is_default = true` & `unit_id IS NULL`, `source = 'default_schedule'`.
5. **Fallback `att_policies`**:
   - Panggil `PolicyManagementService::resolvePolicyForMember($member)` dan petakan `working_days`, `fixed`/`shifts`/`flexi` ke `ResolvedDaySchedule` dengan `source = 'policy_fallback'`.

**Catatan performa:** Sediakan metode batch `resolveForMembersInRange(Collection $members, CarbonImmutable $from, CarbonImmutable $to): array` yang melakukan *eager query* 4 tabel sekali saja (tanpa N+1 query!) untuk dipakai oleh Matriks Roster Mingguan, `DailyAttendanceDashboardService`, dan `AttendanceAbsenceService::markAbsentForDate()`.

---

## 5. Matriks RBAC & Navigasi Sidebar (`TenantRolesAndPermissionsSeeder` & `TenantMenuSeeder`)

| Menu / Sub-Menu | Route Name & URL | Prefix Permission | Aksi | Role Default |
| :--- | :--- | :--- | :--- | :--- |
| **Jadwal & Hari Libur** (Group Parent) | - | - | - | `superadmin_saas`, `admin_tenant`, `verifier`, `member` |
| *Template Jadwal* | `tenant.schedules.templates.index` (`/schedules/templates`) | `schedule_templates` | `view`, `create`, `update`, `delete` | `superadmin_saas`, `admin_tenant` |
| *Kalender Hari Libur* | `tenant.holidays.index` (`/holidays`) | `holidays` | `view`, `create`, `update`, `delete` | `superadmin_saas`, `admin_tenant` |
| *Roster Mingguan* | `tenant.schedules.roster.index` (`/schedules/roster`) | `schedules` | `view`, `assign` | `superadmin_saas`, `admin_tenant`, `verifier` |
| *Jadwal Saya* | `tenant.schedules.mine` (`/my-schedule`) | `my_schedule` | `view` | `superadmin_saas`, `admin_tenant`, `verifier`, `member` |

*Catatan:* Letakkan helper scoping di `App\Services\Schedule\ScheduleScopeService` (menggunakan `DelegationService::getAuthorizedUnitIdsForMember()` + unit sendiri beserta keturunan aktif) agar `verifier` mendapat `403` saat mencoba mengubah jadwal/roster pegawai di luar cakupan unitnya.

---

## 6. Rencana Checklist Langkah-Langkah Kecil

### Milestone 25: Fondasi Data, Model, RBAC & Resolver Jadwal (PRD F6.1 & F6.2)

- [x] **Langkah 25.1 `[Backend Only]`: Migrasi 4 Tabel Tenant & Eloquent Models**
    - Buat 4 migrasi di `database/migrations/tenant/`: `att_holidays`, `att_work_schedules`, `att_member_schedules`, `att_schedule_overrides` (tanpa `CentralConnection`).
    - Buat model `App\Models\Holiday`, `App\Models\WorkSchedule`, `App\Models\MemberSchedule`, `App\Models\ScheduleOverride` (gunakan trait `Auditable`, `protected $table`, typed casts & PHPDoc).
    - Buat Value Object `App\Data\Schedule\ResolvedDaySchedule`.
    - Perbarui `TenantRolesAndPermissionsSeeder` dan `TenantMenuSeeder` sesuai tabel RBAC §5 (idempoten, invalidate cache `MenuService`).
    - **Verifikasi:** `php artisan test --parallel --processes=4`, `./vendor/bin/phpstan analyse --level=7` (targeted), `./vendor/bin/pint --test` (targeted).

- [x] **Langkah 25.2 `[Backend Only]`: `ScheduleScopeService` & `ScheduleResolverService` (Single + Batch)**
    - Implementasikan `ScheduleScopeService` (reuse `DelegationService` & `UnitHierarchyService` untuk `all` vs `unit` scoping).
    - Implementasikan `ScheduleResolverService` dengan 5 tingkat prioritas §4 (`override > holiday > member_schedule > unit_schedule/default > policy_fallback`), dukungan `is_recurring` pada `att_holidays`, dukungan shift lintas tengah malam (`crosses_midnight`), serta metode batch bebas N+1 `resolveForMembersInRange()`.
    - Unit & Feature test komprehensif (`tests/Feature/Schedule/ScheduleResolverTest.php`) menguji seluruh 5 prioritas, konflik hari libur vs roster kerja, libur tahunan berulang, hierarki leluhur unit, rentang efektif `effective_from/effective_to`, dan `policy_fallback`.
    - **Verifikasi:** `php artisan test --parallel --processes=4`, `./vendor/bin/phpstan analyse --level=7` (targeted), `./vendor/bin/pint --test` (targeted).

### Milestone 26: Integrasi Engine Presensi, Dashboard Harian & Auto-Absent (PRD F6.4)

- [x] **Langkah 26.3 `[Backend Only]`: Integrasi `ScheduleResolverService` ke `PolicyEvaluatorService` & `AttendanceCheckInService`**
    - Tambahkan dukungan parameter opsional `?ResolvedDaySchedule $resolvedSchedule = null` pada `PolicyEvaluatorService::evaluate()` dan `isWorkingDay()` (tetap *backward compatible* bila `null`).
    - Pastikan saat jadwal harian `mode = 'fixed'`, jam masuk/pulang/istirahat/toleransi mengikuti jadwal hari tersebut (mis. Jumat pulang 15:00); saat `mode = 'shift'`, `shift_code` otomatis dipakai bila tidak dikirim eksplisit; saat `mode = 'flexi'`, jendela check-in & `required_daily_minutes` mengikuti hari tersebut; saat `is_holiday = true` atau `mode = 'off'`, hasil evaluasi menandai `is_working_day = false`.
    - Perbarui `AttendanceCheckInService::checkIn()` dan `checkOut()` agar me-resolve jadwal via `ScheduleResolverService`, menyimpan `shift_code` dan metadata `integrity_flags.schedule_source` (`override`/`holiday`/`member_schedule`/`unit_schedule`/`default_schedule`/`policy_fallback`), serta mengirimnya ke `PolicyEvaluatorService`.
    - Perbarui `AttendanceCheckInService::getWorkspaceData()` agar mengirim info `today_schedule` ke halaman check-in (tanpa mematahkan kontrak lama).
    - Feature test check-in/out dengan jadwal Jumat pendek, roster override shift malam, dan fallback kebijakan lama.
    - **Verifikasi:** `php artisan test --parallel --processes=4`, `./vendor/bin/phpstan analyse --level=7` (targeted), `./vendor/bin/pint --test` (targeted).

- [x] **Langkah 26.4 `[Backend Only]`: Integrasi ke `AttendanceAbsenceService`, `MarkAbsentAttendanceCommand` & `DailyAttendanceDashboardService`**
    - Perbarui `AttendanceAbsenceService::markAbsentForDate()` (gunakan `resolveForMembersInRange()`):
        - Ganti pengecekan kaku `isWeekend()` menjadi pengecekan per pegawai berbasis `ResolvedDaySchedule`:
            - Jika `is_holiday === true` (kecuali ditimpa roster `working`/`shift`) -> catat atau lewati sebagai `holiday` (jangan ditandai `absent`!).
            - Jika `is_working_day === false` (hari libur mingguan pegawai / roster `off`) -> lewati tanpa menandai `absent`!
            - Tetap pertahankan `--include-weekends` sebagai override CLI bila ingin tetap memproses pegawai yang memang terjadwal masuk di akhir pekan (default baru: pegawai yang **terjadwal kerja** pada Sabtu/Minggu tetap diproses, pegawai yang libur dilewati!).
    - Perbarui `DailyAttendanceDashboardService` agar pegawai dengan `is_holiday === true` atau `is_working_day === false` pada `selected_date` **tidak** dihitung ke `not_checked_in_count` / daftar *Belum Hadir Hari Ini* (tambahkan `scheduled_off_count` di `metrics` atau gabung rapi ke `holiday_count` dengan penjelasan akurat).
    - Feature test `MarkAbsentAttendanceCommand` dan `DailyAttendanceDashboardTest` dengan campuran pegawai masuk Sabtu, pegawai libur Sabtu, dan hari libur nasional.
    - **Verifikasi:** `php artisan test --parallel --processes=4`, `./vendor/bin/phpstan analyse --level=7` (targeted), `./vendor/bin/pint --test` (targeted).

### Milestone 27: Backend & UI Manajemen Template Jadwal & Kalender Hari Libur (PRD F6.1)

- [ ] **Langkah 27.1 `[Full-Stack]`: CRUD Template Jadwal Mingguan (`/schedules/templates`)**
    - Service `App\Services\Schedule\WorkScheduleService` (CRUD, toggle status, proteksi hapus default/masih dipakai, audit log via `AuditTrailService`).
    - FormRequests `StoreWorkScheduleRequest`, `UpdateWorkScheduleRequest` (validasi ketat struktur `weekly_days_json` untuk hari `"1"`..`"7"`).
    - Thin Controller `WorkScheduleController` + route di `routes/tenant/schedule.php` (`permission:schedule_templates.*`).
    - Frontend `resources/js/pages/tenant/schedules/templates/index.tsx` + tipe di `resources/js/types/schedule.ts`: tabel/kartu daftar template, dialog create/edit dengan editor visual 7 hari (Senin–Minggu, tombol cepat *Salin Senin ke Sel-Jum*, pilihan mode `fixed`/`shift`/`flexi`/`off`, jam masuk/pulang/istirahat, `crosses_midnight`, toleransi telat), empty/loading/error states, `tabular-nums`, Wayfinder.
    - Feature test CRUD, validasi `weekly_days_json`, RBAC (`403` untuk `verifier`/`member`).
    - **Verifikasi:** Full-Stack (Pest parallel, PHPStan level 7, Pint, `types:check`, targeted `vp check`, `npm run build`).

- [ ] **Langkah 27.2 `[Full-Stack]`: CRUD Kalender Hari Libur (`/holidays`)**
    - Service `App\Services\Schedule\HolidayService` (CRUD, filter tahun/tipe/unit, deteksi duplikat `(holiday_date, unit_id)`, audit log).
    - FormRequests `StoreHolidayRequest`, `UpdateHolidayRequest` + Controller `HolidayController` + route di `routes/tenant/schedule.php` (`permission:holidays.*`).
    - Frontend `resources/js/pages/tenant/schedules/holidays/index.tsx`: filter tahun & jenis (`Nasional`/`Cuti Bersama`/`Instansi`), daftar kronologis desktop table + mobile card list, dialog tambah/edit dengan toggle *Berulang setiap tahun* (`is_recurring`) dan pilihan cakupan unit (opsional), tombol hapus dengan konfirmasi.
    - Feature test CRUD, filter tahun, libur per unit vs global, dan RBAC (`403` untuk `verifier`/`member`).
    - **Verifikasi:** Full-Stack (Pest parallel, PHPStan level 7, Pint, `types:check`, targeted `vp check`, `npm run build`).

### Milestone 28: Matriks Roster Mingguan, Bulk Assign, Salin Minggu Lalu, CSV & Jadwal Saya (PRD F6.2 & F6.3)

- [ ] **Langkah 28.1 `[Backend Only]`: Backend Roster Service, Bulk Assign, Copy Previous Week & CSV**
    - Service `App\Services\Schedule\RosterManagementService`:
        - `getWeeklyMatrixData(User $actor, string $weekStart, ?int $unitId, ?string $search)`: mengembalikan daftar pegawai dalam cakupan `ScheduleScopeService` x 7 hari (Senin–Minggu) lengkap dengan jadwal efektif hasil `resolveForMembersInRange()`, indikator sumber (`override`/`holiday`/`member_schedule`/`unit_schedule`/`policy_fallback`), serta daftar template jadwal & shift tersedia.
        - `assignMemberWeeklySchedule()` (tutup otomatis jadwal terbuka sebelumnya di `DB::transaction`).
        - `upsertDateOverride()` & `deleteDateOverride()` (cek scoping unit ketat untuk `verifier`).
        - `bulkAssign()` (tetapkan template mingguan atau roster tanggal untuk banyak `member_id` sekaligus dalam 1 transaksi + audit log).
        - `copyPreviousWeek()` (salin `att_schedule_overrides` dari `weekStart - 7 hari` ke `weekStart` untuk pegawai dalam cakupan, opsi `overwrite_existing`).
        - `exportWeeklyCsv()` & `importWeeklyCsv()` (validasi baris ketat, deteksi pegawai di luar cakupan `verifier`, laporkan ringkasan `imported`/`skipped`/`errors` tanpa meninggalkan transaksi parsial).
    - FormRequests + Thin Controller `RosterController` + route datar di `routes/tenant/schedule.php` (`permission:schedules.view` dan `permission:schedules.assign`).
    - Feature test lengkap: matriks mingguan, scoping `verifier` (`403` ke unit luar), bulk assign, copy previous week, dan export/import CSV valid + baris error.
    - **Verifikasi:** Backend (Pest parallel, PHPStan level 7, Pint). *(Frontend dibangun di langkah 28.2).*

- [ ] **Langkah 28.2 `[Full-Stack]`: UI Matriks Roster Mingguan (`/schedules/roster`)**
    - Halaman `resources/js/pages/tenant/schedules/roster/index.tsx`:
        - Navigasi minggu (`< Minggu Sebelumnya`, pemilih tanggal/minggu, `Minggu Ini`, `Minggu Berikutnya >`), filter `unit_id` dan pencarian pegawai.
        - Toolbar aksi: **Bulk Assign**, **Salin Minggu Lalu** (dialog konfirmasi + opsi timpa), **Impor CSV** (dialog upload + pratinjau error per baris + tombol unduh template CSV), dan **Ekspor CSV**.
        - Matriks `karyawan x 7 hari` (desktop: `table` dengan sticky kolom nama pegawai + penanda warna halus sumber jadwal `Override`, `Libur`, `Individu`, `Unit`, `Default`; mobile: tampilan kartu per pegawai dengan 7 badge hari yang bisa diklik).
        - Klik sel hari membuka dialog **Atur Roster Tanggal** (`working`, `off`, `shift`, jam masuk/pulang, istirahat, `crosses_midnight`, alasan, tombol **Reset ke Jadwal Bawaan**).
        - Aksi **Atur Jadwal Mingguan** per pegawai membuka dialog penetapan `att_member_schedules` (pilih template atau custom 7 hari + `effective_from`).
    - Regenerasi Wayfinder + build produksi.
    - **Verifikasi:** Full-Stack (Pest parallel, PHPStan level 7, Pint, `types:check`, targeted `vp check`, `npm run build`).

- [ ] **Langkah 28.3 `[Full-Stack]`: Halaman Jadwal Saya (`/my-schedule`) & Widget Info Check-In**
    - Thin Controller `MyScheduleController` + route `GET /my-schedule` (`tenant.schedules.mine`, `permission:my_schedule.view`) menampilkan jadwal mingguan pribadi 1 minggu (dapat geser minggu lalu/depan) secara *read-only* lengkap dengan badge libur/override/shift dan ringkasan jam kerja mingguan.
    - Halaman `resources/js/pages/tenant/schedules/mine.tsx` (responsif mobile-first, `tabular-nums`, empty state bila akun belum terhubung ke `org_members`, tautan ke *Catat Kehadiran*).
    - Tampilkan ringkasan jadwal hari ini (`today_schedule`) secara ringkas pada halaman `resources/js/pages/tenant/attendance/check-in.tsx` (termasuk status hari libur / libur mingguan / kode shift / jam masuk-pulang hari ini).
    - **Verifikasi:** Full-Stack (Pest parallel, PHPStan level 7, Pint, `types:check`, targeted `vp check`, `npm run build`).

---

## 7. Kriteria Penerimaan Akhir (Acceptance Criteria)

1. Tenant yang **belum** membuat template jadwal/roster/hari libur tetap berjalan identik seperti sebelumnya (`policy_fallback` 100% *backward compatible*).
2. Karyawan dengan jadwal Jumat pulang lebih cepat (`15:00`) tidak dihitung pulang cepat saat check-out pukul `15:05`, sedangkan di hari Senin (`16:30`) tetap dihitung pulang cepat bila check-out `15:05`.
3. Pegawai yang dijadwalkan **libur** (`off`) pada hari kerja biasa atau pada **hari libur nasional (`att_holidays`)** tidak ditandai `absent` oleh `attendance:mark-absent` dan tidak muncul pada daftar *Belum Hadir Hari Ini* di `/dashboard`.
4. Pegawai yang memiliki **roster override `working`/`shift`** bertepatan dengan hari libur nasional tetap dianggap wajib hadir sesuai jam/shift override tersebut.
5. `verifier` hanya dapat melihat dan mengubah jadwal/roster pegawai di unit dipimpin/sendiri, turunan aktif, dan unit delegasi aktif; upaya manipulasi pegawai unit lain wajib ditolak `403`.
6. Perubahan jadwal individu dengan `effective_from` baru di masa depan/hari ini otomatis menutup `effective_to` jadwal sebelumnya tanpa mengubah evaluasi tanggal lampau.
7. `php artisan test --parallel --processes=4`, `./vendor/bin/phpstan analyse --level=7` (targeted), `./vendor/bin/pint --test` (targeted), `npm run types:check`, targeted `npx vp check`, dan `npm run build` seluruhnya lulus tanpa error.
