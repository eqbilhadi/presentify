# Changelog

Semua perubahan penting pada proyek Presentify dicatat di sini.

---

## [Unreleased] - Fase 6: Jadwal Presensi Mingguan Dinamis, Roster Shift & Kalender Hari Libur

### 2026-12-30

#### Diubah - Perapian Layout Header Multi-Tombol & Filter Lintas Halaman

**Verifikasi (`[Frontend Only]`):** `npm run types:check` -> **0 error**; `npx vp check` (11 berkas TSX) -> **0 warning/error**; `npm run build` -> **2792 modules transformed** (`built in 3m 49s`).

- **`DashboardHeader` (`resources/js/components/dashboard/dashboard-header.tsx`):** Memisahkan header seluruh 10 halaman dashboard (Central & Tenant) menjadi dua baris rapi: baris judul + deskripsi + utilitas (`Refresh Data`, `Tanya AI`) di kanan atas (`shrink-0 flex-nowrap`), serta baris kontrol periode & tautan aksi tersendiri di bawahnya agar tombol tidak lagi pecah menjadi 2 baris menggantung.
- **Matriks Roster Mingguan (`resources/js/pages/tenant/schedules/roster/index.tsx`):** Mengelompokkan aksi CSV (*Impor Roster CSV*, *Ekspor CSV Minggu Ini*, *Unduh Template CSV*) ke dalam `DropdownMenu` **Impor / Ekspor** sehingga header tetap sejajar 1 baris (`Bulk Assign`, `Salin Minggu Lalu`, `Impor / Ekspor`), menambahkan `border-b pb-5` + `min-w-0 flex-1`, serta memperbaiki `SelectTrigger` filter unit (`w-full min-w-0` + `shrink-0` pada tombol *Terapkan*) agar tidak lagi menumpuk dengan tombol.
- **Laporan Kehadiran (`resources/js/pages/tenant/attendance/reports/index.tsx`):** Mengelompokkan *Ekspor PDF* dan *Ekspor CSV* ke dalam `DropdownMenu` **Ekspor** dengan `<header>` ber-`border-b` dan tombol 1 baris rata kanan.
- **Konsistensi Header Multi-Tombol Lainnya (`templates/index.tsx`, `holidays/index.tsx`, `mine.tsx`, `units/index.tsx`, `queue-monitor/index.tsx`, `custom-fields.tsx`, `kiosk/index.tsx`, `menu/index.tsx`):** Menyeragamkan `min-w-0 flex-1` pada blok judul, `shrink-0 lg:flex-nowrap lg:justify-end` pada grup tombol aksi, `whitespace-nowrap`, serta tipografi `text-2xl` dan `border-b pb-5`.

#### Ditambah - Seeder Template Jadwal Mingguan, Roster & Kalender Hari Libur (`TenantHolidaySeeder` & `TenantScheduleSeeder`)

**Verifikasi (`[Backend Only]`):** `php artisan test --parallel --processes=4` -> **311 passed (4618 assertions)** (`116.08 detik`); `./vendor/bin/phpstan analyse --level=7` (3 berkas Seeder) -> **0 error**; `./vendor/bin/pint --test` (4 berkas PHP) -> **passed**.

- **Seeder Kalender Hari Libur (`database/seeders/TenantHolidaySeeder.php`):**
    - Idempoten penuh (pengecekan `whereDate` + `unit_id` agar aman dijalankan berulang), mendukung pemanggilan di dalam konteks tenant maupun standalone (`php artisan db:seed --class=TenantHolidaySeeder`).
    - Menyediakan kalender hari libur nasional Indonesia (5 tanggal tetap `is_recurring = true` + hari besar keagamaan & cuti bersama tahun berjalan) serta libur khusus instansi/unit sesuai profil tenant (`disdukcapil` / `sman1contoh`).
- **Seeder Jadwal Mingguan & Contoh Roster (`database/seeders/TenantScheduleSeeder.php`):**
    - Idempoten penuh (`updateOrCreate` berdasarkan `code`), menautkan otomatis ke `org_units` dan `att_policies` yang sesuai (`WS-ASN-5D` Jumat pendek default global, `WS-PIAK-SHIFT` 6 hari, `WS-DAFDUK-FLEXI` untuk instansi; `WS-GURU-6D` & `WS-TU-SHIFT` untuk sekolah).
    - Menambahkan contoh penugasan `att_member_schedules` awal (hingga 3 pegawai aktif pertama) dan 1 contoh `att_schedule_overrides` piket Sabtu minggu berjalan agar halaman `/schedules/roster` & `/my-schedule` langsung siap diuji.
- **Integrasi & Pengujian (`database/seeders/CentralDatabaseSeeder.php`, `tests/Feature/Schedule/ScheduleSeederTest.php`):**
    - Dihubungkan ke `CentralDatabaseSeeder::seedSampleOrganizationAndPolicies()` dan diuji idempotensinya pada `ScheduleSeederTest` (1 test, 14 assertions).

#### Ditambah - Langkah 28.3: Halaman Jadwal Saya (`/my-schedule`) & Widget Info Check-In (Selesai Milestone 28 & Fase 6)

**Verifikasi (`[Full-Stack]`):** `php artisan test --parallel --processes=4` -> **310 passed (4604 assertions)** (`119.18 detik`); `./vendor/bin/phpstan analyse --level=7` (`RosterManagementService.php`, `MyScheduleController.php`) -> **0 error**; `./vendor/bin/pint --test` (4 berkas PHP Langkah 28.3) -> **passed**; `npm run types:check` -> **0 error**; `npx vp check` (3 berkas TS/TSX Langkah 28.3) -> **0 warning/error**; `npm run build` -> **2792 modules transformed** (`built in 3m 49s`, Wayfinder + form variants).

- **Backend Jadwal Pribadi (`RosterManagementService::getPersonalWeeklySchedule()`, `MyScheduleController.php`, `routes/tenant/schedule.php`):**
    - Menambahkan endpoint `GET /my-schedule` (`tenant.schedules.mine`, dilindungi `permission:my_schedule.view`) yang me-resolve jadwal 7 hari pribadi (Senin sampai Minggu) secara bebas N+1 lengkap dengan navigasi minggu, informasi jadwal mingguan aktif, dan ringkasan jam kerja mingguan (`working_days_count`, `off_days_count`, `holiday_days_count`, `override_days_count`, `total_required_minutes`).
    - Mengembalikan state kosong yang aman (`member: null`) apabila akun login belum terhubung ke baris `org_members`.
- **Frontend Jadwal Saya & Widget Check-In (`resources/js/types/schedule.ts`, `resources/js/pages/tenant/schedules/mine.tsx`, `resources/js/pages/tenant/attendance/check-in.tsx`):**
    - Membangun halaman *read-only* mobile-first `/my-schedule` dengan navigasi minggu (`Minggu Lalu`, pemilih tanggal, `Minggu Ini`, `Minggu Depan`), 4 kartu ringkasan jam kerja mingguan `tabular-nums`, daftar kartu 7 hari lengkap dengan penanda `Hari Ini`, badge sumber jadwal (`Roster Khusus`, `Hari Libur`, `Jadwal Individu`, `Jadwal Unit`, `Default Instansi`, `Kebijakan Presensi`), empty state profil belum terhubung, serta CTA *Catat Kehadiran* via Wayfinder.
    - Menambahkan strip ringkasan **Jadwal Hari Ini (`todaySchedule`)** pada halaman `check-in.tsx` yang menampilkan status hari libur / libur mingguan / kode shift / jam masuk-pulang & istirahat hari ini beserta tautan *Lihat Jadwal Mingguan* ke `/my-schedule`.
- **Feature Tests (`tests/Feature/Schedule/MyScheduleTest.php`):** 1 test komprehensif (66 assertions) memverifikasi resolusi 7 hari pribadi (hari libur, Jumat pendek, roster override shift malam lintas tengah malam, total menit kerja mingguan), empty state akun tanpa `org_members`, penolakan `403` untuk peran `kiosk`, serta keberadaan prop `todaySchedule` di `/attendance/check-in`.

#### Ditambah - Penyempurnaan Langkah 28.2: Pembatalan Jadwal Mingguan Pegawai & Reset Massal Roster Tanggal

**Verifikasi (`[Full-Stack]`):** `php artisan test --parallel --processes=4` -> **309 passed (4537 assertions)** (`113.00 detik`); `./vendor/bin/phpstan analyse --level=7` (3 berkas PHP) -> **0 error**; `./vendor/bin/pint --test` (5 berkas PHP) -> **passed**; `npm run types:check` -> **0 error**; `npx vp check` (2 berkas TSX dialog) -> **0 warning/error**; `npm run build` -> **2790 modules transformed** (`built in 3m 49s`, Wayfinder + form variants).

- **Pembatalan Penetapan Jadwal Mingguan Pegawai (`RosterManagementService::deleteMemberWeeklySchedule()`, `RosterController::destroyMemberSchedule()`, `DELETE /schedules/roster/member-schedule/{memberSchedule}`):**
    - Menghapus penugasan `att_member_schedules` secara transaksional dengan validasi scoping ketat (`403` bagi `verifier` ke unit luar), audit trail `member_schedule_deleted`, serta pemulihan otomatis `effective_to = null` pada jadwal sebelumnya yang sempat ditutup pada `effective_from - 1 hari`.
    - Menambahkan ringkasan penetapan aktif saat ini dan tombol **Batalkan Jadwal Mingguan** pada dialog `member-weekly-schedule-dialog.tsx` (via Wayfinder).
- **Reset / Pembatalan Massal Roster Tanggal (`mode = 'clear_override'` pada `BulkAssignScheduleRequest`, `RosterManagementService::bulkAssign()`, `roster-toolbar-dialogs.tsx`):**
    - Menambahkan opsi **Batalkan / Reset Roster Rentang Tanggal** di dialog *Bulk Assign* untuk menghapus `att_schedule_overrides` banyak pegawai sekaligus pada rentang tanggal terpilih (maks. 31 hari) secara atomik dengan pra-validasi scoping unit dan audit trail `schedule_bulk_cleared`.
- **Feature Tests (`tests/Feature/Schedule/RosterManagementTest.php`):** Menambahkan pengujian pembatalan jadwal mingguan pegawai (termasuk pemulihan `effective_to` jadwal sebelumnya & blokir `403` untuk unit luar) serta `clear_override` atomik (`403` tanpa hapus bila ada pegawai di luar cakupan, dan hapus bersih hanya dalam rentang target).

#### Ditambah - Langkah 28.2: UI Matriks Roster Mingguan (`/schedules/roster`, PRD F6.2)

**Verifikasi (`[Full-Stack]`):** `php artisan test --parallel --processes=4` -> **309 passed (4522 assertions)** (`157.89 detik`, verifikasi eksistensi komponen Inertia `tenant/schedules/roster/index` aktif); `./vendor/bin/pint --test` (`RosterManagementTest.php`) -> **passed**; `npm run types:check` -> **0 error**; `npx vp check` (5 berkas TS/TSX Langkah 28.2) -> **0 warning/error**; `npm run build` -> **2790 modules transformed** (`built in 4m 41s`, Wayfinder + form variants).

- **Tipe & Komponen Dialog Roster (`resources/js/types/schedule.ts`, `resources/js/components/schedule/`):**
    - Menambahkan tipe TypeScript ketat untuk matriks mingguan, sumber jadwal, opsi template/shift, dan hasil impor CSV (`RosterImportResult`).
    - `roster-override-dialog.tsx`: dialog *Atur Roster Tanggal* (`working`, `shift`, `off`, jam masuk/pulang, istirahat, `crosses_midnight`, alasan, peringatan penimpaan hari libur, serta tombol *Reset ke Jadwal Bawaan*).
    - `member-weekly-schedule-dialog.tsx`: dialog *Atur Jadwal Mingguan* per pegawai (pilih template jadwal atau editor kustom 7 hari + `effective_from`/`effective_to`).
    - `roster-toolbar-dialogs.tsx`: dialog *Bulk Assign* (`weekly_template` / `date_override` dengan pemilih banyak pegawai), *Salin Minggu Lalu* (konfirmasi + opsi `overwrite_existing`), serta *Impor CSV* (unduh template CSV + pratinjau tabel error per baris dari flash `rosterImportResult`).
- **Halaman Matriks Roster Mingguan (`resources/js/pages/tenant/schedules/roster/index.tsx`):**
    - Navigasi minggu (`Minggu Sebelumnya`, pemilih tanggal, `Minggu Ini`, `Minggu Berikutnya`), filter `unit_id` sesuai cakupan & pencarian pegawai, toolbar aksi (*Bulk Assign*, *Salin Minggu Lalu*, *Impor CSV*, *Ekspor CSV*), 4 metrik ringkasan mingguan nyata, dan legenda sumber jadwal (`Override`, `Libur`, `Individu`, `Unit`, `Default`).
    - Tampilan desktop tabel dengan kolom nama pegawai *sticky*, penanda warna halus sumber jadwal, dan tombol sel interaktif; tampilan mobile berupa kartu pegawai dengan 7 tombol hari `min-h-11`, seluruhnya terhubung ke route Wayfinder.

#### Ditambah - Langkah 28.1: Backend `RosterManagementService`, Bulk Assign, Copy Previous Week & CSV (PRD F6.2)

**Verifikasi (`[Backend Only]`):** `php artisan test --parallel --processes=4` -> **309 passed (4522 assertions)** (`164.55 detik`); `./vendor/bin/phpstan analyse --level=7` (7 berkas PHP Langkah 28.1) -> **0 error**; `./vendor/bin/pint --test` (9 berkas PHP Langkah 28.1) -> **passed**.

- **Service Roster & Penjadwalan Massal (`app/Services/Schedule/RosterManagementService.php`):**
    - `getWeeklyMatrixData()`: menyusun matriks pegawai aktif dalam cakupan `ScheduleScopeService` x 7 hari (Senin sampai Minggu) secara bebas N+1 via `ScheduleResolverService::resolveForMembersInRange()`, lengkap dengan metadata sumber jadwal (`override`/`holiday`/`member_schedule`/`unit_schedule`/`default_schedule`/`policy_fallback`), ringkasan mingguan, penugasan mingguan aktif pegawai, serta daftar template & shift tersedia.
    - `assignMemberWeeklySchedule()`: menetapkan template mingguan atau jadwal kustom 7 hari dan menutup otomatis jadwal terbuka sebelumnya (`effective_to = effective_from - 1 hari`) secara transaksional tanpa merusak evaluasi historis.
    - `upsertDateOverride()` & `deleteDateOverride()`: memperbarui/mereset roster harian per tanggal dengan pemeriksaan scoping unit ketat (`AuthorizationException` / `403`) dan pencarian tanggal aman lintas SQLite/MySQL via `whereDate()`.
    - `bulkAssign()`: menetapkan template mingguan atau roster rentang tanggal ke banyak pegawai sekaligus dalam satu transaksi atomik (pra-validasi scoping seluruh pegawai terlebih dahulu sehingga nol baris tersimpan jika ada satu pegawai di luar cakupan `verifier`).
    - `copyPreviousWeek()`: menyalin `att_schedule_overrides` dari minggu sebelumnya (`weekStart - 7 hari`) ke minggu target dengan opsi `overwrite_existing` dan penjagaan scoping unit.
    - `exportWeeklyCsv()` & `importWeeklyCsv()`: ekspor CSV UTF-8 (termasuk `?template=1` untuk contoh template impor) dan impor CSV dua fase atomik dengan validasi baris ketat, deteksi pegawai di luar cakupan `verifier`, serta rollback penuh (nol baris tersimpan) apabila ada satu pun baris bermasalah.
- **FormRequests, Thin Controller & Route (`app/Http/Requests/Tenant/Schedule/`, `RosterController.php`, `routes/tenant/schedule.php`):**
    - Menambahkan 5 FormRequest khusus (`AssignMemberScheduleRequest`, `UpsertScheduleOverrideRequest`, `BulkAssignScheduleRequest`, `CopyPreviousWeekRequest`, `ImportRosterCsvRequest`), `RosterController`, dan 8 endpoint datar `/schedules/roster*` dengan proteksi `permission:schedules.view` dan `permission:schedules.assign`.
- **Feature Tests (`tests/Feature/Schedule/RosterManagementTest.php`):** 2 test (78 assertions) memverifikasi matriks mingguan, scoping `verifier` (`403` ke unit luar), penutupan otomatis `effective_to`, upsert/hapus override, bulk assign atomik, salin minggu lalu (`overwrite_existing = false/true`), ekspor CSV tersaring cakupan, serta impor CSV valid dan pembatalan atomik saat ditemukan error/out-of-scope.

### 2026-12-29

#### Ditambah - Langkah 27.2: CRUD Kalender Hari Libur (`/holidays`, Selesai Milestone 27)

**Verifikasi (`[Full-Stack]`):** `php artisan test --parallel --processes=4` -> **307 passed (4436 assertions)** (`121.60 detik`); `./vendor/bin/phpstan analyse --level=7` (4 berkas PHP Langkah 27.2) -> **0 error**; `./vendor/bin/pint --test` (6 berkas PHP Langkah 27.2) -> **passed**; `npm run types:check` -> **0 error**; `npx vp check` (2 berkas TS/TSX Langkah 27.2) -> **0 warning/error**; `npm run build` -> **2783 modules transformed** (`built in 3m 31s`, Wayfinder + form variants).

- **Backend Service, Validasi & Route (`app/Services/Schedule/HolidayService.php`, `StoreHolidayRequest.php`, `UpdateHolidayRequest.php`, `HolidayController.php`, `routes/tenant/schedule.php`):**
    - Mengimplementasikan CRUD penuh kalender hari libur dengan filter tahun (menampilkan tanggal eksak tahun terpilih serta hari libur berulang tahunan `is_recurring` dengan proyeksi `effective_date` dan validasi tahun kabisat), filter jenis (`national`/`joint_leave`/`company`), filter cakupan (`global`/per unit), dan pencarian teks.
    - Menegakkan deteksi duplikat eksplisit pada kombinasi `(holiday_date, unit_id)` termasuk cakupan `unit_id IS NULL` (global instansi) sekaligus tetap mengizinkan tanggal yang sama untuk unit kerja spesifik, lengkap dengan audit trail `AuditTrailService`.
    - Menambahkan route datar `/holidays` pada `routes/tenant/schedule.php` berizin eksplisit `permission:holidays.view|create|update|delete`.
- **Frontend UI & Tipe (`resources/js/types/schedule.ts`, `resources/js/pages/tenant/schedules/holidays/index.tsx`):**
    - Halaman daftar kronologis hari libur dengan 4 ringkasan metrik nyata per tahun, filter tahun/jenis/unit/pencarian, tabel desktop + daftar kartu mobile, dialog tambah/ubah dengan checkbox *Berulang setiap tahun* (`is_recurring`) dan pilihan cakupan unit, dialog konfirmasi hapus, empty/loading/error states lengkap, serta seluruh tautan/aksi via Wayfinder.
- **Feature Tests (`tests/Feature/Schedule/HolidayCrudTest.php`):** 2 test (71 assertions) memverifikasi CRUD admin, filter tahun & proyeksi `is_recurring`, deteksi duplikat global vs izin tanggal sama di unit spesifik, update/delete, serta penolakan `403` bagi `verifier` dan `member`.

#### Ditambah - Langkah 27.1: CRUD Template Jadwal Mingguan (`/schedules/templates`, PRD F6.1)

**Verifikasi (`[Full-Stack]`):** `php artisan test --parallel --processes=4` -> **305 passed (4361 assertions)** (`225.06 detik`); `./vendor/bin/phpstan analyse --level=7` (5 berkas PHP Langkah 27.1) -> **0 error**; `./vendor/bin/pint --test` (7 berkas PHP Langkah 27.1) -> **passed**; `npm run types:check` -> **0 error**; `npx vp check` (3 berkas TS/TSX Langkah 27.1) -> **0 warning/error**; `npm run build` -> **2781 modules transformed** (`built in 3m 26s`, Wayfinder + form variants).

- **Backend Service, Validasi & Route (`app/Services/Schedule/WorkScheduleService.php`, `StoreWorkScheduleRequest.php`, `UpdateWorkScheduleRequest.php`, `WorkScheduleController.php`, `routes/tenant/schedule.php`):**
    - Mengimplementasikan CRUD penuh, filter pencarian/status/unit, toggle aktif/nonaktif, normalisasi 7 hari (`1`..`7`), proteksi nonaktifkan/hapus template `is_default`, proteksi hapus template yang masih dipakai `att_member_schedules`, serta pencatatan audit trail via `AuditTrailService` (menambahkan label entitas jadwal/libur di `AuditTrailService::ENTITY_LABELS`).
    - Validasi ketat `weekly_days_json` untuk setiap hari Senin sampai Minggu (`fixed`, `shift`, `flexi`, `off`), kewajiban minimal 1 hari kerja, larangan `is_default` pada template unit, serta konsistensi jam dan `shift_code`.
    - Route datar `routes/tenant/schedule.php` dilindungi middleware Spatie eksplisit (`permission:schedule_templates.view|create|update|delete`).
- **Frontend UI & Tipe (`resources/js/types/schedule.ts`, `resources/js/pages/tenant/schedules/templates/index.tsx`):**
    - Halaman daftar template dengan 4 ringkasan metrik nyata, filter pencarian/status/unit, pratinjau strip 7 hari (`Sen`..`Min`) `tabular-nums`, aksi edit/toggle/hapus berbasis `usePermission()`, dan dialog konfirmasi hapus.
    - Dialog tambah/ubah dengan editor visual 7 hari (Senin sampai Minggu), tombol cepat *Salin Senin ke Sel-Jum*, preset *5 Hari (Jumat Pendek)* dan *6 Hari Kerja*, pilihan mode `Jam Tetap`/`Shift`/`Flexi-Time`/`Libur`, pilihan kode shift otomatis dari kebijakan pendamping, `crosses_midnight`, toleransi telat harian, serta state kosong/loading/validasi inline penuh memakai Wayfinder.
- **Feature Tests (`tests/Feature/Schedule/WorkScheduleCrudTest.php`):** 2 test (52 assertions) memverifikasi CRUD admin, proteksi toggle/hapus default dan template terpakai, validasi ketat `weekly_days_json`, dan penolakan `403` bagi `verifier` serta `member`.

#### Ditambah - Langkah 26.4: Integrasi `ScheduleResolverService` ke `AttendanceAbsenceService`, `MarkAbsentAttendanceCommand` & `DailyAttendanceDashboardService` (Selesai Milestone 26)

**Verifikasi:** `php artisan test --parallel --processes=4` -> **303 passed (4304 assertions)** (`125.56 detik`); `./vendor/bin/phpstan analyse --level=7` (`AttendanceAbsenceService.php`, `MarkAbsentAttendanceCommand.php`, `DailyAttendanceDashboardService.php`) -> **0 error**; `./vendor/bin/pint --test` (4 berkas PHP Langkah 26.4) -> **passed**; `npm run types:check` -> **0 error**; `npx vp check resources/js/pages/dashboard.tsx` -> **0 warning/error**; `npm run build` -> **2779 modules transformed** (`built in 3m 32s`).

- **Penandaan Alpa Berbasis Jadwal Per Pegawai (`app/Services/Attendance/AttendanceAbsenceService.php`, `app/Console/Commands/Attendance/MarkAbsentAttendanceCommand.php`):**
    - Mengganti pengecekan kaku `isWeekend()` dengan resolusi batch bebas N+1 via `ScheduleResolverService::resolveForMembersInRange()`.
    - Pegawai pada hari libur (`isHoliday === true`) atau libur jadwal mingguan/roster `off` (`isWorkingDay === false`) dilewati tanpa ditandai `absent` (dilaporkan pada `holiday_skipped` dan `off_skipped`), sementara pegawai terjadwal masuk pada Sabtu/Minggu atau memiliki roster override `working`/`shift` pada hari libur tetap diproses serta menyimpan `work_pattern`, `shift_code`, dan `integrity_flags.auto_absent.schedule_source`.
    - Mempertahankan opsi CLI `--include-weekends` demi kompatibilitas mundur skrip terjadwal.
- **Dashboard Kehadiran Harian (`app/Services/Tenant/Dashboard/DailyAttendanceDashboardService.php`, `resources/js/pages/dashboard.tsx`):**
    - Mengintegrasikan `ScheduleResolverService` ke agregasi `SCOPE_ALL`/`SCOPE_UNIT` (batch) dan `SCOPE_SELF` (pribadi).
    - Pegawai yang sedang libur nasional (`isHoliday`) atau libur jadwal (`!isWorkingDay`) tidak dimasukkan ke daftar `not_checked_in` maupun penyebut `attendance_rate`, serta memisahkan metrik `holiday_count` dan `scheduled_off_count` (termasuk tampilan penyebut *Hadir* dan sub-keterangan KPI di `dashboard.tsx`).
    - Pada mode pribadi (`SCOPE_SELF`), hari libur nasional dan hari libur jadwal ditampilkan sebagai `holiday` / `scheduled_off` dengan `not_checked_in_count = 0`.
- **Feature Tests (`tests/Feature/Schedule/ScheduleAbsenceAndDashboardIntegrationTest.php`):** 2 test (96 assertions) memverifikasi kombinasi jadwal 5 hari vs 6 hari, roster override `working`/`off`/`shift` pada Sabtu dan hari libur nasional pada `attendance:mark-absent`, serta akurasi metrik `holiday_count`, `scheduled_off_count`, `not_checked_in`, dan `SCOPE_SELF` pada `/dashboard`.

#### Ditambah - Langkah 26.3: Integrasi `ScheduleResolverService` ke `PolicyEvaluatorService` & `AttendanceCheckInService`

**Verifikasi (`[Backend Only]`):** `php artisan test --parallel --processes=4` -> **301 passed (4208 assertions)** (`111.18 detik`); `./vendor/bin/phpstan analyse --level=7` (`PolicyEvaluatorService.php`, `AttendanceCheckInService.php`, `CheckInController.php`) -> **0 error**; `./vendor/bin/pint --test` (4 berkas PHP Langkah 26.3) -> **passed**.

- **Evaluasi Kebijakan Berbasis Jadwal Harian (`app/Services/Attendance/PolicyEvaluatorService.php`):**
    - Menambahkan parameter opsional `?ResolvedDaySchedule $resolvedSchedule = null` pada `isWorkingDay()` dan `evaluate()` (tetap 100% *backward compatible* bila bernilai `null` atau `source === 'policy_fallback'`).
    - Menangani evaluasi per mode harian: `off`/hari libur (`is_working_day = false`), `fixed` (mengikuti jam masuk/pulang/istirahat/toleransi hari tersebut, mis. Jumat pulang 15:00), `shift` (mendukung jam kustom maupun referensi `shift_code` serta shift lintas tengah malam `crosses_midnight`), dan `flexi` (mengikuti jendela check-in & `required_daily_minutes` hari tersebut).
- **Integrasi Check-In, Check-Out & Workspace (`app/Services/Attendance/AttendanceCheckInService.php`, `app/Http/Controllers/Tenant/Attendance/CheckInController.php`):**
    - Menginjeksi `ScheduleResolverService` ke `AttendanceCheckInService` untuk me-resolve jadwal efektif harian saat `checkIn()`, `checkOut()` (berdasarkan tanggal `check_in_at` agar akurat pada shift lintas tengah malam), dan `getWorkspaceData()`.
    - Menyimpan `work_pattern`, `shift_code` efektif, serta `integrity_flags.schedule_source` (`override`, `holiday`, `member_schedule`, `unit_schedule`, `default_schedule`, `policy_fallback`) pada record presensi.
    - Mengirim payload `todaySchedule` dari `CheckInController` ke halaman check-in tanpa mematahkan kontrak props sebelumnya.
- **Feature Tests (`tests/Feature/Schedule/ScheduleCheckInIntegrationTest.php`):** 2 test (19 assertions) memverifikasi perbedaan check-out Jumat pendek (15:00) vs Senin reguler (16:30), payload `today_schedule`, roster override shift malam lintas tengah malam (`21:00–07:00`), serta kompatibilitas mundur `policy_fallback`.

#### Ditambah - Langkah 25.2: `ScheduleScopeService` & `ScheduleResolverService` Single + Batch (Selesai Milestone 25)

**Verifikasi (`[Backend Only]`):** `php artisan test --parallel --processes=4` -> **299 passed (4189 assertions)** (`112.11 detik`); `./vendor/bin/phpstan analyse --level=7` (`WorkSchedule.php`, `MemberSchedule.php`, `ScheduleScopeService.php`, `ScheduleResolverService.php`) -> **0 error**; `./vendor/bin/pint --test` (5 berkas PHP Langkah 25.2) -> **passed**.

- **Scoping Manajemen Jadwal (`app/Services/Schedule/ScheduleScopeService.php`):**
    - Menentukan cakupan `all` (`superadmin_saas`, `admin_tenant`, atau `leave.approve_all_units`), `unit` (`verifier` berizin `schedules.view` meliputi unit dipimpin/sendiri + turunan aktif + unit delegasi aktif via `DelegationService` & `UnitHierarchyService`), dan `none`.
    - Menyediakan `scopeManageableMembers()`, `canManageUnit()`, `canManageMember()`, serta `assertCanManageMember()` yang melempar `AuthorizationException` (`403`) bila `verifier` mengakses pegawai di luar unit cakupannya.
- **Resolver Jadwal 5 Tingkat Prioritas (`app/Services/Schedule/ScheduleResolverService.php`):**
    - Mengimplementasikan `resolveForMemberOnDate()` dan metode batch bebas N+1 `resolveForMembersInRange()` (jumlah query tetap `<= 8` untuk seluruh kombinasi pegawai x rentang tanggal).
    - Menegakkan urutan prioritas eksak: `1. Roster Override Tanggal (att_schedule_overrides)` > `2. Kalender Hari Libur (att_holidays, mendukung is_recurring & spesifisitas hierarki unit)` > `3. Jadwal Mingguan Individu (att_member_schedules bermasa efektif)` > `4. Template Jadwal Unit terdekat / Default global (att_work_schedules)` > `5. Fallback att_policies`.
    - Mendukung resolusi otomatis definisi `shift_code` lintas tengah malam (`crosses_midnight`) dari `policy.rules_json.shifts`.
- **Feature Tests (`tests/Feature/Schedule/ScheduleResolverTest.php`):** 3 test (63 assertions) memverifikasi 5 tingkat prioritas, konflik hari libur vs roster kerja shift malam, libur berulang tahunan & per unit, pewarisan template induk unit, rentang `effective_from`/`effective_to`, jaminan bebas N+1 pada batch resolver, dan proteksi scoping `ScheduleScopeService`.

#### Ditambah - Langkah 25.1: Migrasi 4 Tabel Tenant, Eloquent Models, DTO & RBAC Jadwal (PRD F6.1 & F6.2)

**Verifikasi (`[Backend Only]`):** `php artisan test --parallel --processes=4` -> **296 passed (4126 assertions)** (`144.81 detik`); `./vendor/bin/phpstan analyse --level=7` (7 berkas Model, DTO & Seeder Langkah 25.1) -> **0 error**; `./vendor/bin/pint --test` (12 berkas PHP Langkah 25.1) -> **passed**.

- **4 Migrasi Database Tenant (`database/migrations/tenant/2026_12_29_000001..000004`):**
    - `att_holidays`: kalender hari libur nasional/cuti bersama/instansi dengan dukungan `is_recurring` dan cakupan opsional `unit_id`.
    - `att_work_schedules`: template jadwal mingguan reusable (`weekly_days_json`, `code` unik, `unit_id`, `policy_id`, `is_default`, `is_active`).
    - `att_member_schedules`: penugasan jadwal mingguan individu bermasa berlaku (`effective_from`, `effective_to`, `work_schedule_id`, `custom_weekly_days_json`).
    - `att_schedule_overrides`: roster harian per tanggal (`working`/`off`/`shift`, `shift_code`, `start_time`, `end_time`, `break_minutes`, `crosses_midnight`, unique `['member_id', 'schedule_date']`).
- **4 Model Eloquent & Value Object (`app/Models/Holiday.php`, `WorkSchedule.php`, `MemberSchedule.php`, `ScheduleOverride.php`, `app/Data/Schedule/ResolvedDaySchedule.php`):**
    - Seluruh model menggunakan trait `Auditable`, `protected $table`, typed casts, relasi penuh, dan tanpa `CentralConnection` agar otomatis terisolasi per database tenant.
    - `ResolvedDaySchedule` menyediakan struktur readonly terketik ketat beserta `toArray()` untuk kontrak resolver jadwal di Langkah 25.2+.
- **RBAC & Sidebar Menu Tenant (`database/seeders/TenantRolesAndPermissionsSeeder.php`, `database/seeders/TenantMenuSeeder.php`):**
    - Menambahkan 11 izin granular (`schedule_templates.*`, `holidays.*`, `schedules.view`, `schedules.assign`, `my_schedule.view`) sesuai matriks peran (`admin_tenant`/`superadmin_saas` penuh, `verifier` untuk `schedules.*` & `my_schedule.view`, `member` untuk `my_schedule.view`, `kiosk` tanpa akses).
    - Menambahkan grup menu collapsible **Jadwal & Hari Libur** dengan 4 child (*Jadwal Saya*, *Roster Mingguan*, *Template Jadwal*, *Kalender Hari Libur*) secara idempoten dengan invalidasi cache `MenuService`.
- **Feature Tests (`tests/Feature/Schedule/ScheduleFoundationTest.php`):** 2 test (81 assertions) memverifikasi keempat tabel & relasi, unique constraint `(member_id, schedule_date)`, serialisasi `ResolvedDaySchedule`, matriks 11 permission, visibilitas menu per peran, dan idempotensi seeding ulang.

---

## [Unreleased] - Fase 5: Modular Multi-Dashboard & Restrukturisasi Sidebar

### 2026-12-28

#### Ditambah - Langkah 24.1: Short-TTL Caching, Query Indexing & Polish Akhir (Selesai Milestone 24 & Fase 5)

**Verifikasi (`[Full-Stack]`):** `php artisan test --parallel --processes=4` -> **294 passed (4045 assertions)** (`132.25 detik`); `./vendor/bin/phpstan analyse --level=7` (13 berkas PHP Langkah 24.1) -> **0 error**; `./vendor/bin/pint --test` (17 berkas PHP Langkah 24.1) -> **passed**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `npx vp check` (berkas TSX Langkah 24.1) -> **0 warning/error**; `npm run build` (`vp build` + Wayfinder) -> **2779 modul (0 error)**.

- **Short-TTL Tenant-Aware Caching & Versioned Invalidation (`app/Services/Dashboard/DashboardCacheService.php`, `config/cache.php`):**
    - Membuat `DashboardCacheService` dengan cache key berisolasi konteks (`dashboard:{central|tenant:<id>}:{section}:v{version}:{hash}`), rentang TTL 60–300 detik (`TTL_SHORT=60`, `TTL_MEDIUM=120`, `TTL_ANALYTICS=180`, `TTL_MULTI_MONTH=300`), bypass eksplisit `forceRefresh` (`?refresh=1`), dan invalidasi berbasis versi lintas driver cache.
    - Menerapkan short-TTL caching pada 5 service agregasi berat beserta parameter `?refresh=1` di controller terkait: `AiAnalyticsDashboardService` (180 dtk), `SecurityAuditDashboardService` (180 dtk), `UnitAnalyticsDashboardService` (300 dtk), `IntegrityFraudDashboardService` (120 dtk), dan `KioskOfflineDashboardService` (120 dtk).
    - Menambahkan invalidasi otomatis saat mutasi pada `CentralAiQuotaManagementService::updateTenantQuota()` (`central.ai_analytics`) dan `FraudAssessmentController::review()` (`tenant.integrity_fraud`).
    - Menambatkan `connection` dan `lock_connection` store `database` di `config/cache.php` ke koneksi Central DB (`env('DB_CONNECTION', 'sqlite')`) agar tidak keliru menyasar database tenant.
- **Evaluasi & Migrasi Indeks Komposit (`database/migrations/2026_12_28_000001_add_dashboard_indexes_to_sys_ai_usage_logs_table.php`, `database/migrations/tenant/2026_12_28_000001_add_dashboard_indexes_to_att_attendances_table.php`):**
    - Central `sys_ai_usage_logs`: menambahkan indeks komposit `['created_at', 'status']` dan `['feature', 'created_at']` untuk tren 30 hari & log error lintas tenant (`sys_audit_trails` sudah memiliki `['tenant_id', 'created_at']` dan `['action', 'created_at']`).
    - Tenant `att_attendances`: menambahkan indeks komposit `['is_offline_sync', 'updated_at']` (log sinkronisasi offline 24 jam) dan `['unit_id', 'attendance_date', 'status']` (agregasi tren multi-bulan per unit).
- **Polish UI Manual Refresh Data, Responsivitas & Tema (`resources/js/components/dashboard/dashboard-header.tsx`, `resources/js/components/ui/chart.tsx`, 5 halaman dashboard ter-cache):**
    - Menstandarkan tombol manual **Refresh Data** (`refreshLabel = 'Refresh Data'`) di `DashboardHeader` dan menghubungkan `handleRefresh` pada 5 dashboard ter-cache (`ai-analytics.tsx`, `security-audit.tsx`, `integrity-fraud.tsx`, `kiosk-offline.tsx`, `unit-analytics.tsx`) agar mengirim `?refresh=1` guna menyegarkan cache secara eksplisit tanpa menumpuk riwayat browser (`replace: true`).
    - Menambahkan `min-w-0` pada `ChartContainer` guna mencegah overflow horizontal Recharts pada layar mobile sempit serta memverifikasi kompatibilitas variabel CSS `--chart-1..5` (light/dark mode) pada `use-tenant-theme.ts`.
- **Feature Tests (`tests/Feature/Dashboard/DashboardCachingAndIndexTest.php`):** 4 test (50 assertions) menguji isolasi cache key Central vs Tenant A vs Tenant B + invalidasi berversi, cache hit & bypass `?refresh=1` pada Central AI Analytics dan Tenant Unit Analytics, serta keberadaan 4 indeks komposit baru di `sys_ai_usage_logs` dan tenant `att_attendances`.

#### Ditambah - Langkah 23.4 & 23.5: Dashboard Kiosk & Sinkronisasi Offline (`/dashboard/kiosk-offline`) & Analitik Unit & Disiplin (`/dashboard/unit-analytics` - Selesai Milestone 23)

**Verifikasi (`[Full-Stack]`):** `php artisan test --parallel --processes=4` -> **290 passed (3995 assertions)** (`268.47 detik`); `./vendor/bin/phpstan analyse --level=7` (4 berkas service/controller Langkah 23.4 & 23.5) -> **0 error**; `./vendor/bin/pint --test` (7 berkas PHP Langkah 23.4 & 23.5) -> **passed**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `npx vp check` (`kiosk-offline.tsx`, `unit-analytics.tsx`) -> **0 warning/error**; `npm run build` (`vp build` + Wayfinder) -> **2779 modul (0 error)**.

- **Langkah 23.4 — Dashboard Kiosk & Sinkronisasi Offline (`app/Services/Tenant/Dashboard/KioskOfflineDashboardService.php`, `app/Http/Controllers/Tenant/Dashboard/KioskOfflineDashboardController.php`, `routes/tenant/dashboard.php`, `resources/js/pages/tenant/dashboards/kiosk-offline.tsx`, `tests/Feature/Tenant/TenantKioskOfflineDashboardTest.php`):**
    - `KioskOfflineDashboardService` mengagregasi `kiosk_devices`, `kiosk_pairing_codes`, pemecahan kanal presensi (`Mobile / Web Online` vs `Kiosk QR` vs `Offline Sync`), jumlah pindaian per perangkat anjungan (`integrity_flags.kiosk`), status heartbeat armada (ambang online 5 menit), serta log sinkronisasi offline 24 jam terakhir lengkap dengan rata-rata jeda sinkronisasi (menit) dan verifikasi signature HMAC.
    - Menambahkan rute `GET /dashboard/kiosk-offline` (`tenant.dashboard.kiosk-offline`) berproteksi `permission:dashboard.kiosk.view` beserta Wayfinder `kioskOffline`.
    - Halaman UI menampilkan `DashboardHeader` (rentang `7/14/30 Hari`, *Segarkan*, *"Tanya AI"*, tautan *Kelola Kiosk*), 4 `KpiCard`, **Check-In Method Pie Chart**, **Kiosk Activity Horizontal Bar Chart**, **Kiosk Fleet Status Table**, dan **Offline Sync Log Table (24 Jam Terakhir)** (desktop + mobile).
- **Langkah 23.5 — Dashboard Analitik Unit & Disiplin (`app/Services/Tenant/Dashboard/UnitAnalyticsDashboardService.php`, `app/Http/Controllers/Tenant/Dashboard/UnitAnalyticsDashboardController.php`, `routes/tenant/dashboard.php`, `resources/js/pages/tenant/dashboards/unit-analytics.tsx`, `tests/Feature/Tenant/TenantUnitAnalyticsDashboardTest.php`):**
    - `UnitAnalyticsDashboardService` mengagregasi tren kehadiran & ketepatan waktu multi-bulan (`3/6/12` bulan hingga `?month=YYYY-MM`), perbandingan disiplin antar unit (`org_units` dengan filter subtree `UnitHierarchyService` & scoping `verifier`), akumulasi jam lembur disetujui per unit (`att_overtime_requests`), dan ringkasan cakupan kebijakan `att_policies` (`fixed`/`shift`/`flexi`).
    - Menambahkan rute `GET /dashboard/unit-analytics` (`tenant.dashboard.unit-analytics`) berproteksi `permission:dashboard.unit-analytics.view` beserta Wayfinder `unitAnalytics`.
    - Halaman UI menampilkan `DashboardHeader` (pemilih bulan, rentang tren `3/6/12 Bulan`, filter hierarki unit, *Segarkan*, *"Tanya AI"*, serta tombol ekspor **CSV** & **PDF** terhubung ke `tenant.attendance.reports.export`), 4 `KpiCard`, **Attendance & Punctuality Multi-Line Chart**, **Discipline Comparison Grouped Bar Chart**, **Overtime Hours Horizontal Bar Chart**, ringkasan cakupan kebijakan, dan **Unit Performance Summary Table** dengan tombol ekspor CSV per unit (desktop + mobile).
- **Feature Tests:** `TenantKioskOfflineDashboardTest` (2 test) dan `TenantUnitAnalyticsDashboardTest` (2 test) memverifikasi total 126 assertions untuk isolasi domain, kontrol RBAC, pemecahan metode absen, armada kiosk, jeda sinkronisasi offline, hierarki subtree unit, scoping `verifier`, lembur disetujui vs pending, dan filter bulan.

#### Ditambah - Langkah 23.3: Dashboard Integritas & Fraud (`/dashboard/integrity-fraud` - PRD F5.3)

**Verifikasi (`[Full-Stack]`):** `php artisan test --parallel --processes=4` -> **286 passed (3867 assertions)** (`92.77 detik`); `./vendor/bin/phpstan analyse --level=7` (berkas Langkah 23.3: `IntegrityFraudDashboardService.php`, `IntegrityFraudDashboardController.php`, plus perbaikan timezone `ApprovalsDashboardService.php`) -> **0 error**; `./vendor/bin/pint --test` (5 berkas PHP) -> **passed**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `npx vp check resources/js/pages/tenant/dashboards/integrity-fraud.tsx` -> **0 warning/error**; `npm run build` (`vp build` + Wayfinder) -> **2777 modul (0 error)**.

- **OOP Service, Thin Controller & Route Tenant (`app/Services/Tenant/Dashboard/IntegrityFraudDashboardService.php`, `app/Http/Controllers/Tenant/Dashboard/IntegrityFraudDashboardController.php`, `routes/tenant/dashboard.php`):**
    - `IntegrityFraudDashboardService` mengagregasi `att_fraud_assessments` (distribusi skor risiko `low`/`medium`/`high`/`critical`, antrean pending, konfirmasi pelanggaran), `att_location_anomalies` (tren harian 7/14/30 hari lintas `outside_geofence`, `mock_location`, `impossible_travel`, `invalid_ip` & jumlah belum selesai), `org_member_devices` (jumlah reset/pencabutan perangkat pada periode terpilih), dan `log_audit_trails` (jumlah *manual override* presensi `event = attendance_override`).
    - Menyusun *Fraud Assessment Review Queue* (kompatibel penuh dengan `FraudAssessmentDialog`, terurut skor risiko tertinggi, mendukung filter `?risk_level` & `?review_status`) serta peringkat 10 *Top Repeat Offenders* berdasarkan bobot pelanggaran terkonfirmasi, skor tinggi/kritis, anomali lokasi, dan reset perangkat.
    - Menambahkan rute `GET /dashboard/integrity-fraud` (`tenant.dashboard.integrity-fraud`) berproteksi `permission:dashboard.fraud.view` di `routes/tenant/dashboard.php` beserta regenerasi Wayfinder (`integrityFraud`).
    - Menyelaraskan konversi rentang waktu query DB menggunakan `config('app.timezone')` pada `IntegrityFraudDashboardService` dan `ApprovalsDashboardService` agar akurat di seluruh konfigurasi zona waktu aplikasi.
- **UI Dashboard Integritas & Fraud (`resources/js/pages/tenant/dashboards/integrity-fraud.tsx`):**
    - Menampilkan `DashboardHeader` (selector `7/14/30 Hari`, *Segarkan*, *"Tanya AI"*, tautan Wayfinder *Laporan Presensi* & *Log Audit*), 4 `KpiCard` (`tabular-nums`), **Fraud Risk Donut Chart**, **Location Anomaly Trend Line Chart**, **Fraud Assessment Review Queue** (filter status & tingkat risiko, tombol **Tinjau Risiko** membuka `FraudAssessmentDialog` terhubung ke `POST /attendance/fraud-assessments/{assessment}/review`), dan **Top Repeat Offenders Table** (tabel desktop + kartu mobile).
- **Feature Tests (`tests/Feature/Tenant/TenantIntegrityFraudDashboardTest.php`):** 2 test (89 assertions) menguji isolasi domain (`404` di Central), proteksi akses khusus auditor/admin (`403` bagi `verifier`/`member`/`kiosk`, `200` bagi peran auditor berizin `dashboard.fraud.view` dan `admin_tenant`), akurasi agregasi skor risiko, tren anomali 30 hari, reset perangkat, manual override, repeat offenders, filter antrean, dan integrasi aksi review.

#### Ditambah - Langkah 23.2: Dashboard Persetujuan & Pengajuan (`/dashboard/approvals` - PRD F5.3)

**Verifikasi (`[Full-Stack]`):** `php artisan test --parallel --processes=4` -> **284 passed (3777 assertions)** (`122.79 detik`); `./vendor/bin/phpstan analyse --level=7` (berkas Langkah 23.2: `ApprovalsDashboardService.php`, `ApprovalsDashboardController.php`, `ApprovalInboxController.php`) -> **0 error**; `./vendor/bin/pint --test` (5 berkas PHP Langkah 23.2) -> **passed**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `npx vp check resources/js/pages/tenant/dashboards/approvals.tsx` -> **0 warning/error**; `npm run build` (`vp build` + Wayfinder) -> **2776 modul (0 error)**.

- **OOP Service, Thin Controller & Route Tenant 1-Level (`app/Services/Tenant/Dashboard/ApprovalsDashboardService.php`, `app/Http/Controllers/Tenant/Dashboard/ApprovalsDashboardController.php`, `routes/tenant/dashboard.php`, `app/Http/Controllers/Tenant/Workflow/ApprovalInboxController.php`):**
    - `ApprovalsDashboardService` mengagregasi `wf_approvals`, `att_leave_requests` (termasuk status OCR & deteksi `date_mismatch`), `att_overtime_requests`, `att_correction_requests`, dan `org_delegations` dengan filter `?range=7d|14d|30d`, `?request_type=all|leave|overtime|correction`, serta `?delegation_scope=all|mine`.
    - Menghormati cakupan peran (`all` untuk `admin_tenant`/`superadmin_saas`/`leave.approve_all_units`, `unit` untuk `verifier` sesuai unit dipimpin, unit sendiri + turunan, dan delegasi aktif), menghitung rata-rata *approval turnaround time* (SLA dalam jam) dan tren SLA harian, volume harian lintas 3 jenis pengajuan, antrean prioritas terlama menunggu (`waiting_hours` + flag `> 24 jam`), serta monitor delegasi aktif diurutkan dari waktu berakhir tercepat.
    - Menambahkan rute datar `GET /dashboard/approvals` (`tenant.dashboard.approvals`) berproteksi `permission:dashboard.approvals.view` di `routes/tenant/dashboard.php` serta regenerasi Wayfinder (`resources/js/routes/tenant/dashboard/index.ts`).
    - Memperbarui `ApprovalInboxController::decide()` agar mengarahkan kembali ke `tenant.dashboard.approvals` saat aksi cepat dikirim dari halaman dashboard persetujuan.
- **UI Dashboard Persetujuan & Pengajuan (`resources/js/pages/tenant/dashboards/approvals.tsx`):**
    - Menampilkan `DashboardHeader` (selector rentang `7/14/30 Hari`, *Segarkan*, *"Tanya AI"*, tautan Wayfinder *Kotak Persetujuan* & *Pelaksana Tugas*), 4 `KpiCard` (`tabular-nums`), **Request Volume Stacked Bar Chart**, **Approval SLA Line Chart**, **Priority Approval Inbox Table** (filter jenis, lencana OCR & delegasi, quick **Setujui** & dialog **Tolak** wajib alasan minimal 3 karakter), serta **Active Delegation Monitor Table** (filter *Semua Cakupan* / *Terkait Saya*, desktop table + kartu mobile).
- **Feature Tests (`tests/Feature/Tenant/TenantApprovalsDashboardTest.php`):** 3 test (89 assertions) menguji isolasi domain (`404` di Central), proteksi `dashboard.approvals.view` (`403` untuk `member` & `kiosk`), akurasi penghitungan SLA (`avg_sla_hours`), seri volume, peringatan OCR, penyaringan delegasi aktif (`all` vs `mine`, mengecualikan expired/upcoming/revoked), scoping `verifier`, dan aksi cepat Setujui yang redirect kembali ke `/dashboard/approvals`.

#### Ditambah - Langkah 23.1: Dashboard Kehadiran Harian (`/dashboard` Konteks Tenant - PRD F5.3)

**Verifikasi (`[Full-Stack]`):** `php artisan test --parallel --processes=4` -> **281 passed (3687 assertions)** (`94.66 detik`); `./vendor/bin/phpstan analyse --level=7` (berkas Langkah 23.1: `DailyAttendanceDashboardService.php`, `DashboardController.php`) -> **0 error**; `./vendor/bin/pint --test` (3 berkas PHP Langkah 23.1) -> **passed**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `npx vp check resources/js/pages/dashboard.tsx` -> **0 warning/error**; `npm run build` (`vp build` + Wayfinder) -> **2774 modul (0 error)**.

- **OOP Service & Integrasi Universal Dashboard Controller (`app/Services/Tenant/Dashboard/DailyAttendanceDashboardService.php`, `app/Http/Controllers/Universal/DashboardController.php`):**
    - `DailyAttendanceDashboardService` mengagregasi data real-time dari `att_attendances`, `org_members`, `org_units`, `org_delegations`, `att_leave_requests`, dan zona waktu kebijakan default `att_policies` dengan dukungan parameter `?date=YYYY-MM-DD`.
    - Menerapkan scoping ketat berbasis peran: `all` (`superadmin_saas`, `admin_tenant`, atau `leave.approve_all_units`), `unit` (`verifier` dibatasi pada unit sendiri beserta keturunan aktif dan delegasi aktif dari `DelegationService::getAuthorizedUnitIdsForMember()`), `self` (`member` hanya melihat status hari ini dan riwayat 7 hari pribadi tanpa feed organisasi), serta `none` (pengguna tanpa `dashboard.daily.view` seperti `kiosk`).
    - Menyediakan seri distribusi jam check-in (`06:00`–`18:00` yang diperluas dinamis bila ada presensi di luar rentang), distribusi 4 status kehadiran, 20 aktivitas terbaru *Live Check-In Feed* (termasuk flag `is_offline_sync`), dan daftar *Belum Hadir Hari Ini*.
- **UI Dashboard Kehadiran Harian (`resources/js/pages/dashboard.tsx`):**
    - Mengganti halaman starter placeholder dengan `DashboardHeader` (filter tanggal, tombol *Hari Ini*, *Segarkan*, pintasan *"Tanya AI"* terhubung ke `openAiCommandBar`, dan CTA *Catat Presensi* via Wayfinder), mengikuti terminologi dinamis tenant (`tenancy.terminology`).
    - Mode organisasi/unit menampilkan 4 `KpiCard` (`tabular-nums`), **Hourly Check-In Stacked Bar Chart**, **Attendance Status Donut Chart** (`--chart-1` s.d. `--chart-5`), **Live Check-In Feed Table** (desktop + kartu mobile), dan daftar **Belum Hadir Hari Ini**.
    - Mode `self` menampilkan kartu status hari ini, tombol cepat *Catat Presensi* / *Ajukan Izin & Cuti*, dan riwayat 7 hari pribadi (desktop + mobile). Mode `none` menampilkan pesan akses terbatas yang jujur.
- **Feature Tests (`tests/Feature/Tenant/TenantDailyAttendanceDashboardTest.php`):** 4 test (104 assertions) menguji agregasi penuh `admin_tenant`, scoping hierarki unit + delegasi aktif `verifier` tanpa kebocoran unit saudara, isolasi data pribadi `member`, dan penolakan payload bagi akun tanpa `dashboard.daily.view` (`kiosk`).

### 2026-12-16

#### Ditambah - Langkah 22.5: Dashboard Kesehatan Sistem & Antrean (`/dashboard/system-health` - Selesai Milestone 22)

**Verifikasi (`[Full-Stack]`):** `php artisan test --parallel --processes=4` -> **277 passed (3583 assertions)** (`96.80 detik`); `./vendor/bin/phpstan analyse` (berkas Langkah 22.5: `SystemHealthDashboardService.php`, `SystemHealthDashboardController.php`) -> **0 error**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `npx vp check resources/js/pages/central/dashboards/system-health.tsx` -> **0 warning/error**; `npm run build` (`vp build`) -> **2775 modul (0 error)**.

- **OOP Service, Thin Controller & Route Central (`app/Services/Central/Dashboard/SystemHealthDashboardService.php`, `app/Http/Controllers/Central/Dashboard/SystemHealthDashboardController.php`, `routes/central/dashboard.php`):**
    - `SystemHealthDashboardService` mengagregasi `jobs`, `failed_jobs`, dan job asinkron AI (`sys_ai_usage_logs`) murni di Central DB dengan filter `?range=24h|7d`: jumlah antrean tertunda/sedang diproses, job gagal 24 jam vs total, jumlah antrean aktif, job AI selesai 24 jam, driver AI/queue/cache aktif, seri **Throughput vs Failures** (24 bucket per jam atau 7 bucket harian), backlog per kelas job (seperti `ProcessLeaveDocumentOcrJob` & `AnalyzeAttendanceFraudJob`), ringkasan per nama antrean, serta hingga 25 daftar job gagal dengan resolusi nama instansi.
    - Menambahkan endpoint Central `GET /dashboard/system-health` (`central.dashboard.system-health`) berproteksi `permission:system.audit.view` beserta regenerasi Wayfinder.
- **UI Dashboard Kesehatan Sistem (`resources/js/pages/central/dashboards/system-health.tsx`):**
    - Menampilkan `DashboardHeader` (selector rentang `24 Jam` / `7 Hari`, tombol _Segarkan_, tautan _Monitor Antrean Penuh_), 4 `KpiCard` (`tabular-nums`), **Job Throughput vs Failures Area Chart**, **Queue Backlog Bar Chart** per kelas job + footer ringkasan per antrean, serta **Failed Jobs Monitor Table** (tabel desktop + kartu mobile) dengan tombol **Retry Semua**, dialog **Detail Stack Trace** (termasuk salin trace), serta tombol cepat **Retry** dan **Hapus** yang terhubung ke endpoint ter-audit `/queue-monitor/failed/*`.
- **Feature Tests (`tests/Feature/Central/CentralSystemHealthDashboardTest.php`):** Menguji isolasi domain (`404` di subdomain tenant), redirect guest & proteksi `permission:system.audit.view` (`403`), akurasi agregasi backlog per kelas job, pemisahan job gagal 24 jam vs historis, seri waktu `24h` & `7d`, serta aksi retry ter-audit yang mengarahkan kembali ke `/dashboard/system-health` dan mencatat `queue.job_retried` di `sys_audit_trails`.

#### Ditambah - Langkah 22.4: Dashboard Keamanan & Audit (`/dashboard/security-audit` - PRD F5.2)

**Verifikasi (`[Full-Stack]`):** `php artisan test --parallel --processes=4` -> **275 passed (3515 assertions)** (`97.97 detik`); `./vendor/bin/phpstan analyse` (berkas Langkah 22.4: `SecurityAuditDashboardService.php`, `SecurityAuditDashboardController.php`) -> **0 error**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `npx vp check resources/js/pages/central/dashboards/security-audit.tsx` -> **0 warning/error**; `npm run build` (`vp build`) -> **2774 modul (0 error)**.

- **OOP Service, Thin Controller & Route Central (`app/Services/Central/Dashboard/SecurityAuditDashboardService.php`, `app/Http/Controllers/Central/Dashboard/SecurityAuditDashboardController.php`, `routes/central/dashboard.php`):**
    - `SecurityAuditDashboardService` mengagregasi data keamanan Central DB dengan filter rentang `?range=7d|14d|30d`: jumlah aksi sensitif 24 jam & volume harian `sys_audit_trails` per kategori (_Tenant & Kuota_, _Keamanan & RBAC_, _Antrean Job_), tingkat keberhasilan & kedaluwarsa `auth_otp_tokens`, pertukaran sesi & sesi dukungan `auth_sso_tokens`, serta postur adopsi 2FA TOTP & `passkeys` seluruh akun ber-role Central (mengurutkan akun _Belum Terlindungi_ di posisi teratas).
    - Menambahkan endpoint Central `GET /dashboard/security-audit` (`central.dashboard.security-audit`) berproteksi `permission:system.audit.view` beserta regenerasi Wayfinder.
- **UI Dashboard Keamanan & Audit (`resources/js/pages/central/dashboards/security-audit.tsx`):**
    - Menampilkan `DashboardHeader` (selector rentang `7/14/30 Hari`, tombol _Segarkan_, tautan _Log Audit Lengkap_), 4 `KpiCard` (`tabular-nums`), **Audit Activity Volume Bar Chart** (stacked bar per kategori), **Auth Failures Trend Line Chart** (OTP/SSO kedaluwarsa vs OTP berhasil), **Admin Security Posture Table** (status 2FA, jumlah Passkey, postur _2FA + Passkey_ / _Parsial_ / _Belum Terlindungi_), serta **Central Audit Trail Feed** dengan filter kategori interaktif (tabel desktop + kartu mobile).
- **Feature Tests (`tests/Feature/Central/CentralSecurityAuditDashboardTest.php`):** Menguji isolasi domain (`404` di subdomain tenant), redirect guest & proteksi `permission:system.audit.view` (`403`), akurasi metrik audit/OTP/SSO/2FA/Passkey (hanya menghitung akun ber-role Central, bukan user biasa), pengurutan prioritas postur, dan filter rentang tanggal (`14d` vs `7d`).

### 2026-12-15

#### Ditambah - Langkah 22.3: Dashboard Analitik & Kuota AI (`/dashboard/ai-analytics` - PRD F5.2)

**Verifikasi (`[Full-Stack]`):** `php artisan test --parallel --processes=4` -> **273 passed (3435 assertions)** (`79.59 detik`); `./vendor/bin/phpstan analyse` (berkas Langkah 22.3: `AiAnalyticsDashboardService.php`, `AiAnalyticsDashboardController.php`) -> **0 error**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `npx vp check resources/js/pages/central/dashboards/ai-analytics.tsx` -> **0 warning/error**; `npm run build` (`vp build`) -> **2773 modul (0 error)**.

- **OOP Service, Thin Controller & Route Central (`app/Services/Central/Dashboard/AiAnalyticsDashboardService.php`, `app/Http/Controllers/Central/Dashboard/AiAnalyticsDashboardController.php`, `routes/central/dashboard.php`):**
    - `AiAnalyticsDashboardService` mengagregasi `sys_ai_quotas` dan `sys_ai_usage_logs` pada Central DB dengan filter rentang tanggal `?range=7d|14d|30d`: total request & token (prompt/completion), jumlah instansi `> 85%` kuota bulan berjalan, jumlah error & rate-limit, tren harian terisi penuh (7/14/30 hari), pecahan 4 fitur AI (_Command Bar_, _Draf Kebijakan_, _OCR Surat_, _Fraud Scoring_), rata-rata latensi per driver, 10 instansi dengan konsumsi token tertinggi, dan 20 log error/rate-limit terbaru.
    - Menambahkan endpoint Central `GET /dashboard/ai-analytics` (`central.dashboard.ai-analytics`) berproteksi `permission:dashboard.ai.view` beserta regenerasi Wayfinder.
- **UI Dashboard Analitik & Kuota AI (`resources/js/pages/central/dashboards/ai-analytics.tsx`):**
    - Menampilkan `DashboardHeader` (selector rentang `7 Hari` / `14 Hari` / `30 Hari`, tombol _Segarkan_, tautan _Panel Kuota AI_), 4 `KpiCard` (`tabular-nums`), **AI Usage Multi-Line Chart** (dual Y-axis request/error vs token harian), **Feature Breakdown Bar Chart** + ringkasan **Rata-Rata Latensi per Driver**, **Top Consuming Tenants Table** dengan dialog fungsional **Adjust Quota** (`PATCH /ai-quotas/{tenant}` via Wayfinder, preset batas token, toggle aktif, opsi reset), serta **Recent AI Error Logs Table** (tabel desktop + kartu mobile).
- **Feature Tests (`tests/Feature/Central/CentralAiAnalyticsDashboardTest.php`):** Menguji isolasi domain (`404` di subdomain tenant), redirect guest & proteksi `permission:dashboard.ai.view` (`403`), akurasi agregasi per fitur AI, latensi driver, top consuming tenants (`> 85%`), error logs, serta filter rentang tanggal (`30d` vs `7d`).

#### Ditambah - Langkah 22.2: Dashboard Operasional Tenant (`/dashboard/tenants` - PRD F5.2)

**Verifikasi (`[Full-Stack]`):** `php artisan test --parallel --processes=4` -> **271 passed (3361 assertions)** (`104.75 detik`); `./vendor/bin/phpstan analyse` (berkas Langkah 22.2: `TenantOperationsDashboardService.php`, `TenantOperationsDashboardController.php`) -> **0 error**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `npx vp check` (`tenant-operations.tsx`, `tenant-dialogs.tsx`) -> **0 warning/error**; `npm run build` (`vp build`) -> **2772 modul (0 error)**.

- **OOP Service, Thin Controller & Route Central 1-Level (`app/Services/Central/Dashboard/TenantOperationsDashboardService.php`, `app/Http/Controllers/Central/Dashboard/TenantOperationsDashboardController.php`, `routes/central/dashboard.php`):**
    - `TenantOperationsDashboardService` mengagregasi metrik murni di Central DB tanpa menyentuh database tenant: tenant baru bulan berjalan vs bulan lalu (beserta persentase tren nyata), total `sys_domains`, pecahan status provisioning (_Operasional_, _Onboarding_, _Domain Kosong_, _Disuspend_), rata-rata pengguna aktif per tenant, top 10 instansi dengan pengguna terbanyak (`sys_tenant_user`), serta daftar lifecycle tenant yang mendukung filter `search` dan `status`.
    - Menambahkan endpoint Central `GET /dashboard/tenants` (`central.dashboard.tenants`) berproteksi `permission:tenants.view` beserta regenerasi Wayfinder (`resources/js/routes/central/dashboard/index.ts`).
- **UI Dashboard Operasional Tenant (`resources/js/pages/central/dashboards/tenant-operations.tsx`, `resources/js/components/central/tenant-dialogs.tsx`):**
    - Menampilkan `DashboardHeader`, 4 `KpiCard` (`tabular-nums`), **User Distribution Bar Chart** (grafik batang horizontal top 10 instansi via `recharts` + `ChartCard` + `--chart-1`/`--chart-2`), panel **Status Provisioning & Siklus Hidup**, serta **Tenant Health & Lifecycle Table** (tabel desktop + kartu mobile responsif) dengan pencarian, filter status, dan quick action (_Impersonate_, _Attach User_ membuka langsung tab pengguna di `ManageTenantDialog`, serta _Suspend / Aktifkan_ dengan state loading per baris).
- **Feature Tests (`tests/Feature/Central/CentralTenantOperationsDashboardTest.php`):** Menguji isolasi domain (`404` di subdomain tenant), redirect guest & proteksi `permission:tenants.view` (`403`), akurasi agregasi metrik/top-users/provisioning breakdown, serta filter `status` dan `search`.

#### Ditambah - Langkah 22.1: Upgrade Executive Overview (`/dashboard` Konteks Central - PRD F5.2)

**Verifikasi (`[Full-Stack]`):** `php artisan test --parallel --processes=4` -> **269 passed (3282 assertions)** (`102.70 detik`); `./vendor/bin/phpstan analyse` (berkas Langkah 22.1: `CentralDashboardService.php`, `DashboardController.php`) -> **0 error**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `npx vp check resources/js/pages/central/dashboard.tsx` -> **0 warning/error**; `npm run build` (`vp build`) -> **2770 modul (0 error)**.

- **Perluasan `CentralDashboardService` & `DashboardController` (`app/Services/Central/CentralDashboardService.php`, `app/Http/Controllers/Universal/DashboardController.php`):**
    - Menambahkan dukungan query `?growth_range=monthly|weekly` untuk menghasilkan `tenant_growth_series` (6 bulan terakhir atau 8 minggu terakhir) lengkap dengan jumlah instansi baru per periode dan akumulasi kumulatif dari baseline historis.
    - Menambahkan `tenant_status_distribution` yang memecah seluruh instansi menjadi 3 kategori eksklusif (_Aktif_ operasional, _Onboarding_ tanpa domain/akun aktif, dan _Disuspend_) beserta persentasenya.
    - Menambahkan `actionable_alerts` terprioritas (`critical` lalu `warning`) yang mendeteksi pemakaian kuota AI `> 85%`, keberadaan `failed_jobs` di antrean Central, serta kendala provisioning (domain belum terpasang / instansi aktif tanpa pengguna) dengan target aksi terpetakan (`ai_quotas`, `queue_monitor`, `tenants`).
    - Memperluas `hasPlatformAccess()` agar turut mengenali izin `dashboard.executive.view`.
- **Upgrade UI Executive Overview (`resources/js/pages/central/dashboard.tsx`):**
    - Mengadopsi `DashboardHeader` (selector rentang grafik mingguan/bulanan via Inertia partial reload, tombol _Segarkan_, quick action Wayfinder) dan 4 `KpiCard` (`tabular-nums`, tautan kontekstual sesuai izin).
    - Menambahkan **Tenant Growth Area Chart** dan **Tenant Status Donut Chart** berbasis `recharts` + `ChartCard` + variabel CSS `--chart-1` s.d. `--chart-5` lengkap dengan _loading_ dan _empty state_.
    - Menambahkan **Actionable Alerts Table** (tabel desktop + kartu mobile responsif) dengan lencana tingkat keparahan dan tombol tindakan cepat Wayfinder (`/ai-quotas`, `/queue-monitor`, `/tenants`) yang menghormati izin aktif pengguna.
- **Feature Tests (`tests/Feature/Central/CentralDashboardTest.php`):** Menambahkan verifikasi akurasi seri waktu bulanan & mingguan (termasuk baseline kumulatif), distribusi 3 status tenant, prioritas dan cakupan 3 kategori _Actionable Alerts_, serta keamanan fallback non-admin.

#### Ditambah - Langkah 21.3: Restrukturisasi Sidebar Tenant (`TenantMenuSeeder` & Permissions - Selesai Milestone 21)

**Verifikasi (`[Backend Only]`):** `php artisan test --parallel --processes=4` -> **268 passed (3205 assertions)** (`101.32 detik`); `./vendor/bin/phpstan analyse` (berkas Langkah 21.3: `TenantRolesAndPermissionsSeeder.php`, `TenantMenuSeeder.php`) -> **0 error**.

- **Izin Granular Sub-Dashboard Tenant (`database/seeders/TenantRolesAndPermissionsSeeder.php`):**
    - Menambahkan 5 izin granular sub-dashboard (`dashboard.daily.view`, `dashboard.approvals.view`, `dashboard.fraud.view`, `dashboard.kiosk.view`, `dashboard.unit-analytics.view`) secara idempoten (`firstOrCreate`, mempertahankan `group = null` bila sudah terikat `rbac_menu_actions`).
    - Menyinkronkan matriks peran: `superadmin_saas` & `admin_tenant` (semua 5 izin), `verifier` (`dashboard.daily.view`, `dashboard.approvals.view`, `dashboard.unit-analytics.view`), `member` (`dashboard.daily.view`), dan `kiosk` (tanpa izin dashboard).
- **Restrukturisasi Sidebar Tenant (`database/seeders/TenantMenuSeeder.php`):**
    - Mengubah `Dashboard` menjadi _parent menu collapsible_ (`url: null`, `route_name: null`, tetap `permission_prefix: 'dashboard'`) dengan 5 child menu terproteksi peran: _Kehadiran Harian_ (`/dashboard`), _Persetujuan & Pengajuan_ (`/dashboard/approvals`), _Integritas & Fraud_ (`/dashboard/integrity-fraud`), _Kiosk & Sinkronisasi Offline_ (`/dashboard/kiosk-offline`), dan _Analitik Unit & Disiplin_ (`/dashboard/unit-analytics`).
- **Feature Tests (`tests/Feature/Tenant/TenantSidebarMenuStructureTest.php`):** Memverifikasi matriks izin granular, visibilitas child menu Dashboard per peran (`admin_tenant`, `verifier`, `member`, `kiosk`) lewat `MenuService`, serta upgrade idempoten dari struktur `Dashboard` datar lama tanpa duplikasi.

#### Ditambah - Langkah 21.2: Restrukturisasi Sidebar Central (`CentralMenuSeeder` & Permissions)

**Verifikasi (`[Backend Only]`):** `php artisan test --parallel --processes=4` -> **265 passed (3159 assertions)** (`79.57 detik`); `./vendor/bin/phpstan analyse` (berkas Langkah 21.2: `MenuService.php`, `CentralRolesAndPermissionsSeeder.php`, `CentralMenuSeeder.php`) -> **0 error**.

- **Izin Granular Sub-Dashboard Central (`database/seeders/CentralRolesAndPermissionsSeeder.php`):**
    - Menambahkan 5 izin granular (`dashboard.executive.view`, `dashboard.tenants.view`, `dashboard.ai.view`, `dashboard.security.view`, `dashboard.health.view`) dan menyinkronkannya ke `superadmin_saas` secara idempoten.
- **Restrukturisasi 3 Grup Sidebar Central (`database/seeders/CentralMenuSeeder.php`):**
    - Menyusun ulang navigasi ke 3 grup divider: **Pemantauan & Analitik** (parent collapsible `Dashboard` dengan 5 child: _Ringkasan Eksekutif_, _Operasional Tenant_, _Analitik & Kuota AI_, _Keamanan & Audit_, _Kesehatan Sistem_), **Operasional SaaS** (_Manajemen Tenant_, _Kuota AI Tenant_), dan **Sistem & Akses** (parent `Pengaturan RBAC` dengan label singkat _Menu_, _Hak Akses_, _Peran & Matriks_, _Pengguna_, serta _Audit Sistem_ dan _Monitor Antrean_), lengkap dengan invalidasi cache `MenuService::invalidateAllInContext()`.
- **Pemeliharaan Header Grup di `MenuService` (`app/Services/Rbac/MenuService.php`):**
    - Menyempurnakan `trimDividers()` agar header grup pembuka (_Pemantauan & Analitik_) tetap tampil ketika memiliki item aktif, sambil memangkas divider grup kosong (berurutan) maupun divider di akhir daftar.
- **Feature Tests (`tests/Feature/Central/CentralSidebarMenuStructureTest.php`):** Memverifikasi sinkronisasi 5 izin dashboard, struktur pohon 3 grup `MenuService`, upgrade idempoten dari label lama tanpa duplikasi, panjang label bebas truncation, serta pemangkasan divider kosong untuk peran terbatas.

#### Ditambah - Langkah 21.1: Setup Library Chart & Komponen Dashboard Reusable (PRD F5.1)

**Verifikasi (`[Frontend Only]`):** `npm run types:check` (`tsc --noEmit`) -> **0 error**; `npx vp check` (berkas Langkah 21.1) -> **0 warning/error (8 file terformat)**; `npm run build` (`vp build`) -> **2441 modul (0 error)**.

- **Chart Library & Wrapper shadcn/ui (`package.json`, `package-lock.json`, `resources/js/components/ui/chart.tsx`):**
    - Menginstal `recharts` (`^3.11.3`) dan menambahkan komponen `ChartContainer`, `ChartTooltip`, `ChartTooltipContent`, `ChartLegend`, `ChartLegendContent`, `ChartStyle`, serta `ChartConfig` dengan TypeScript ketat tanpa `any`, dukungan `tabular-nums`, dan adaptasi otomatis terhadap variabel CSS tema tenant (`--chart-1` s.d. `--chart-5`, light/dark mode).
- **Trigger AI Command Bar (`resources/js/lib/ai-command-bar.ts`, `resources/js/components/ai/command-bar.tsx`):**
    - Menambahkan helper `openAiCommandBar()` berbasis `CustomEvent` terketik serta listener pada `AiCommandBar` agar tombol _"Tanya AI"_ di header dashboard langsung membuka dialog Command Bar sesuai hak akses `ai.command_bar.use`.
- **Komponen Dashboard Reusable (`resources/js/components/dashboard/types.ts`, `kpi-card.tsx`, `chart-card.tsx`, `dashboard-header.tsx`, `index.ts`):**
    - `KpiCard` & `KpiCardSkeleton`: angka `tabular-nums`, indikator tren naik/turun/datar (termasuk `invertPolarity`), ikon opsional, tautan Inertia opsional, fallback `-`, dan state skeleton.
    - `ChartCard`: wrapper grafik dengan judul, deskripsi, filter rentang tanggal (`Select`), slot aksi, serta state _Loading_, _Error_ (dengan tombol _Muat Ulang_), dan _Empty_ informatif beserta CTA.
    - `DashboardHeader`: judul sub-dashboard, deskripsi, metadata, _date range selector_, tombol _Segarkan_, tombol _"Tanya AI"_ (otomatis tersembunyi bila tidak berizin), dan slot _quick actions_.

---

## [Unreleased] — Fase 4: Penyempurnaan Admin SaaS Central

### 2026-12-15

#### Ditambah — Langkah 20.1: Backend & UI Support Impersonation via One-Time SSO Token (Selesai Milestone 20 & Fase 4)

**Verifikasi:** `php artisan test --parallel --processes=4` -> **261 passed (3089 assertions)** (`88.87 detik`); `./vendor/bin/pint --test` & `./vendor/bin/phpstan analyse` (berkas Langkah 20.1) -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (135 file)**; `npm run build` (`vp build`) -> **2440 modul (0 error)**; `npx tsc --noEmit` -> **0 error**.

- **Migrasi `auth_sso_tokens`, Model & `SsoService` (`database/migrations/2026_12_15_000001_add_impersonation_columns_to_auth_sso_tokens_table.php`, `app/Models/SsoToken.php`, `app/Services/Auth/SsoService.php`):**
    - Menambahkan kolom nullable `impersonated_by_user_id` (FK `users.id`, `nullOnDelete`) dan `impersonation_reason` (`varchar(255)`) pada `auth_sso_tokens`.
    - Memperluas `SsoService::issueToken()`, `createCallbackUrl()`, dan `validateAndLogin()` agar metadata impersonasi terbawa aman melalui one-time SSO token (TTL 60 detik, langsung dihapus pasca-konsumsi) dan disimpan ke session tenant `support_impersonation` (dibersihkan pada login SSO reguler).
    - Menambahkan `SsoService::leaveImpersonationAndReturnToCentral()` untuk mengakhiri sesi tenant impersonasi tanpa memutus sesi Superadmin di Central dan mengarahkan kembali ke `/tenants`.
- **Service, FormRequest, Controller & Route Impersonasi (`app/Services/Central/CentralTenantManagementService.php`, `app/Http/Requests/Central/ImpersonateTenantRequest.php`, `app/Http/Controllers/Central/TenantController.php`, `routes/central/tenancy.php`, `app/Http/Controllers/Tenant/Auth/SsoClientController.php`, `routes/tenant/auth.php`, `app/Http/Middleware/HandleInertiaRequests.php`):**
    - `CentralTenantManagementService::createImpersonationRedirect()` memvalidasi instansi aktif, mencari akun `admin_tenant` aktif di database tenant terkait, menerbitkan URL callback SSO one-time, dan mencatat event immutable `tenant.impersonation_started` ke `sys_audit_trails`.
    - Menambahkan endpoint Central `POST /tenants/{tenant}/impersonate` (`permission:tenants.manage`), endpoint Tenant `POST /sso/impersonation/leave` (`tenant.sso.impersonation.leave`), serta shared prop `auth.impersonation` di `HandleInertiaRequests` khusus konteks tenant.
- **UI Masuk Dukungan & Banner Sesi Dukungan (`resources/js/types/auth.ts`, `resources/js/components/central/tenant-dialogs.tsx`, `resources/js/pages/central/tenants/index.tsx`, `resources/js/components/support-impersonation-banner.tsx`, `resources/js/layouts/app/app-sidebar-layout.tsx`):**
    - Menambahkan tombol **Masuk Dukungan** (untuk pemegang `tenants.manage` pada instansi aktif) dan `ImpersonateTenantDialog` dengan input wajib alasan sesi dukungan serta peringatan pencatatan audit.
    - Memasang `SupportImpersonationBanner` pada `AppSidebarLayout` yang tampil saat sesi dukungan aktif, menampilkan identitas aktor/target/alasan, serta tombol **Keluar Sesi Dukungan**.
- **Feature Tests (`tests/Feature/Central/CentralSupportImpersonationTest.php`):** Menguji isolasi domain (`404` di subdomain tenant), proteksi `permission:tenants.manage` (`403`), penolakan saat instansi disuspend/tanpa `admin_tenant` aktif/alasan terlalu pendek (`422`), alur penuh one-time SSO token & anti-replay, prop `auth.impersonation` di Inertia, pencatatan `sys_audit_trails`, keluar sesi dukungan kembali ke Central `/tenants`, serta memastikan login SSO biasa tidak membawa prop impersonasi.

#### Ditambah — Langkah 19.1: Backend & UI Panel Queue Monitor (`/queue-monitor` — Selesai Milestone 19)

**Verifikasi:** `php artisan test --parallel --processes=4` -> **257 passed (3021 assertions)** (`83.64 detik`, ditambah verifikasi final `CentralQueueMonitorTest` **4 passed, 83 assertions**); `./vendor/bin/pint --test` & `./vendor/bin/phpstan analyse` (berkas Langkah 19.1) -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (134 file)**; `npm run build` (`vp build`) -> **2438 modul (0 error)**; `npx tsc --noEmit` -> **0 error**.

- **OOP Service, FormRequest, Thin Controller & Route 1-Level (`app/Services/Central/QueueMonitorService.php`, `app/Http/Requests/Central/BulkQueueActionRequest.php`, `app/Http/Controllers/Central/QueueMonitorController.php`, `routes/central/operations.php`):**
    - `QueueMonitorService` membaca antrean tertunda (`jobs`) dan job gagal (`failed_jobs`) murni pada koneksi Central DB dengan parsing JSON payload aman tanpa PHP `unserialize()`, resolusi otomatis nama instansi berdasarkan `tenant_id`, serta ringkasan exception dan stack trace lengkap.
    - Menyediakan aksi `retryJob($uuid)`, `retryAll(?string $queue)`, `deleteFailedJob($uuid)`, dan `flushFailedJobs(?string $queue)` dengan pencatatan audit _immutable_ (`queue.job_retried`, `queue.job_deleted`) ke `CentralAuditTrailService` dan proteksi `endTenancyIfLeaked()` agar `QueueTenancyBootstrapper` tidak membocorkan konteks tenant pasca `queue:retry`.
    - Menambahkan 5 rute datar di `routes/central/operations.php` (`GET /queue-monitor`, `POST /queue-monitor/failed/retry-all`, `POST /queue-monitor/failed/{uuid}/retry`, `DELETE /queue-monitor/failed`, `DELETE /queue-monitor/failed/{uuid}`) berproteksi `permission:system.audit.view`.
- **Perbaikan Konfigurasi Koneksi Queue Database (`config/queue.php`):** Menambatkan `connections.database.connection` ke Central DB (`env('DB_QUEUE_CONNECTION', env('DB_CONNECTION', 'sqlite'))`) agar penjadwalan ulang (`queue:retry`) dan dispatch job tenant selalu menulis ke tabel `jobs` Central DB, bukan database tenant.
- **Menu Central, UI Queue Monitor & Tautan Dashboard (`database/seeders/CentralMenuSeeder.php`, `resources/js/types/queue.ts`, `resources/js/pages/central/queue-monitor/index.tsx`, `resources/js/pages/central/dashboard.tsx`):**
    - Menambahkan menu **Monitor Antrean** (`/queue-monitor`, ikon `Clock`, `sort_num: 55`) secara idempoten di `CentralMenuSeeder` dan tautan cepat di `CentralDashboard`.
    - Halaman `/queue-monitor` menampilkan 3 metrik `tabular-nums`, filter nama antrean & pencarian, tab **Job Gagal** & **Antrean Tertunda** (tabel desktop + kartu mobile), dialog **Stack Trace** (metadata payload tersanitasi, salin stack trace, retry langsung), dialog konfirmasi untuk **Retry Semua** / **Hapus** / **Kosongkan**, serta empty/loading/error/success state lengkap.
- **Feature Tests (`tests/Feature/Central/CentralQueueMonitorTest.php`):** Menguji isolasi domain (`404` di subdomain tenant), proteksi `permission:system.audit.view` (`403` vs `200`), render Inertia & filter antrean/pencarian, retry tunggal & massal berbasis `queue:retry`, hapus/flush `failed_jobs`, pencatatan audit Central, serta idempotensi menu.

### 2026-12-12

#### Ditambah — Langkah 18.1: Backend & UI Dashboard Eksekutif Central (`/dashboard` Konteks Central — Selesai Milestone 18)

**Verifikasi:** `php artisan test --parallel --processes=4` -> **253 passed (2933 assertions)** (`117.45 detik`); `./vendor/bin/pint --test` & `./vendor/bin/phpstan analyse` (berkas Langkah 18.1) -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (132 file)**; `npm run build` (`vp build`) -> **2435 modul (0 error)**; `npx tsc --noEmit` -> **0 error**.

- **OOP Service & Universal Dashboard Controller (`app/Services/Central/CentralDashboardService.php`, `app/Http/Controllers/Universal/DashboardController.php`, `routes/universal/dashboard.php`):**
    - `CentralDashboardService` mengagregasi metrik real-time murni di Central DB (`total_tenants`, `active_tenants`, `suspended_tenants`, `total_users`, `active_mapped_users`, `ai_tokens_used_month`, `ai_tokens_limit_month`, `ai_requests_month`, `ai_failed_requests_month`, `pending_jobs_count`, `failed_jobs_count`, `audit_today_count`), 5 instansi terbaru, daftar instansi mendekati/melebihi 80% kuota AI bulan ini, dan 5 log audit terbaru (khusus pemegang `system.audit.view`).
    - `DashboardController` memisahkan konteks secara aman: tetap merender `dashboard` di subdomain tenant dan merender `central/dashboard` di domain Central (dengan fallback aman tanpa bocor metrik bagi akun Central non-pengelola).
- **UI Dashboard Eksekutif Central (`resources/js/pages/central/dashboard.tsx`):** Menyusun 4 metrik utama `tabular-nums`, daftar instansi terbaru, peringatan kuota AI `>= 80%`, panel kesehatan layanan & AI Gateway, navigasi cepat berbasis Wayfinder (sesuai hak akses aktif tanpa tautan mati), feed audit terbaru, serta fallback menuju `/workspace` bagi pengguna non-admin.
- **Feature Tests (`tests/Feature/Central/CentralDashboardTest.php`):** Memverifikasi akurasi metrik agregat Central untuk Superadmin, isolasi fallback bagi user Central tanpa izin manajemen, dan kontinuitas render `dashboard` pada subdomain tenant.

#### Ditambah — Langkah 17.2: UI & Endpoint Central System Audit Log (`/system-audit` — Selesai Milestone 17)

**Verifikasi:** `php artisan test --parallel --processes=4` -> **251 passed (2867 assertions)** (`75.48 detik`); `./vendor/bin/pint --test` & `./vendor/bin/phpstan analyse` (berkas Langkah 17.2) -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (131 file)**; `npm run build` (`vp build`) -> **2434 modul (0 error)**; `npx tsc --noEmit` -> **0 error**.

- **Thin Controller, Route 1-Level & Menu Central (`app/Http/Controllers/Central/SystemAuditController.php`, `routes/central/operations.php`, `database/seeders/CentralMenuSeeder.php`):**
    - Menambahkan endpoint `GET /system-audit` (`central.system-audit.index`) berproteksi `permission:system.audit.view` beserta regenerasi Wayfinder (`resources/js/routes/central/system-audit/index.ts`).
    - Menambahkan menu **Audit Sistem** (`/system-audit`, ikon `FileText`, `sort_num: 50`) di `CentralMenuSeeder` secara idempoten.
- **Tipe & Halaman Audit Sistem Central (`resources/js/types/audit.ts`, `resources/js/pages/central/system-audit/index.tsx`):**
    - Menampilkan 4 metrik ringkasan `tabular-nums`, filter komprehensif (pencarian, jenis aksi, instansi, aktor, rentang tanggal), tabel desktop & kartu mobile `tabular-nums`, serta dialog **Rincian Audit** (metadata IP/User Agent/entitas, panel `before_json` vs `after_json` + `metadata_json`, tombol **Salin JSON**), lengkap dengan empty/loading/error state.
- **Feature Tests (`tests/Feature/Central/CentralAuditTrailIntegrationTest.php`):** Menguji isolasi domain (`404` di subdomain tenant), proteksi `permission:system.audit.view` (`403` untuk non-berwenang, `200` untuk Superadmin & peran auditor khusus), render Inertia `central/system-audit/index`, serta idempotensi menu `Audit Sistem`.

#### Ditambah — Langkah 17.1: Migrasi `sys_audit_trails`, Model & Service Audit Central (PRD F4.2)

**Verifikasi:** `php artisan test --parallel --processes=4` -> **250 passed (2843 assertions)** (`115.74 detik`); `./vendor/bin/pint --test` & `./vendor/bin/phpstan analyse` (berkas Langkah 17.1) -> **0 error**; `npm run build` (`vp build`) -> **2432 modul (0 error)**; `npx tsc --noEmit` -> **0 error**.

- **Migrasi & Model Immutable Central (`database/migrations/2026_12_12_000001_create_sys_audit_trails_table.php`, `app/Models/CentralAuditTrail.php`):**
    - Menambahkan tabel Central DB `sys_audit_trails` (`actor_user_id`, `actor_name`, `actor_email`, `tenant_id`, `action`, `auditable_type`, `auditable_id`, `auditable_label`, `summary`, `before_json`, `after_json`, `metadata_json`, `ip_address`, `user_agent`, `created_at` tanpa `updated_at`) dan model `CentralAuditTrail` (`CentralConnection`) yang melempar `LogicException` pada setiap upaya `update`/`delete`.
- **OOP Service Audit Central (`app/Services/Central/CentralAuditTrailService.php`):**
    - Menyediakan `record()` dengan penyensoran otomatis field sensitif (`password`, `api_key`, `token_hash`, `two_factor_secret`, dll. -> `[REDACTED]`) serta `listLogs()` dengan filter `action`, `tenant_id`, `actor_user_id`, `date_from`, `date_to`, dan `search` lintas SQLite/MySQL beserta ringkasan metrik dan opsi filter.
- **Integrasi Pencatatan Otomatis pada Service Admin SaaS (`CentralTenantManagementService.php`, `CentralAiQuotaManagementService.php`, `CentralUserManagementService.php`, `RoleManagementService.php`):**
    - Mencatat `before_json`/`after_json` untuk provisioning/ubah/suspend/attach/detach/hapus tenant, pembaruan/reset kuota AI tenant, CRUD pengguna Central, dan CRUD peran Central (hanya saat `! tenancy()->initialized` agar peran tenant tidak masuk ke log Central).
- **Unit & Feature Tests (`tests/Unit/Central/CentralAuditTrailImmutabilityTest.php`, `tests/Feature/Central/CentralAuditTrailIntegrationTest.php`):** Menguji imutabilitas (`LogicException` pada update/delete), redaksi field sensitif, pencatatan otomatis lintas aksi tenant/kuota AI/RBAC Central, ketahanan log pasca-penghapusan tenant, dan seluruh filter `listLogs()`.

### 2026-12-11

#### Ditambah — Langkah 16.2: UI Halaman Manajemen Tenant (`/tenants` — Selesai Milestone 16)

**Verifikasi:** `php artisan test --parallel --processes=4` -> **247 passed (2794 assertions)** (`78.56 detik`); `./vendor/bin/pint --test` & `./vendor/bin/phpstan analyse` (berkas Langkah 16.2) -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (130 file)**; `npm run build` (`vp build`) -> **2432 modul (0 error)**; `npx tsc --noEmit` -> **0 error**.

- **Menu Central (`database/seeders/CentralMenuSeeder.php`):** Menambahkan `route_name: central.tenants.index` pada menu `Manajemen Tenant` (`/tenants`).
- **Tipe & Halaman Manajemen Tenant (`resources/js/types/tenant.ts`, `resources/js/pages/central/tenants/index.tsx`, `resources/js/components/central/tenant-dialogs.tsx`):**
    - Menyediakan 4 metrik ringkasan `tabular-nums` (total instansi, aktif, disuspend, total pemetaan pengguna aktif), pencarian + filter status (`Semua` / `Aktif` / `Disuspend`), tabel desktop & kartu mobile (`tabular-nums`, tautan subdomain aktif, jumlah pengguna, status, tanggal terdaftar), serta empty/loading/error state lengkap.
    - **Dialog Tambah Instansi Baru** (`CreateTenantDialog`): auto-slug dari nama instansi dengan pratinjau subdomain live (`{slug}.{base_domain}`), 3 mode penugasan Admin Tenant pertama (`Buat Akun Baru`, `Pilih Akun Ada`, `Lewati Dulu`), validasi inline, dan state loading provisioning.
    - **Dialog Kelola Instansi** (`ManageTenantDialog`): 2 tab (**Profil & Status** untuk edit profil + toggle **Suspend / Aktifkan Kembali**; **Pengguna & Admin** untuk memantau `sys_tenant_user`, menghubungkan pengguna global dengan peran awal `admin_tenant`/`verifier`/`member`, dan mencabut akses secara real-time).
    - **Dialog Hapus Permanen** (`DeleteTenantDialog`): konfirmasi ketik ulang `slug` instansi (`confirmation_slug`) sebelum menghapus database & berkas tenant.
- **Feature Tests (`tests/Feature/Central/CentralTenantManagementTest.php`):** Menambahkan verifikasi render Inertia `central/tenants/index` dan `route_name` menu `Manajemen Tenant` di `CentralMenuSeeder`.

#### Ditambah — Langkah 16.1: Backend Manajemen Tenant, Provisioning & Pemetaan User (`sys_tenants`, `sys_domains`, `sys_tenant_user`)

**Verifikasi:** `php artisan test --parallel --processes=4` -> **246 passed (2776 assertions)** (`92.95 detik`); `./vendor/bin/pint --test` & `./vendor/bin/phpstan analyse` (berkas Langkah 16.1) -> **0 error**; `npm run build` (`vp build` + Wayfinder) -> **2428 modul (0 error)**; `npx tsc --noEmit` -> **0 error**.

- **OOP Service Provisioning & Pengelolaan Tenant (`app/Services/Central/CentralTenantManagementService.php`):**
    - Menyediakan `getWorkspaceData()` untuk agregasi ringkasan (`total_tenants`, `active_tenants`, `suspended_tenants`, `total_mapped_users`), filter pencarian/status (`active`/`suspended`), daftar domain, pemetaan `sys_tenant_user`, serta daftar pengguna global tersedia tanpa menyentuh database tenant.
    - Menyediakan `createTenant()` yang memicu provisioning database terisolasi (`stancl/tenancy` `ProvisionTenantDatabase`) dan `sys_domains` di luar transaksi MySQL, sekaligus mendukung penugasan Admin Tenant pertama (`admin_mode`: `create` akun global baru, `existing` akun global eksisting, atau `none`) ber-role `admin_tenant`.
    - Menyediakan `updateTenant()` (slug tetap _immutable_ pasca-provisioning), `toggleStatus()` (suspend/aktifkan), `attachUser()` / `detachUser()` (sinkronisasi `sys_tenant_user`, peran Spatie di Tenant DB, dan invalidasi cache `MenuService`), serta `deleteTenant()` dengan guard konfirmasi `confirmation_slug` dan pembersihan storage + database tenant.
- **FormRequests, Thin Controller & Route Central 1-Level (`StoreTenantRequest.php`, `UpdateTenantRequest.php`, `AttachTenantUserRequest.php`, `DeleteTenantRequest.php`, `TenantController.php`, `routes/central/tenancy.php`):**
    - Menambahkan endpoint 1-level `/tenants` (`central.tenants.index`, `store`, `update`, `toggle-status`, `users.attach`, `users.detach`, `destroy`) berproteksi `permission:tenants.view|create|update|delete` lengkap dengan validasi slug cadangan (`www`, `admin`, `app`, dll.) dan regenerasi Wayfinder (`resources/js/routes/central/tenants/`).
- **Feature Tests (`tests/Feature/Central/CentralTenantManagementTest.php`):** Menguji isolasi domain (`404` di subdomain tenant), proteksi RBAC granular (`403`), provisioning tenant baru dengan database terisolasi & Admin Tenant (`create` dan `existing`), filter/pencarian, pembaruan profil, suspend/aktifkan, attach/detach user beserta sinkronisasi peran di Tenant DB, serta penghapusan aman dengan `confirmation_slug`.

---

## [Unreleased] — Fase 3: Integrasi AI Asinkron & Command Bar

### 2026-12-11

#### Ditambah — Langkah 15.2: UI Panel Monitoring & Pengaturan Kuota AI Tenant (Selesai Milestone 15 & Fase 3)

**Verifikasi:** `php artisan test --parallel --processes=4` -> **243 passed (2714 assertions)** (`93.14 detik`); `./vendor/bin/pint --test` & `./vendor/bin/phpstan analyse` (berkas Langkah 15.2) -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (128 file)**; `npm run build` (`vp build`) -> **2428 modul (0 error)**; `npx tsc --noEmit` -> **0 error**.

- **Menu Central (`database/seeders/CentralMenuSeeder.php`):** Menambahkan menu `Kuota AI Tenant` (`/ai-quotas`, `route_name: central.ai-quotas.index`, ikon `Activity`, `sort_num: 25`) untuk peran `superadmin_saas` secara idempoten tanpa menduplikasi `Manajemen Tenant`.
- **Tipe & Halaman Panel Kuota AI Central (`resources/js/types/ai.ts`, `resources/js/pages/central/ai-quotas/index.tsx`):**
    - Menampilkan 4 metrik agregat `tabular-nums` (total token terpakai terhadap batas aktif, jumlah instansi AI aktif, jumlah instansi mendekati/melebihi batas `>= 80%`, total request gagal/kuota habis) serta distribusi pemakaian per fitur (`fraud_scoring`, `ocr_document`, `command_bar`, `policy_draft`) dan selector periode bulan (`YYYY-MM`).
    - Menyediakan 2 tab fungsional berbasis shadcn/ui dan Wayfinder (`central.ai-quotas.index`, `central.ai-quotas.update`):
        - **Kuota per Instansi:** pencarian instansi, tabel desktop & kartu mobile (`tabular-nums`, progress bar pemakaian warna adaptif, sisa token, status aktif/nonaktif), serta dialog **Atur Kuota** (khusus `can('tenants.update')`) dengan preset kuota cepat, toggle aktif/nonaktif layanan AI, dan opsi reset pemakaian periode aktif ke `0`.
        - **Log Pemakaian AI:** filter instansi, fitur AI, dan status (`success`, `quota_exceeded`, `failed`), tabel desktop & kartu mobile (`tabular-nums` waktu, token input/output, latensi ms, pesan error inline), lengkap dengan empty/loading/error state.
- **Feature Tests (`tests/Feature/AI/CentralAiQuotaManagementTest.php`):** Menambahkan verifikasi render Inertia `central/ai-quotas/index` beserta seluruh props dan idempotensi seeding menu `Kuota AI Tenant` di `CentralMenuSeeder`.

#### Ditambah — Langkah 15.1: Backend Monitoring & Pengaturan Kuota AI Tenant (Central DB — PRD F3.4)

**Verifikasi:** `php artisan test --parallel --processes=4` -> **242 passed (2690 assertions)** (`83.08 detik`); `./vendor/bin/pint --test` & `./vendor/bin/phpstan analyse` (berkas Langkah 15.1) -> **0 error**; `npm run build` (`vp build` + Wayfinder) -> **2426 modul (0 error)**; `npx tsc --noEmit` -> **0 error**.

- **OOP Service Central (`app/Services/AI/CentralAiQuotaManagementService.php`):**
    - Mengagregasi data kuota bulanan (`sys_ai_quotas`) lintas seluruh instansi (`sys_tenants`) dan riwayat pemakaian (`sys_ai_usage_logs`) murni di Central DB tanpa menyentuh database tenant.
    - Menyediakan metrik agregat (`total_tenants`, `ai_enabled_tenants`, `near_or_over_limit_tenants`, `total_tokens_used`, `total_token_limit`, `total_requests`, `success_requests`, `failed_requests`, `quota_exceeded_requests`), rincian per fitur (`fraud_scoring`, `ocr_document`, `command_bar`, `policy_draft`), daftar periode bulan tersedia, filter pencarian instansi & filter log (`period_month`, `log_tenant_id`, `log_feature`, `log_status`), serta `updateTenantQuota()` untuk mengubah `monthly_token_limit`, toggle `is_enabled`, dan mereset/menyesuaikan `tokens_used` pada periode aktif secara transaksional.
- **FormRequest, Thin Controller & Route Central 1-Level (`app/Http/Requests/Central/UpdateTenantAiQuotaRequest.php`, `app/Http/Controllers/Central/AiQuotaController.php`, `routes/central/tenancy.php`):**
    - Menambahkan rute `GET /ai-quotas` (`central.ai-quotas.index`, `permission:tenants.view`) dan `PATCH /ai-quotas/{tenant}` (`central.ai-quotas.update`, `permission:tenants.update`) di `routes/central/tenancy.php` beserta regenerasi Wayfinder (`resources/js/routes/central/ai-quotas/index.ts`).
- **Feature Tests (`tests/Feature/AI/CentralAiQuotaManagementTest.php`):** Menguji isolasi domain (`404` di subdomain tenant), proteksi RBAC Central (`403` non-Superadmin & viewer tanpa `tenants.update`), agregasi metrik/filter periode & log, pembaruan batas token, toggle nonaktif yang langsung menegakkan `AiQuotaExceededException` di `AiGatewayService`, reset pemakaian token, serta validasi FormRequest (`422`).

#### Ditambah — Langkah 14.3: UI Global AI Command Bar (`Cmd+K`) & Integrasi Halaman Kebijakan (Selesai Milestone 14)

**Verifikasi:** `php artisan test --parallel --processes=4` -> **239 passed (2630 assertions)** (`77.51 detik`); `npm run check:fix` (`vp check --fix`) -> **0 warning/error (127 file)**; `npm run build` (`vp build`) -> **2426 modul (0 error)**; `npx tsc --noEmit` -> **0 error**.

- **Tipe & Jembatan Handoff Draf Kebijakan (`resources/js/types/ai.ts`, `resources/js/types/index.ts`, `resources/js/lib/ai-policy-draft.ts`):** Menambahkan tipe ketat `AiCommandQueryResult`, `AiPolicyDraftPayload`, `AiCommandPolicyDraftResult`, dan `StoredAiPolicyDraft`, serta helper `sessionStorage` berisolasi tenant (`savePendingAiPolicyDraft` / `consumePendingAiPolicyDraft`, TTL 15 menit + custom event) untuk membawa draf kebijakan dari Command Bar ke dialog pembuatan kebijakan.
- **Komponen Global AI Command Bar (`resources/js/components/ai/command-bar.tsx`, `resources/js/components/app-sidebar-header.tsx`):**
    - Memasang tombol pemicu **Perintah AI** (`Ctrl K` / `Cmd K`, target sentuh `44px` di mobile) di header sidebar yang hanya tampil pada konteks tenant aktif bagi pengguna dengan izin `ai.command_bar.use`.
    - Menyediakan 2 tab fungsional berbasis shadcn/ui `Dialog` dan Wayfinder (`command.query`, `command.policyDraft`, `policies.index`):
        - **Tanya Data:** form pertanyaan, contoh prompt cepat pada empty state, loading & error state inline, ringkasan + metadata `tabular-nums` (`row_count`, `execution_ms`, `model`), panel **Pratinjau SQL** read-only dengan **Salin SQL**, serta tabel hasil responsif `tabular-nums`.
        - **Draf Kebijakan** (khusus pengguna yang juga memiliki `policies.create`): form instruksi (`Ctrl/Cmd+Enter`), contoh cepat, pratinjau struktur aturan (`timezone`, `working_days`, `allowed_methods`, toleransi, `geofence`, rincian `fixed`/`shifts`/`flexi`), banner catatan peninjauan/peringatan, dan tombol **Buka di Form Kebijakan**.
- **Integrasi Halaman Kebijakan (`resources/js/pages/tenant/attendance/policies/index.tsx`):** Mendeteksi draf kebijakan masuk dari Command Bar (baik lintas halaman via Inertia maupun saat sudah berada di `/policies`), mengisi seluruh field `policyForm` secara otomatis, membuka dialog **Tambah Kebijakan Presensi**, dan menampilkan banner ringkasan beserta daftar peringatan peninjauan sebelum admin menekan simpan.

#### Ditambah — Langkah 14.2: `TextToPolicyService` (Draft Generator Kebijakan Presensi)

**Verifikasi:** `php artisan test --parallel --processes=4` -> **239 passed (2630 assertions)** (`78.35 detik`); `./vendor/bin/pint --test` & `./vendor/bin/phpstan analyse` (berkas Langkah 14.2) -> **0 error**; `npm run build` (`vp build`) -> **2423 modul (0 error)**; `npx tsc --noEmit` -> **0 error**.

- **Service Draft Generator & Normalisasi Skema (`app/Services/AI/TextToPolicyService.php`, `app/Services/AI/Drivers/MockAiDriver.php`):**
    - `TextToPolicyService` mengubah instruksi bahasa natural menjadi draf kebijakan presensi terstruktur (`name`, `code`, `description`, `unit_id`, `target_position`, `work_pattern`, `priority`, `is_default`, `is_active`, dan `rules_json` lengkap termasuk `timezone`, `allowed_methods`, `working_days`, toleransi harian/bulanan, `geofence`, `allowed_ips`, serta aturan khusus `fixed`/`shifts`/`flexi`) tanpa menyimpan ke `att_policies`.
    - Memvalidasi langsung hasil normalisasi terhadap seluruh aturan `StorePolicyRequest`, menonaktifkan `geofence.enabled` dengan peringatan eksplisit apabila koordinat belum disebutkan, menyelesaikan bentrok kode kebijakan eksisting secara otomatis, memverifikasi `unit_id` terhadap unit aktif tenant, serta mencatat jejak ke `AuditTrailService` dan `sys_ai_usage_logs` (`feature = policy_draft`).
    - Memperluas `MockAiDriver` untuk menghasilkan payload deterministik `policy_draft` pada pola `fixed`, `shift` (termasuk `crosses_midnight`), dan `flexi`.
- **FormRequest, Thin Controller & Route 1-Level (`CommandPolicyDraftRequest.php`, `CommandBarController.php`, `routes/tenant/ai.php`):** Menambahkan endpoint `POST /ai/command/policy-draft` (`tenant.ai.command.policy-draft`) berproteksi ganda `permission:ai.command_bar.use` + `permission:policies.create` dengan penanganan `429` (kuota habis) dan `422` (validasi/AI error).
- **Unit & Feature Tests (`tests/Unit/AI/TextToPolicyServiceTest.php`, `tests/Feature/AI/TextToPolicyCommandBarTest.php`):** Menguji normalisasi dan validasi `StorePolicyRequest` untuk pola `fixed`/`shift`/`flexi`, alias zona waktu (`WIB`/`WITA`/`WIT`), peringatan geofence & bentrok kode, isolasi domain Central (`404`), proteksi ganda permission (`403`), jaminan non-persisten saat generate draf serta kompatibilitas langsung untuk disimpan via `POST /policies`, dan penegakan kuota AI (`429`).

#### Ditambah — Langkah 14.1: Tenant-Isolated Read-Only `TextToQueryService`

**Verifikasi:** `php artisan test --parallel --processes=4` -> **233 passed (2569 assertions)** (`86.32 detik`); `./vendor/bin/pint --test` & `./vendor/bin/phpstan analyse` (berkas Langkah 14.1) -> **0 error**; `npx tsc --noEmit` -> **0 error**; `npm run build` (`vp build`) -> **2423 modul (0 error)**.

- **Validator SQL Read-Only & Service Text-to-Query (`app/Services/AI/ReadOnlySqlValidator.php`, `TextToQueryService.php`, `Exceptions/InvalidAiSqlException.php`, `Drivers/MockAiDriver.php`):**
    - `ReadOnlySqlValidator` menegakkan whitelist ketat: hanya 1 statement `SELECT`, menolak komentar SQL (`--`, `/*`, `#`), multi-statement, DDL/DML/locking read, akses lintas skema/database, tabel terlarang (`users`, `sys_*`, `rbac_*`, `auth_*`, `kiosk_*`, `log_*`, `sqlite_*`, `information_schema`), serta kolom sensitif (`device_fingerprint`, `offline_payload_signature`, `password`, `token_hash`, `totp_secret`), dan membatasi hasil maksimal `100` baris (`LIMIT 100`).
    - `TextToQueryService` menyusun prompt skema 6 tabel tenant terwhitelist (`org_units`, `org_members`, `att_attendances`, `att_policies`, `att_leave_requests`, `att_overtime_requests`), memvalidasi SQL hasil AI melalui `ReadOnlySqlValidator`, mengeksekusinya khusus pada koneksi `tenant`, merangkum hasil, serta mencatat eksekusi ke `AuditTrailService`.
- **FormRequest, Thin Controller & Route 1-Level (`CommandQueryRequest.php`, `CommandBarController.php`, `routes/tenant/ai.php`, `AuditTrailService.php`):** Menambahkan endpoint `POST /ai/command/query` (`tenant.ai.command.query`) berproteksi `permission:ai.command_bar.use` dengan penanganan error `429` (kuota habis) dan `422` (SQL tidak valid).
- **Unit & Feature Tests (`tests/Unit/AI/ReadOnlySqlValidatorTest.php`, `tests/Feature/AI/TextToQueryCommandBarTest.php`):** Menguji 21 pola serangan SQL berbahaya (mutasi, multi-statement, komentar, akses tabel/kolom terlarang), isolasi domain Central (`404`), proteksi `permission:ai.command_bar.use` (`403`), isolasi database antar tenant, pencatatan audit trail & log Central DB, serta penolakan kuota habis (`429`).

#### Ditambah — Langkah 13.2: UI Auto-Fill OCR & Validasi Surat di Form Izin & Kotak Persetujuan (Selesai Milestone 13)

**Verifikasi:** `php artisan test --parallel --processes=4` -> **209 passed (2518 assertions)** (`83.23 detik`); `./vendor/bin/pint --test` & `./vendor/bin/phpstan analyse` -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (124 file)**; `npx tsc --noEmit` -> **0 error**; `npm run build` (`vp build`) -> **2423 modul (0 error)**.

- **Tipe & Komponen OCR Reusabel (`resources/js/types/workflow.ts`, `resources/js/components/attendance/leave-ocr-summary.tsx`):** Menambahkan tipe ketat `LeaveOcrDocumentType` & `LeaveOcrPayload`, badge status validasi (`OCR Tervalidasi`, `Tanggal Surat Tidak Cocok`, `OCR Belum Tersedia`, `Ada Lampiran`), serta kartu rincian metadata surat (jenis dokumen, nomor surat, penerbit, tanggal pada surat `tabular-nums`, nama, keyakinan OCR) lengkap dengan tombol **Pratinjau** dan **Unduh Lampiran** berbasis Wayfinder.
- **Form Pengajuan Izin & Auto-Fill OCR (`resources/js/pages/tenant/attendance/leave-requests/index.tsx`):**
    - Menambahkan unggahan berkas lampiran (`jpg`, `jpeg`, `png`, `webp`, `pdf`, maks 5 MB) dengan `forceFormData`, tombol **Pindai Surat (AI OCR)** ke `POST /leave-requests/ocr-preview` (dengan state loading/error inline), auto-fill otomatis `request_type`, `start_date`, `end_date`, dan `reason`, serta banner peringatan reaktif saat tanggal pengajuan tidak cocok dengan tanggal surat (lengkap dengan aksi **Sesuaikan ke Surat**).
    - Menampilkan status validasi OCR pada kartu riwayat pengajuan dan panel detail lampiran di dialog **Jejak Persetujuan**.
- **Kotak Persetujuan Verifikator (`resources/js/pages/tenant/workflow/approvals/index.tsx`):** Menampilkan badge status validasi OCR di tabel desktop & kartu mobile serta kartu rincian OCR + tautan pratinjau/unduh lampiran di dialog **Tinjau Pengajuan**.
- **Pembaruan Konfigurasi & Diagnostik AI (`config/ai.php`, `AiGatewayService.php`, `GeminiAiDriver.php`, `OpenAiCompatibleAiDriver.php`):** Memperbarui model default Gemini ke `gemini-3.5-flash-lite`, menormalisasi case `AI_DRIVER`, serta meneruskan `error.message` dari API eksternal agar diagnostik kegagalan lebih informatif; diperkuat dengan assertion Inertia pada `tests/Feature/AI/LeaveDocumentOcrTest.php`.

#### Ditambah — Langkah 13.1: Upload Lampiran Surat, Service OCR & Queued Job

**Verifikasi:** `php artisan test --parallel --processes=4` -> **209 passed (2482 assertions)** (`93.27 detik`); `./vendor/bin/pint --test` & `./vendor/bin/phpstan analyse` (berkas Langkah 13.1) -> **0 error**; `npx tsc --noEmit` -> **0 error**; `npm run build` (`vp build`) -> **2422 modul (0 error)**.

- **OOP Service OCR & Queued Job (`app/Services/AI/DocumentOcrService.php`, `app/Jobs/AI/ProcessLeaveDocumentOcrJob.php`, `app/Services/AI/Drivers/MockAiDriver.php`):**
    - Menyimpan lampiran surat (`jpg`, `jpeg`, `png`, `webp`, `pdf`, maks 5 MB) ke tenant-isolated storage disk (`leave-attachments/{YYYY}/{MM}/{member_id}/...`).
    - Mengekstrak `document_type`, `suggested_request_type`, `document_number`, `issuer_name`, `extracted_start_date`, `extracted_end_date`, `patient_or_employee_name`, `summary_reason`, `confidence`, serta menghitung `date_mismatch` dan `date_mismatch_reason` terhadap rentang tanggal pengajuan.
    - Menambahkan queued job `ProcessLeaveDocumentOcrJob` berkesadaran konteks `stancl/tenancy` untuk mengisi `att_leave_requests.ocr_payload` secara asinkron (dengan degradasi aman bila kuota AI habis).
- **FormRequest, Thin Controller, Service & Routes (`StoreLeaveRequestRequest.php`, `OcrPreviewRequest.php`, `LeaveRequestController.php`, `ApprovalExecutionService.php`, `routes/tenant/attendance.php`):**
    - Memperbarui `StoreLeaveRequestRequest` & `ApprovalExecutionService::submitLeaveRequest()` agar mendukung unggahan `attachment` ke `att_leave_requests.attachment_path`, membersihkan berkas jika transaksi gagal, dan men-dispatch `ProcessLeaveDocumentOcrJob` (`afterCommit()`).
    - Menambahkan endpoint pratinjau langsung `POST /leave-requests/ocr-preview` (`permission:leaves.create`) untuk auto-fill sebelum pengajuan dikirim, serta endpoint unduh/pratinjau aman `GET /leave-requests/{leaveRequest}/attachment` (`permission:leaves.view|approvals.view`) yang memverifikasi otorisasi pemohon/atasan/verifikator via `canMemberAccessLeaveAttachment()`.
    - Memaparkan `has_attachment`, `attachment_name`, dan `ocr_payload` pada `formatLeaveRequest()` untuk halaman pengajuan izin maupun kotak persetujuan.
- **Unit & Feature Tests (`tests/Unit/AI/DocumentOcrDateValidationTest.php`, `tests/Feature/AI/LeaveDocumentOcrTest.php`):** Menguji deteksi ketidaksesuaian tanggal surat, pratinjau OCR (`mock` & `429` kuota habis), unggahan lampiran terisolasi antar tenant, dispatch & eksekusi worker `ProcessLeaveDocumentOcrJob`, serta kontrol akses unduhan lampiran (`200` pemohon/atasan, `403` pegawai lain, `404` lintas tenant).

### 2026-12-10

#### Ditambah — Langkah 12.2: UI Skor Fraud & Tinjauan Admin pada Laporan Kehadiran (Selesai Milestone 12)

**Verifikasi:** `php artisan test --parallel --processes=4` -> **206 passed (2437 assertions)** (`83.38 detik`); `./vendor/bin/pint --test` & `./vendor/bin/phpstan analyse` (berkas Langkah 12.2) -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (123 file)**; `npx tsc --noEmit` -> **0 error**; `npm run build` (`vp build`) -> **2422 modul (0 error)**.

- **FormRequest, Thin Controller, Service & Routes (`ReviewFraudAssessmentRequest.php`, `FraudAssessmentController.php`, `AttendanceFraudScoringService.php`, `AuditTrailService.php`, `routes/tenant/attendance.php`):**
    - Menambahkan endpoint 1-level `GET /attendance/fraud-assessments` (`tenant.attendance.fraud-assessments.index`) dan `POST /attendance/fraud-assessments/{assessment}/review` (`tenant.attendance.fraud-assessments.review`) berproteksi `permission:attendance.override`.
    - Menambahkan `listAssessments()` dan `reviewAssessment()` pada `AttendanceFraudScoringService` untuk memperbarui `review_status` (`confirmed_fraud` / `false_positive`), `reviewed_by_member_id`, `reviewed_at`, dan `review_notes` secara transaksional sekaligus mencatat perubahan `before`/`after` ke `AuditTrailService`.
- **Laporan Kehadiran & UI Tinjauan Fraud (`AttendanceReportService.php`, `resources/js/types/attendance.ts`, `resources/js/components/attendance/fraud-assessment-dialog.tsx`, `resources/js/pages/tenant/attendance/reports/index.tsx`):**
    - Menambahkan kolom kustom & default `Skor Risiko` (`fraud_score`) ke tabel laporan kehadiran dan ekspor CSV/PDF beserta payload `fraud_assessment`.
    - Menampilkan badge skor risiko (`tabular-nums`, level `Rendah`/`Sedang`/`Tinggi`/`Kritis`) dan status tinjauan pada tabel laporan, serta dialog rincian 4 sinyal kecurangan (pola jam mekanis, anomali lokasi, keseragaman liveness, analisis visual) dengan aksi **Konfirmasi Pelanggaran** dan **Tandai False Positive** menggunakan Wayfinder.
- **Feature Tests (`tests/Feature/AI/FraudAssessmentReviewTest.php`):** Menguji isolasi domain, proteksi permission `attendance.override`, validasi FormRequest, perubahan `review_status` via Inertia maupun JSON, pemaparan data fraud pada `/attendance/reports`, serta pencatatan audit trail `before`/`after`.

#### Ditambah — Langkah 12.1: Migrasi `att_fraud_assessments`, Service & Queued Job AI Fraud Scoring

**Verifikasi:** `php artisan test --parallel --processes=4` -> **204 passed (2390 assertions)** (`124.86 detik`); `./vendor/bin/pint --test` & `./vendor/bin/phpstan analyse` (berkas Langkah 12.1) -> **0 error**; `npx tsc --noEmit` -> **0 error**; `npm run build` (`vp build`) -> **2420 modul (0 error)**.

- **Migrasi Tenant DB & Model (`database/migrations/tenant/2026_12_10_000001_create_att_fraud_assessments_table.php`, `app/Models/AttendanceFraudAssessment.php`, `app/Models/Attendance.php`):** Menambahkan tabel tenant `att_fraud_assessments` (`attendance_id` unik, `member_id`, `risk_score`, `risk_level`, `signals_json`, `model_name`, `analyzed_at`, `review_status`, `reviewed_by_member_id`, `reviewed_at`, `review_notes`) tanpa `CentralConnection` beserta helper pemetaan ambang risiko `resolveRiskLevel()` dan relasi `Attendance::fraudAssessment()`.
- **OOP Service Fraud Scoring (`app/Services/AI/AttendanceFraudScoringService.php`, `app/Services/AI/Drivers/MockAiDriver.php`):** Menggabungkan sinyal heuristik (keteraturan jam check-in mekanis berulang, anomali lokasi/integritas, keseragaman/durasi liveness terlalu cepat) dan analisis AI Vision opsional atas swafoto pada tenant disk (`screen_moire` & `scene_mismatch`) via `AiGatewayService`, melakukan _fallback_ heuristik aman bila kuota AI habis, menyimpan hasil ke `att_fraud_assessments`, serta memperbarui `att_attendances.fraud_score` tanpa mengganggu audit trail check-in.
- **Queued Job & Dispatch Otomatis (`app/Jobs/AI/AnalyzeAttendanceFraudJob.php`, `app/Services/Attendance/AttendanceCheckInService.php`):** Menambahkan queued job berkesadaran konteks `stancl/tenancy` (menginisialisasi ulang tenant dari `tenantId` saat dijalankan oleh worker terpisah) yang di-dispatch `afterCommit()` saat check-in, check-out, maupun sinkronisasi offline melalui `OfflineAttendanceSyncService`.
- **Unit & Feature Tests (`tests/Unit/AI/AttendanceFraudAssessmentModelTest.php`, `tests/Feature/AI/AttendanceFraudScoringTest.php`):** Menguji pemetaan level risiko, dispatch job (`Queue::fake`) untuk check-in/check-out/offline sync, eksekusi sinkron driver `mock` + pencatatan log ke Central DB, eskalasi skor kritis dari gabungan sinyal heuristik + vision, serta degradasi aman ke `heuristic-only` saat kuota AI habis.

#### Ditambah — Langkah 11.2: Aktivasi Standalone Permission `leave.approve_all_units` (Selesai Milestone 11)

**Verifikasi:** `php artisan test --parallel --processes=4` -> **199 passed (2349 assertions)** (`129.31 detik`); `./vendor/bin/pint --test` & `./vendor/bin/phpstan analyse` (berkas Langkah 11.2) -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (122 file)**; `npx tsc --noEmit` -> **0 error**; `npm run build` (`vp build`) -> **2420 modul (0 error)**.

- **Otorisasi Lintas Unit & Inbox Persetujuan (`app/Services/Workflow/ApprovalExecutionService.php`, `resources/js/types/workflow.ts`):**
    - Menambahkan konstanta `APPROVE_ALL_UNITS_PERMISSION = 'leave.approve_all_units'` dan helper `memberCanApproveAllUnits()` menggunakan evaluasi permission Spatie pada akun `User` tenant-aware.
    - Memperbarui `canMemberActOnApproval()` agar verifikator/pegawai yang memiliki izin `leave.approve_all_units` dapat memproses langkah aktif (`current_step`) pengajuan izin/cuti (`LeaveRequest`) lintas semua unit dengan flag `via_all_units_permission = true`, sembari tetap memblokir _self-approval_, pengajuan non-pending, dan lompatan urutan step.
    - Memperbarui `getInboxData()` untuk menyelesaikan izin `leave.approve_all_units` sekali per pemuatan inbox (mencegah query berulang), menyertakan `current_member.can_approve_all_units` serta `via_all_units_permission` pada setiap item antrean.
- **Penyelarasan Default Role Seeder (`database/seeders/TenantRolesAndPermissionsSeeder.php`):** Memastikan peran bawaan `verifier` tetap terbatas pada lingkup unit dan delegasi aktif sesuai PRD §3.1, sementara `leave.approve_all_units` tetap diberikan ke `superadmin_saas` dan `admin_tenant` serta dapat ditugaskan secara eksplisit ke peran kustom/verifikator lintas unit.
- **Feature Tests (`tests/Feature/Workflow/ApprovalExecutionTest.php`):** Menambahkan pengujian end-to-end pemrosesan persetujuan izin/cuti lintas unit bagi pemegang `leave.approve_all_units`, penolakan untuk verifikator biasa tanpa izin tersebut, penegakan urutan `current_step`, serta pemblokiran _self-approval_.

#### Ditambah — Langkah 11.1: Konfigurasi AI Gateway, Kuota Token & Logging (`sys_ai_*`)

**Verifikasi:** `php artisan test --parallel --processes=4` -> **198 passed (2298 assertions)** (`72.70 detik`); `./vendor/bin/pint --test` (berkas Langkah 11.1) -> **0 error**; `./vendor/bin/phpstan analyse` (berkas Langkah 11.1) -> **0 error** (`4` error pra-eksis pada `SendOtpRequest`, `VerifyOtpRequest`, `OtpCodeNotification`); `npx tsc --noEmit` -> **0 error**; `npm run build` (`vp build`) -> **2420 modul (0 error)**.

- **Konfigurasi AI (`config/ai.php`, `phpunit.xml`):** Menambahkan abstraksi driver `gemini`, `openai_compatible`, dan `mock` deterministik (aktif default pada lingkungan pengujian via `AI_DRIVER=mock`), batas kuota token bulanan default (`500000`), timeout HTTP, serta daftar fitur terdaftar (`fraud_scoring`, `ocr_document`, `command_bar`, `policy_draft`).
- **Migrasi Central DB & Model (`database/migrations/2026_12_10_000001_create_sys_ai_quotas_table.php`, `2026_12_10_000002_create_sys_ai_usage_logs_table.php`, `app/Models/AiQuota.php`, `app/Models/AiUsageLog.php`, `app/Models/Tenant.php`):** Menambahkan tabel Central DB `sys_ai_quotas` (`tenant_id`, `period_month`, `monthly_token_limit`, `tokens_used`, `is_enabled`) dan `sys_ai_usage_logs` (`tenant_id`, `user_id`, `feature`, `model`, `prompt_tokens`, `completion_tokens`, `latency_ms`, `status`, `error_message`) menggunakan trait `CentralConnection`.
- **OOP Service Layer & Driver AI (`app/Services/AI/AiGatewayService.php`, `Contracts/AiDriverInterface.php`, `Data/AiResponse.php`, `Drivers/*`, `Exceptions/*`):** Mengimplementasikan `AiGatewayService` dengan pemeriksaan kuota per tenant & periode bulan, pencatatan atomik pemakaian token (`increment('tokens_used')`) dan log ke Central DB untuk status `success`, `failed`, maupun `quota_exceeded`, serta metode `generateText()`, `generateJson()` (dengan validasi schema `required`), dan `analyzeVision()`.
- **Unit & Feature Tests (`tests/Unit/AI/AiGatewayDriverTest.php`, `tests/Feature/AI/AiGatewayQuotaAndLoggingTest.php`):** Menguji resolusi driver (`mock`, `gemini`, `openai_compatible`), respons deterministik & HTTP fake, penegakan kuota per tenant, pencatatan log ke Central DB dari dalam konteks tenant, validasi schema JSON, dan isolasi kuota antar tenant.

## [Unreleased] — Fase 2: Smart Integrity, Offline-First & Mode Kiosk

### 2026-12-08

#### Ditambah — Modul Pengajuan Koreksi Presensi Pegawai (`att_correction_requests`)

**Verifikasi:** `php artisan test --parallel --processes=4` -> **190 passed (2242 assertions)** (`161.55 detik`); `docker exec presentify-app php artisan tenants:migrate --force` & `tenants:seed --class=TenantMenuSeeder --force` -> **2 tenant Docker termigrasi & terseeding**; `./vendor/bin/phpstan analyse` & `./vendor/bin/pint` (berkas modul Koreksi Presensi) -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (122 file)**; `npx tsc --noEmit` -> **0 error**; `npm run build` (`vp build`) -> **2420 modul (0 error)**.

- **Migrasi & Model (`database/migrations/tenant/2026_12_08_000002_create_att_correction_requests_table.php`, `app/Models/AttendanceCorrectionRequest.php`, `app/Services/Audit/AuditTrailService.php`):** Menambahkan tabel tenant `att_correction_requests` (`attendance_date`, `correction_type` [`missed_check_in` | `missed_check_out` | `time_adjustment` | `status_correction`], `requested_check_in_time`, `requested_check_out_time`, `requested_status`, `attendance_id`, `status`, `current_step`) terhubung ke alur `Workflow::TARGET_ATTENDANCE_CORRECTION`.
- **Integrasi Workflow Persetujuan & Eksekusi Pasca-Approval (`app/Services/Workflow/ApprovalExecutionService.php`, `ApprovalInboxController.php`):**
    - `submitCorrectionRequest()`, `cancelCorrectionRequest()`, dan `getCorrectionWorkspaceData()` mengirim pengajuan pegawai ke alur `attendance_correction` (tanpa mengubah `att_attendances` selama masih `pending`).
    - Setelah seluruh langkah persetujuan disetujui di kotak **Persetujuan** (`/approvals`, mendukung filter `request_type=attendance_correction`), sistem otomatis menerapkan koreksi via `AttendanceOverrideService::override()` sehingga durasi kerja/telat dihitung ulang dan jejak audit `before`/`after` tercatat lengkap (sementara tombol **Koreksi Manual** admin berizin `attendance.override` tetap instan).
- **Controller, Routes, Menu & UI React (`AttendanceCorrectionController.php`, `StoreCorrectionRequestRequest.php`, `routes/tenant/attendance.php`, `TenantMenuSeeder.php`, `resources/js/pages/tenant/attendance/correction-requests/index.tsx`, `approvals/index.tsx`):** Menambahkan menu `Koreksi Presensi` (`/attendance-corrections`, izin `attendance_corrections.*`), form pengajuan koreksi pegawai, pembatalan, serta feature test end-to-end (`tests/Feature/Attendance/AttendanceCorrectionRequestTest.php`).

#### Ditambah — Modul Pengajuan & Persetujuan Lembur (`att_overtime_requests`)

**Verifikasi:** `php artisan test --parallel --processes=4` -> **189 passed (2209 assertions)** (`133.96 detik`); `docker exec presentify-app php artisan tenants:migrate --force` & `tenants:seed --class=TenantMenuSeeder --force` -> **2 tenant Docker termigrasi & terseeding**; `./vendor/bin/phpstan analyse` & `./vendor/bin/pint` (berkas modul Lembur) -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (121 file)**; `npx tsc --noEmit` -> **0 error**; `npm run build` (`vp build`) -> **2418 modul (0 error)**.

- **Migrasi & Model (`database/migrations/tenant/2026_12_08_000001_create_att_overtime_requests_table.php`, `app/Models/OvertimeRequest.php`, `app/Models/Workflow.php`, `app/Services/Audit/AuditTrailService.php`):** Menambahkan tabel tenant `att_overtime_requests` (`overtime_date`, `start_time`, `end_time`, `duration_minutes`, `approved_minutes`, `overtime_type` [`workday` | `weekend` | `holiday`], `attendance_id`, `status`, `current_step`) serta target workflow baru `Workflow::TARGET_OVERTIME_REQUEST` (`overtime_request`).
- **Workflow Approval Terpadu & Laporan (`app/Services/Workflow/ApprovalExecutionService.php`, `WorkflowDefinitionService.php`, `ApprovalInboxController.php`, `AttendanceReportService.php`):**
    - `submitOvertimeRequest()`, `cancelOvertimeRequest()`, dan `getOvertimeWorkspaceData()` mendukung lintas tengah malam, validasi durasi (`15`–`720` menit), resolusi alur `overtime_request` (fallback ke `leave_request`), serta sinkronisasi otomatis lembur disetujui ke `att_attendances.integrity_flags['overtime_approval']`.
    - Kotak **Persetujuan** (`/approvals`) kini menampilkan dan memproses pengajuan lembur secara terpadu (mendukung filter `request_type=overtime`, persetujuan berjenjang, dan delegasi Plt.).
    - Menambahkan kolom kustom `Lembur (Menit)` (`overtime_minutes`) pada **Laporan Kehadiran Kustom** beserta ekspor CSV/PDF.
- **Controller, Routes, Menu & UI React (`OvertimeRequestController.php`, `StoreOvertimeRequestRequest.php`, `routes/tenant/attendance.php`, `TenantMenuSeeder.php`, `resources/js/pages/tenant/attendance/overtime-requests/index.tsx`, `approvals/index.tsx`, `reports/index.tsx`):** Menambahkan menu `Pengajuan Lembur` (`/overtime-requests`, izin `overtimes.*`), dialog pengajuan dengan kalkulasi durasi real-time, pembatalan, serta feature test end-to-end (`tests/Feature/Attendance/OvertimeRequestTest.php`).

### 2026-12-07

#### Ditambah — Langkah 10.3: UI Mode Kiosk Fullscreen & Panel Manajemen Kiosk Admin (Selesai Milestone 10 & Fase 2)

**Verifikasi:** `php artisan test --parallel --processes=4` -> **187 passed (2163 assertions)** (`82.21 detik`); `docker exec presentify-app php artisan tenants:seed --class=TenantMenuSeeder --force` -> **2 tenant terseeding**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (117 file)**; `npx tsc --noEmit` -> **0 error**; `npm run build` (`vp build`) -> **2412 modul (0 error)**; `./vendor/bin/phpstan analyse` & `./vendor/bin/pint` (berkas Langkah 10.3) -> **0 error**.

- **Routes 1-Level, FormRequest & Thin Controller (`routes/tenant/kiosk.php`, `app/Http/Controllers/Tenant/Kiosk/KioskManagementController.php`, `KioskDisplayController.php`, `app/Http/Requests/Tenant/Kiosk/*`):**
    - Panel admin berproteksi `permission:kiosk.manage`: `GET /kiosk`, `POST /kiosk/devices`, `PATCH /kiosk/devices/{kioskDevice}`, `POST /kiosk/devices/{kioskDevice}/pairing-code`, dan `POST /kiosk/devices/{kioskDevice}/revoke`.
    - Alur anjungan fullscreen: `GET/POST /kiosk/pair` (klaim kode 6 digit & simpan cookie `HttpOnly` `kiosk_token`), `POST /kiosk/unpair`, `GET /kiosk/display` (`kiosk.token:kiosk.qr.display`), `GET /kiosk/qr-token`, dan `POST /kiosk/scan` (`kiosk.token:kiosk.scan`).
- **QR SVG Dinamis & Mode Pemindaian Bergantian (`app/Services/Kiosk/KioskQrService.php`, `KioskManagementService.php`, `AttendanceCheckInService.php`, `EnsureValidKioskToken.php`):**
    - Menambahkan rendering vektor QR SVG (`qr_svg`) via `bacon/bacon-qr-code` pada `KioskQrService::generateQrToken()`.
    - Menambahkan `KioskManagementService::recordSharedKioskScan()` untuk mencatat check-in/out bergantian lewat NIP atau email pegawai pada anjungan bersama dengan melewati ikatan perangkat pribadi (`skipDeviceBinding: true`) dan tetap mencatat metode `qr_kiosk`.
    - Mengarahkan browser tak terotorisasi pada `/kiosk/display` otomatis ke `/kiosk/pair` sembari menghapus cookie kedaluwarsa (request JSON tetap merespons `401`).
- **Frontend React Admin & Anjungan Fullscreen (`resources/js/pages/tenant/kiosk/index.tsx`, `pair.tsx`, `display.tsx`, `resources/js/app.tsx`, `resources/js/lib/rbac-icons.ts`):**
    - Panel Admin (`index.tsx`): daftar perangkat kiosk, ringkasan status, dialog tambah/edit perangkat (interval rotasi `15–30` detik & unit), modal kode pairing 6 digit dengan salin cepat, indikator heartbeat (`Online`/`Idle`/`Belum aktif`), serta konfirmasi cabut akses (_revoke_).
    - Layar Pairing (`pair.tsx`) & Layar Anjungan Fullscreen (`display.tsx`) tanpa sidebar: branding white-label instansi, input kode 6 digit, QR TOTP dinamis + progress bar hitung mundur rotasi otomatis, tombol layar penuh, serta panel pemindaian bergantian (Otomatis / Check-In / Check-Out) dengan riwayat sesi anjungan.
- **Menu Seeder & Feature Tests (`database/seeders/TenantMenuSeeder.php`, `tests/Feature/Kiosk/KioskManagementAndDisplayTest.php`):** Menambahkan menu `Mode Kiosk` (`/kiosk`, izin `kiosk.manage`) di bawah grup `Pengaturan` serta menguji proteksi permission, CRUD perangkat, pairing layar, tampilan SVG QR, dan pemindaian bergantian.

#### Ditambah — Langkah 10.2: Dynamic TOTP QR Generator & Validator

**Verifikasi:** `php artisan test --parallel --processes=4` -> **185 passed (2090 assertions)** (`51.46 detik`); `./vendor/bin/phpstan analyse` & `./vendor/bin/pint --test` (berkas Langkah 10.2) -> **0 error**; `npm run build` (`vp build`) -> **2406 modul (0 error)**; `npx tsc --noEmit` -> **0 error**.

- **OOP Service TOTP QR (`app/Services/Kiosk/KioskQrService.php`):**
    - `generateQrToken()` menghasilkan payload QR TOTP dinamis (`PKR1.{device_id}.{window}.{8-digit-HMAC-SHA256}`) berbasis `totp_secret` & jendela waktu `rotation_seconds` (`15–30` detik, default `20` detik) lengkap dengan `remaining_seconds` hitung mundur dan `expires_at`.
    - `validateQrToken()` / `validateQrTokenForDevice()` memvalidasi format payload, status aktif perangkat kiosk, toleransi _clock drift_ `±1` jendela waktu, serta kesesuaian HMAC-SHA256 secara _constant-time_ (`hash_equals`) untuk menolak QR kedaluwarsa/screenshot maupun payload yang dimodifikasi.
- **Thin Controller & Route Kiosk 1-Level (`app/Http/Controllers/Tenant/Kiosk/KioskQrController.php`, `routes/tenant/kiosk.php`):** Menambahkan endpoint `GET /kiosk/qr-token` (`tenant.kiosk.qr-token`) berproteksi middleware `kiosk.token:kiosk.qr.display` dengan header `Cache-Control: no-store, no-cache, must-revalidate, max-age=0`.
- **Integrasi Presensi `qr_kiosk` (`app/Http/Requests/Tenant/Attendance/AttendanceCaptureRequest.php`, `app/Services/Attendance/AttendanceCheckInService.php`):** Menerima parameter `kiosk_qr_token`, memvalidasinya lewat `KioskQrService` saat metode `qr_kiosk` dipilih pada `checkIn()` maupun `checkOut()`, mencatat `check_in_method`/`check_out_method = 'qr_kiosk'`, dan menyimpan metadata perangkat kiosk terverifikasi ke `integrity_flags['kiosk']`.
- **Unit & Feature Tests (`tests/Unit/Kiosk/KioskQrServiceTest.php`, `tests/Feature/Kiosk/KioskQrAttendanceTest.php`):** Menguji rotasi token per jendela waktu, akurasi hitung mundur `remaining_seconds`, toleransi `±1` window, penolakan token kedaluwarsa/palsu/malformed, otorisasi `GET /kiosk/qr-token`, serta pencatatan check-in & check-out metode `qr_kiosk`.

#### Ditambah — Langkah 10.1: Migrasi & Pairing Perangkat Kiosk (`kiosk_*`)

**Verifikasi:** `php artisan test --parallel --processes=4` -> **181 passed (2042 assertions)** (`145.74 detik`); `docker exec presentify-app php artisan tenants:migrate --force` -> **2 tenant termigrasi**; `./vendor/bin/phpstan analyse` & `./vendor/bin/pint --test` (berkas Langkah 10.1) -> **0 error**; `npx tsc --noEmit` -> **0 error**; `npm run build` (`vp build`) -> **2406 modul (0 error)**.

- **Migrasi & Model Tenant DB (`database/migrations/tenant/2026_12_07_000001_create_kiosk_tables.php`, `app/Models/KioskDevice.php`, `app/Models/KioskPairingCode.php`):**
    - Membuat tabel `kiosk_devices` (`id` ULID, `name`, `unit_id`, `token_hash` SHA-256 unique, `totp_secret`, `rotation_seconds` default `20`, `is_active`, `paired_at`, `last_heartbeat_at`) dan `kiosk_pairing_codes` (`code_hash` SHA-256 unique, `kiosk_device_id`, `expires_at`, `used_at`, `created_by_member_id`).
    - Menambahkan redaksi otomatis `totp_secret` & `code_hash` serta label entitas `KioskDevice` di `app/Services/Audit/AuditTrailService.php`.
- **OOP Service Pairing (`app/Services/Kiosk/KioskPairingService.php`):**
    - `createDevice()` mendaftarkan anjungan dengan validasi interval rotasi QR (`15–30` detik) & pembuatan `totp_secret` kriptografis.
    - `generatePairingCode()` menghasilkan kode pairing 6 digit acak tersimpan sebagai hash SHA-256 dengan TTL `10` menit serta menginvalidasi kode aktif sebelumnya milik perangkat yang sama.
    - `claimPairingCode()` menukar kode 6 digit valid secara atomik (`lockForUpdate`) menjadi _scoped kiosk token_ (`ksk_*`) ter-hash SHA-256 berizin terbatas `['kiosk.qr.display', 'kiosk.scan']`, serta menolak kode kedaluwarsa, terpakai, atau perangkat nonaktif.
    - `authenticateToken()` memverifikasi token kiosk aktif dengan pembaruan `last_heartbeat_at` ter-throttle (`30` detik) dan `revokeDevice()` mencabut token serta kode pairing aktif secara langsung.
- **Middleware Scoped Token (`app/Http/Middleware/Tenant/EnsureValidKioskToken.php`, `bootstrap/app.php`):** Mendaftarkan alias middleware `kiosk.token` yang membaca token dari `Authorization: Bearer`, header `X-Kiosk-Token`, atau cookie `kiosk_token`, mengembalikan `401` bila token tidak valid/dicabut, dan `403` bila route meminta scope di luar `kiosk.qr.display` & `kiosk.scan`.
- **Feature Tests (`tests/Feature/Kiosk/KioskPairingTest.php`):** Menguji pembuatan kode pairing 6 digit ber-TTL 10 menit, invalidasi kode lama, klaim kode valid menjadi token SHA-256, penolakan kode kedaluwarsa/terpakai/malformed, pembatasan scope middleware `kiosk.token`, serta pencabutan akses perangkat.

#### Ditambah — Langkah 9.3: Auto-Sync Manager & UI Status Antrean Offline (Selesai Milestone 9)

**Verifikasi:** `php artisan test --parallel --processes=4` -> **178 passed (2011 assertions)** (`55.23 detik`); `npm run build` (`vp build`) -> **2406 modul (0 error)**; `npx tsc --noEmit` -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (114 file)**; tidak ada berkas PHP yang diubah (`./vendor/bin/phpstan analyse` & `./vendor/bin/pint --test` hanya menandai temuan pra-eksisting di modul `Auth\Otp*` dan pengujian `Auth`/`Dashboard`/`Settings` di luar Langkah 9.3).

- **Auto-Sync React Hook (`resources/js/hooks/use-offline-sync.ts`):**
    - Memantau event koneksi browser (`online` / `offline`) serta event `presentify:offline-queue-updated` dari IndexedDB (`listOfflineQueue`).
    - Menjalankan sinkronisasi batch otomatis (maksimal 50 item per request) ke endpoint `POST /attendance/offline-sync` via Laravel Wayfinder dengan header `X-XSRF-TOKEN` dan pemulihan cookie CSRF otomatis bila respons `419`.
    - Menerapkan retry _exponential backoff_ (`2` detik hingga `60` detik, maksimal `5` percobaan otomatis) ketika jaringan atau server gagal merespons tanpa membanjiri permintaan saat perangkat offline.
    - Menghapus item berstatus `synced` / `duplicate` dari IndexedDB (`removeOfflineQueueItem`), menandai item `rejected` menjadi status `failed` beserta detail error per item (`updateOfflineQueueItemStatus`), serta menyediakan aksi `syncNow`, `retryItem`, `removeItem`, dan `reportConnectionLost`.
- **Komponen Status Koneksi & Banner Antrean (`resources/js/components/attendance/offline-sync-banner.tsx`):**
    - `OfflineSyncStatusPill` menampilkan indikator ringkas status `Online`/`Offline`, jumlah item tertunda (`tabular-nums`), dan item ditolak pada header halaman presensi tanpa menambah tinggi layout saat antrean kosong.
    - `OfflineSyncBanner` otomatis tampil saat offline, terdapat antrean tertunda/ditolak, sedang sinkronisasi, atau menampilkan ringkasan hasil sinkronisasi terakhir — dilengkapi tombol **Sinkronkan Sekarang** (`min-h-11`), hitung mundur backoff retry, serta daftar detail error item yang ditolak server dengan tombol **Coba Lagi** dan **Hapus**.
- **Integrasi Halaman Presensi (`resources/js/pages/tenant/attendance/check-in.tsx`):** Mengganti listener `online`/`offline` manual dengan `useOfflineSync`, menyematkan `OfflineSyncStatusPill` & `OfflineSyncBanner`, serta me-reload props kehadiran (`todayAttendance`, `recentHistory`, `serverTime`) otomatis setelah antrean offline berhasil disinkronkan.

#### Ditambah — Langkah 9.2: PWA Manifest, Service Worker & IndexedDB Encrypted Queue

**Verifikasi:** `php artisan test --parallel --processes=4` -> **178 passed (2011 assertions)** (`70.55 detik`); `npm run build` (`vp build`) -> **2404 modul (0 error)**; `npx tsc --noEmit` -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (112 file)**; `./vendor/bin/pint` (`PwaManifestTest.php`) -> **passed**.

- **PWA Manifest, Ikon & Service Worker (`public/manifest.webmanifest`, `public/icons/icon-{192,512}.png`, `public/icons/icon.svg`, `public/sw.js`, `resources/views/app.blade.php`, `resources/js/lib/pwa.ts`, `resources/js/app.tsx`):** Menambahkan manifest PWA standalone, ikon PNG/SVG, meta theme-color + link manifest, serta Service Worker (`/sw.js`) yang meng-cache aset statis (`/build/`, `/vendor/mediapipe/`, `/icons/`) secara _cache-first_ dan shell halaman presensi (`/attendance/check-in`) secara _network-first_ tanpa menyentuh endpoint sensitif (`/attendance/offline-token`, `/attendance/offline-sync`, `/sso/`).
- **IndexedDB Terenkripsi `AES-GCM` & Signing `HMAC-SHA256` (`resources/js/lib/offline-queue.ts`):** Menyimpan token signing offline dan antrean presensi (`client_uuid`, koordinat, timestamp, foto data-URL terkompresi, `device_fingerprint`, `liveness_meta`, `signature`) secara terenkripsi `AES-GCM` 256-bit menggunakan Web Crypto API serta menandatangani payload kanonik identik dengan `OfflineAttendanceSyncService::buildCanonicalPayload`.
- **Integrasi Mode Offline pada Halaman Presensi (`resources/js/pages/tenant/attendance/check-in.tsx`):** Mengambil & menyimpan token offline terenkripsi saat online, memantau status `navigator.onLine` + jumlah antrean lokal, dan otomatis mengalihkan submit check-in/out ke antrean IndexedDB terenkripsi saat offline atau saat `onNetworkError` terjadi dengan konfirmasi visual yang jelas.
- **Feature Test (`tests/Feature/Attendance/PwaManifestTest.php`):** Memverifikasi keberadaan file manifest/ikon/service worker serta rendering tag `<link rel="manifest">` dan `<meta name="theme-color">` pada HTML `/attendance/check-in`.

#### Dioptimalkan — Template SQLite Tenant & Eksekusi Paralel untuk Suite Pengujian

**Verifikasi:** `php artisan test --parallel --processes=4` -> **177 passed (1997 assertions)** dalam **`88.88 detik`** (~1,5 menit, turun dari `1593.36 detik` / ~26,5 menit); `./vendor/bin/phpstan analyse` & `./vendor/bin/pint` -> **0 error**.

- **Provisioning Template SQLite Testing (`app/Tenancy/ProvisionTenantDatabase.php`, `app/Providers/TenancyServiceProvider.php`, `.gitignore`):** Saat `APP_ENV=testing` dan koneksi central memakai `sqlite`, migrasi dan seeding tenant hanya dijalankan sekali per worker (`ParallelTesting::token()`) berdasarkan hash konten migrasi & seeder tenant, lalu disimpan ke `storage/framework/testing/tenant_tpl_*.sqlite` untuk disalin instan pada pembuatan tenant berikutnya (non-testing tetap menjalankan `CreateDatabase`, `MigrateDatabase`, dan `SeedDatabase` standar).

#### Ditambah — Langkah 9.1: HMAC Payload Signing & Backend Batch Offline Sync

**Verifikasi:** `php artisan test` -> **177 passed (1997 assertions)**; `npm run build` (`vp build`) -> **2402 modul (0 error)**; `npx tsc --noEmit` -> **0 error**; `./vendor/bin/phpstan analyse` & `./vendor/bin/pint` (berkas Langkah 9.1) -> **0 error**.

- **OOP Service `OfflineAttendanceSyncService` (`app/Services/Attendance/OfflineAttendanceSyncService.php`, `AttendanceCheckInService.php`):**
    - `issueSigningToken()` menerbitkan secret HMAC-SHA256 terikat `(tenant_id, user_id, member_id)` beserta batas umur offline (`72` jam) dan toleransi clock-skew ke depan (`5` menit).
    - `syncBatch()` mengurutkan item kronologis berdasarkan `client_recorded_at`, menjamin idempotency lewat `client_uuid` (`check_in`) maupun `integrity_flags['offline_sync']['check_out_client_uuid']` (`check_out`), memverifikasi tanda tangan HMAC-SHA256 (`client_uuid|member_id|action|client_recorded_at|lat|lng|device_fingerprint`), menolak payload kedaluwarsa/clock-skew berlebih/dimodifikasi, mendekode `photo_base64` opsional, dan menyimpannya via `AttendanceCheckInService` (`is_offline_sync = true`, `offline_payload_signature`, evaluasi jadwal via `PolicyEvaluatorService`, serta validasi lokasi/device via `LocationIntegrityService` & `DeviceBindingService`).
- **FormRequest, Thin Controller & Routes (`app/Http/Requests/Tenant/Attendance/OfflineSyncBatchRequest.php`, `app/Http/Controllers/Tenant/Attendance/OfflineSyncController.php`, `routes/tenant/attendance.php`):** Menambahkan endpoint `GET /attendance/offline-token` (`tenant.attendance.offline-token`) dan `POST /attendance/offline-sync` (`tenant.attendance.offline-sync`) berproteksi `permission:attendances.create`.
- **Feature Tests (`tests/Feature/Attendance/OfflineSyncTest.php`):** Menguji isolasi domain & permission token/sync, sinkronisasi batch offline berurutan + swafoto base64, idempotency duplikat `client_uuid`, penolakan HMAC yang dimodifikasi jam/koordinatnya atau lintas user, serta batas umur 72 jam dan clock-skew 5 menit.

### 2026-12-02

#### Ditambah — Langkah 8.3: Admin Reset Device & Attendance Override UI (Selesai Milestone 8)

**Verifikasi:** `php artisan test` -> **174 passed (1951 assertions)**; `npm run build` (`vp build`) -> **2402 modul (0 error)**; `npx tsc --noEmit` -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (110 file)**; `./vendor/bin/phpstan analyse` & `./vendor/bin/pint` (berkas Langkah 8.3) -> **0 error**.

- **FormRequest & Validasi (`app/Http/Requests/Tenant/Organization/ResetMemberDeviceRequest.php`, `app/Http/Requests/Tenant/Attendance/OverrideAttendanceRequest.php`):** Menambahkan validasi alasan wajib (`reason`) untuk reset perangkat dan koreksi presensi (`status`, `check_in_time`, `check_out_time`, `clear_check_in`/`clear_check_out`, `notes`).
- **OOP Service Reset Device & Override (`app/Services/Organization/DeviceBindingService.php`, `app/Services/Attendance/AttendanceOverrideService.php`, `MemberManagementService.php`, `AttendanceReportService.php`):**
    - `DeviceBindingService::resetDevice()` mencabut record aktif di `org_member_devices` (`revoked_at`, `revoked_by_member_id`, `revoke_reason`), mengosongkan `org_members.device_fingerprint`, dan mencatat audit `device_reset` di `log_audit_trails`.
    - `AttendanceOverrideService::override()` mendukung koreksi record eksisting maupun pencatatan manual tanggal baru, menghitung ulang `worked_minutes`/`late_minutes`/`early_leave_minutes` via `PolicyEvaluatorService`, menandai `integrity_flags['override']`, dan mencatat log `before`/`after` ke `AuditTrailService`.
    - `AttendanceReportService::formatRecord()` kini memformat jam masuk/pulang sesuai timezone kebijakan aktif serta mengekspos `is_overridden` dan `override_reason`.
- **Thin Controller & Routes (`app/Http/Controllers/Tenant/Organization/MemberController.php`, `app/Http/Controllers/Tenant/Attendance/AttendanceOverrideController.php`, `routes/tenant/organization.php`, `routes/tenant/attendance.php`):** Menambahkan endpoint `POST /organization/members/{member}/reset-device` (`permission:device.reset`) dan `POST /attendance/override` (`permission:attendance.override`).
- **Antarmuka React Admin (`resources/js/pages/tenant/organization/members/index.tsx`, `resources/js/pages/tenant/attendance/reports/index.tsx`, `resources/js/types/organization.ts`, `resources/js/types/attendance.ts`):** Menambahkan tombol serta dialog **Reset Ikatan Perangkat** pada daftar/kartu pegawai dan tombol serta dialog **Koreksi Presensi (Override)** (per baris maupun input manual baru) pada halaman laporan kehadiran.
- **Feature Tests (`tests/Feature/Attendance/AdminResetAndOverrideTest.php`):** Menguji isolasi domain & proteksi permission `device.reset` serta `attendance.override`, pencabutan ikatan perangkat + binding ulang perangkat baru, koreksi metrik presensi, serta verifikasi jejak audit `before`/`after` di `log_audit_trails`.

#### Ditambah — Langkah 8.2: Device Fingerprinting & Device Binding (1 Akun = 1 Perangkat)

**Verifikasi:** `php artisan test` -> **172 passed (1896 assertions)**; `npm run build` (`vp build`) -> **2400 modul (0 error)**; `npx tsc --noEmit` -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (110 file)**; `./vendor/bin/phpstan analyse` & `./vendor/bin/pint` (berkas Langkah 8.2) -> **0 error**; `docker exec presentify-app php artisan tenants:migrate --force` -> migrasi `2026_12_02_000002_create_org_member_devices_table` selesai pada seluruh tenant Docker.

- **Migrasi & Model Perangkat Pegawai (`database/migrations/tenant/2026_12_02_000002_create_org_member_devices_table.php`, `app/Models/MemberDevice.php`, `app/Models/Member.php`):** Menambahkan tabel Tenant DB `org_member_devices` (`member_id`, `fingerprint_hash`, `device_label`, `user_agent`, `bound_at`, `last_seen_at`, `revoked_at`, `revoked_by_member_id`, `revoke_reason`) beserta relasi `devices()` dan `activeDevice()` pada model `Member`.
- **OOP Service `DeviceBindingService` (`app/Services/Organization/DeviceBindingService.php`, `AuditTrailService.php`):** Memvalidasi identitas perangkat sebelum pencatatan presensi (`assertMatchesBoundDevice`), melakukan auto-bind perangkat pertama ke `org_members.device_fingerprint` & `org_member_devices`, memperbarui `last_seen_at` untuk perangkat terikat yang cocok, merekam audit `device_auto_bound` pada `MemberDevice`, serta menolak `422` jika perangkat berbeda atau fingerprint dihilangkan setelah akun terikat.
- **Integrasi Backend Check-In/Out (`app/Services/Attendance/AttendanceCheckInService.php`, `CheckInController.php`, `AttendanceCaptureRequest.php`):** Meneruskan `device_label` dan `User-Agent`, memvalidasi kecocokan perangkat sebelum mengunggah foto swafoto, dan menjalankan binding/touch perangkat di dalam transaksi database serta mengekspos `has_bound_device` & `bound_device_label` di workspace data.
- **Helper Fingerprint Client-Side & Integrasi UI (`resources/js/lib/device-fingerprint.ts`, `resources/js/pages/tenant/attendance/check-in.tsx`, `resources/js/types/attendance.ts`):** Menghasilkan hash SHA-256 perangkat stabil (`crypto.subtle` dengan fallback pure-TS + salt `localStorage`) beserta label OS/browser dan mengirimkannya otomatis pada setiap submit check-in maupun check-out, serta menampilkan pesan error penolakan perangkat di alert utama halaman presensi.
- **Feature Tests (`tests/Feature/Organization/DeviceBindingTest.php`, `tests/Feature/Attendance/CheckInTest.php`):** Menguji isolasi tabel `org_member_devices` per tenant, auto-bind perangkat pertama, kesuksesan check-out & check-in hari berikutnya dari perangkat yang sama, serta penolakan `422` untuk perangkat berbeda atau payload tanpa fingerprint setelah akun terikat.

#### Ditambah — Langkah 8.1: Geofence Radius, WiFi/IP Kantor, Mock GPS & Impossible Travel Validator

**Verifikasi:** `php artisan test` -> **171 passed (1872 assertions)**; `npm run build` (`vp build`) -> **2399 modul (0 error)**; `npx tsc --noEmit` -> **0 error**; `./vendor/bin/phpstan analyse` & `./vendor/bin/pint` (berkas Langkah 8.1) -> **0 error**; `docker exec presentify-app php artisan tenants:migrate --force` -> migrasi `2026_12_02_000001_create_att_location_anomalies_table` sukses pada tenant Docker.

- **Migrasi & Model Anomali Lokasi (`database/migrations/tenant/2026_12_02_000001_create_att_location_anomalies_table.php`, `app/Models/LocationAnomaly.php`, `app/Models/Attendance.php`):** Menambahkan tabel Tenant DB `att_location_anomalies` (`outside_geofence`, `invalid_ip`, `impossible_travel`, `mock_location`, `distance_meters`, `speed_kmh`, `meta_json`, `resolved_at`, `resolved_by_member_id`) beserta relasi `locationAnomalies()` pada model `Attendance`.
- **OOP Service `LocationIntegrityService` (`app/Services/Attendance/LocationIntegrityService.php`, `PolicyEvaluatorService.php`):** Memusatkan validasi metode presensi, blokir IP/CIDR kantor untuk `wifi_ip`, deteksi `is_mock_location`, deteksi _impossible travel_ terhadap koordinat presensi sebelumnya (kecepatan > 900 km/jam pada perpindahan >= 2.000 m), dukungan multi-zona `rules_json.geofences` di `evaluateGeofence()`, serta pengecualian teraudit bagi pemilik standalone permission `attendance.bypass_geofence` yang mencatat `LocationAnomaly` teresolusi dan entri `AuditTrailService`.
- **Integrasi Alur Presensi (`app/Services/Attendance/AttendanceCheckInService.php`, `CheckInController.php`, `AttendanceCaptureRequest.php`):** Menghubungkan `LocationIntegrityService` pada `checkIn` dan `checkOut`, menambahkan field opsional `is_mock_location`, serta menyimpan flag `geofence_bypass` ke `integrity_flags['anomalies']`.
- **Unit & Feature Tests (`tests/Unit/Attendance/LocationIntegrityServiceTest.php`, `tests/Feature/Attendance/LocationIntegrityTest.php`):** Menambahkan pengujian jarak Haversine single/multi-zona, penolakan & logging anomali geofence/IP/mock GPS, deteksi _impossible travel_ vs GPS jitter, serta bypass geofence teraudit.

#### Diperbaiki & Ditambah — Timezone Default `Asia/Jakarta` & Opsi Zona Waktu per Kebijakan Presensi

**Verifikasi:** `php artisan test` -> **167 passed (1828 assertions)**; `npm run build` (`vp build`) -> **2399 modul (0 error)**; `npx tsc --noEmit` -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (109 file)**; `./vendor/bin/phpstan analyse` & `./vendor/bin/pint` -> **0 error**; verifikasi runtime container `presentify-app` -> `APP_TZ=Asia/Jakarta`, `PHP_TZ=Asia/Jakarta`.

- **Default Timezone Aplikasi (`config/app.php`, `.env`, `.env.example`, `phpunit.xml`):** Mengubah default `timezone` Laravel dari `UTC` menjadi `env('APP_TIMEZONE', 'Asia/Jakarta')` agar tanggal presensi dan perbandingan jadwal tidak lagi meleset 7 jam ke waktu UTC.
- **Konfigurasi Zona Waktu Kebijakan (`app/Models/AttendancePolicy.php`, `app/Http/Requests/Tenant/Attendance/StorePolicyRequest.php`, `app/Services/Attendance/PolicyManagementService.php`, `app/Http/Controllers/Tenant/Attendance/PolicyController.php`):** Menambahkan opsi zona waktu instansi (`Asia/Jakarta` WIB, `Asia/Makassar` WITA, `Asia/Jayapura` WIT) ke `rules_json.timezone` beserta validasi IANA `timezone:all` dan helper `AttendancePolicy::resolveTimezone()`.
- **Evaluasi Jadwal Sadar Zona Waktu (`app/Services/Attendance/PolicyEvaluatorService.php`, `app/Services/Attendance/AttendanceCheckInService.php`):** Mengonversi timestamp check-in/check-out dan hari kerja ke timezone aktif kebijakan sebelum menghitung keterlambatan, kuota toleransi, dan `attendance_date`.
- **UI Pengaturan Kebijakan & Halaman Presensi (`resources/js/types/attendance.ts`, `resources/js/pages/tenant/attendance/policies/index.tsx`, `resources/js/pages/tenant/attendance/check-in.tsx`):** Menambahkan pemilih zona waktu pada dialog kebijakan presensi, menampilkan label `WIB`/`WITA`/`WIT` pada tabel kebijakan dan kartu Kebijakan Berlaku, serta memformat jam server dan riwayat presensi mengikuti `rules_json.timezone`.
- **Regresi Unit & Feature Test (`tests/Unit/Attendance/PolicyEvaluatorServiceTest.php`, `tests/Feature/Attendance/PolicyManagementTest.php`):** Menambahkan pengujian evaluasi timestamp UTC terhadap kebijakan `Asia/Jakarta` dan `Asia/Makassar` serta validasi penyimpanan zona waktu kebijakan.

#### Diubah — Proporsi Bingkai Kamera 4:3 Simetris (`camera-capture.tsx`)

**Verifikasi:** `php artisan test tests/Feature/Attendance/CheckInTest.php` -> **5 passed (107 assertions)**; `npm run build` (`vp build`) -> **2399 modul (0 error)**; `npx tsc --noEmit` -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (109 file)**.

- **Bingkai Kamera 4:3 (`resources/js/components/attendance/camera-capture.tsx`):** Mengganti kontainer pratinjau lebar landscape (`h-[175px] w-full sm:h-[205px]`) menjadi bingkai terpusat `aspect-[4/3]` (`mx-auto w-full max-w-[240px] aspect-[4/3] sm:max-w-[280px]`, dimensi intrinsik `480x360`) agar cocok dengan stream `960x720` tanpa pemotongan atas-bawah berlebih sekaligus menjaga CTA presensi tetap berada di atas lipatan layar mobile (`390x844`) dan desktop (`1440x900`). Padding dan ukuran ikon pada state `starting` serta `error` ikut dirapatkan agar tetap muat rapi di dalam kotak `240x180` pada layar ponsel.

#### Diubah — Upgrade Engine Liveness ke MediaPipe `FaceLandmarker` (478 Landmark + Blendshapes Lokal)

**Verifikasi:** `php artisan test tests/Feature/Attendance/CheckInTest.php` -> **5 passed (107 assertions)**; `npm run build` (`vp build`) -> **2399 modul (0 error)**; `npx tsc --noEmit` -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (109 file)**; uji langsung kamera fisik (`HD WebCam 04f2:b5c5`) via Chrome DevTools -> **aset `/vendor/mediapipe/*` HTTP 200, 0 false positive kursi latar belakang, tantangan `Toleh Kanan` & `Kedip Mata` lulus mulus (`Verifikasi wajah lulus (95%)`)**.

- **Dependensi & Aset Lokal (`package.json`, `public/vendor/mediapipe/`):** Memasang `@mediapipe/tasks-vision` dan menyalin runtime WASM beserta `face_landmarker.task` ke `public/vendor/mediapipe/` agar inferensi berjalan 100% lokal di browser tanpa ketergantungan CDN eksternal maupun API LLM.
- **Engine Liveness 478 Landmark (`resources/js/lib/liveness/types.ts`, `face-analyzer.ts`, `liveness-engine.ts`):** Mengganti heuristik warna kulit Canvas 2D dengan `FaceLandmarker` (GPU WebGL dengan fallback CPU WASM) yang menghitung jumlah wajah akurat, skor kedipan mata (`eyeBlinkLeft`/`eyeBlinkRight` blendshapes + fallback Eye Aspect Ratio), serta rasio yaw kepala dari landmark hidung-pipi (`#1`, `#234`, `#454`) setelah kalibrasi pose netral.

#### Diperbaiki — Stabilitas Stream Kamera WebRTC & Akurasi Deteksi Wajah Tunggal

**Verifikasi:** `php artisan test tests/Feature/Attendance/CheckInTest.php` -> **5 passed (107 assertions)**; `npm run build` (`vp build`) -> **2398 modul (0 error)**; `npx tsc --noEmit` -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (109 file)**; uji kamera fisik langsung (`HD WebCam 04f2:b5c5`) via Chrome DevTools -> **0 console error, 0 DevTools issue, stream aktif konstan > 56 detik dengan 0 pemanggilan `track.stop()` tak terduga**.

- **Lifecycle Stream Kamera (`resources/js/components/attendance/camera-capture.tsx`, `resources/js/pages/tenant/attendance/check-in.tsx`):** Memperbaiki bug di mana perubahan referensi callback prop (`onLivenessChange`, `onStreamChange`) akibat re-render jam server 1 detik maupun reset state `liveness_meta` memicu cleanup `useEffect([stopStream])` sehingga stream WebRTC langsung dimatikan otomatis sesaat setelah menyala. Callback kini disimpan dalam `ref` stabil, cleanup `MediaStream`/`LivenessEngine` hanya berjalan saat unmount (`[]`), event `track.onended` ditangani ke state error, dan jam server dipisahkan ke komponen `ServerClock` agar tidak me-render ulang form kamera setiap detik.
- **Filter Klaster Wajah Sekunder (`resources/js/lib/liveness/face-analyzer.ts`):** Menyaring klaster warna hangat berfitur rendah (misal sandaran kursi/dinding) agar tidak salah terhitung sebagai wajah kedua pada fallback Canvas 2D.

#### Ditambah — Langkah 7.3: Client-Side Liveness Detection Engine di Browser React

**Verifikasi:** `php artisan test` -> **165 passed (1814 assertions)**; `npm run build` (`vp build`) -> **2398 modul (0 error)**; `npx tsc --noEmit` -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (109 file)**; `vendor/bin/phpstan analyse` (level 7, `AttendanceCheckInService.php`) -> **0 error**; `vendor/bin/pint --test` (`AttendanceCheckInService.php`, `CheckInTest.php`) -> **passed**.

- **Engine Liveness Client-Side (`resources/js/lib/liveness/types.ts`, `face-analyzer.ts`, `liveness-engine.ts`, `index.ts`):** Deteksi keberadaan wajah tunggal di browser via WebRTC tanpa memanggil API LLM eksternal (memanfaatkan `FaceDetector` API bila tersedia dengan fallback analisis klaster kulit YCbCr + kontras regio mata pada Canvas 2D), dilengkapi tantangan acak berurutan (`blink`, `turn_left`, `turn_right`), kalibrasi baseline, dan batas timeout 25 detik.
- **Integrasi Kamera & Form Presensi (`resources/js/components/attendance/camera-capture.tsx`, `resources/js/pages/tenant/attendance/check-in.tsx`):** Menjalankan liveness detection otomatis saat stream kamera aktif pada mode `gps_selfie`, mengunci tombol **Ambil Swafoto** dan **Catat Kehadiran Masuk / Kepulangan** hingga tantangan liveness lulus, menyediakan tombol ulangi saat timeout, serta mengirimkan `liveness_meta` (`passed`, `confidence`, `challenges`, `duration_ms`) bersama foto selfie.
- **Validasi Backend & Pengujian (`app/Services/Attendance/AttendanceCheckInService.php`, `tests/Feature/Attendance/CheckInTest.php`):** Menambahkan `validateLivenessMeta()` untuk memverifikasi keberadaan dan kelengkapan `liveness_meta` (`passed === true`, `confidence >= 0.6`, daftar `challenges` valid, dan `duration_ms > 0`) pada metode `gps_selfie` baik check-in maupun check-out, serta menambahkan skenario feature test penolakan payload kosong/tidak lengkap vs penerimaan payload lengkap.

### 2026-12-01

#### Diubah — Audit & Penyempurnaan Ergonomi UI/UX Mobile & Desktop Halaman Check-In

**Verifikasi:** `php artisan test tests/Feature/Attendance/CheckInTest.php` -> **4 passed (78 assertions)**; `npm run build` (`vp build`) -> **2395 modul (0 error)**; `npx tsc --noEmit` -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (105 file)**; verifikasi langsung Chrome DevTools (`1440x900` & `390x844`) -> **0 console error, 0 DevTools issue, 0 horizontal overflow, 0 px overlap kamera vs sticky CTA**.

- **Halaman Presensi (`resources/js/pages/tenant/attendance/check-in.tsx`):** Menambahkan ringkasan status absen & geofence above-the-fold untuk mobile, mengubah pemilih metode menjadi segmented selector sejajar, mengunci tinggi area verifikasi untuk meredam layout shift antar metode (Desktop turun dari `553.94 px` ke `22 px`; Mobile `0 px`), menambahkan sticky bottom thumb bar (`48 px`) beserta pesan syarat inline sebelum submit, memperbesar tombol `Perbarui Lokasi` ke `44 px`, dan memperbaiki asosiasi aksesibilitas label `role="radiogroup"`.
- **Komponen Kamera & Header (`resources/js/components/attendance/camera-capture.tsx`, `resources/js/components/app-sidebar-header.tsx`):** Menyesuaikan tinggi preview kamera (`h-[175px] sm:h-[205px]`) agar tombol `Aktifkan Kamera` di mobile dan tombol submit di desktop muat di atas fold tanpa overlap, serta memperbesar target sentuh `SidebarTrigger` di mobile menjadi `44x44 px`.

#### Diubah — Input Lokasi Geofence GPS Kantor pada Kebijakan Presensi

**Verifikasi:** `php artisan test tests/Feature/Attendance/PolicyManagementTest.php tests/Feature/Attendance/CheckInTest.php` -> **8 passed (129 assertions)**; `npm run build` (`vp build`) -> **2395 modul (0 error)**; `npx tsc --noEmit` -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (105 file)**; `vendor/bin/phpstan analyse` (level 7, `StorePolicyRequest.php`) -> **0 error**; `vendor/bin/pint --test` (`StorePolicyRequest.php`, `PolicyManagementTest.php`) -> **passed**.

- **Form Kebijakan Presensi (`resources/js/pages/tenant/attendance/policies/index.tsx`):** Menambahkan bagian **Aktifkan Geofence GPS Kantor** pada dialog tambah/ubah kebijakan (input `Latitude Kantor`, `Longitude Kantor`, `Radius (Meter)` `tabular-nums`, tombol **Ambil Lokasi Saat Ini** berbasis Geolocation API, serta indikator `Geofence {radius} m` di tabel kebijakan).
- **Validasi Backend & Pengujian (`app/Http/Requests/Tenant/Attendance/StorePolicyRequest.php`, `tests/Feature/Attendance/PolicyManagementTest.php`):** Mewajibkan `latitude`, `longitude`, dan `radius_meters` ketika `rules_json.geofence.enabled` aktif, serta menambahkan test validasi dan penyimpanan geofence.

#### Ditambah — Langkah 7.2: Halaman Presensi Pegawai & WebRTC Camera Capture UI

**Verifikasi:** `php artisan test` -> **163 passed (1775 assertions)**; `npm run build` (`vp build`) -> **2395 modul (0 error)**; `npx tsc --noEmit` -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (105 file)**; `vendor/bin/phpstan analyse` (level 7, `TenantMenuSeeder.php`) -> **0 error**; `vendor/bin/pint --test` (`TenantMenuSeeder.php`, `CheckInTest.php`) -> **passed**.

- **Tipe TypeScript (`resources/js/types/attendance.ts`):** Menambahkan tipe `AttendanceCheckInMember`, `AttendanceActivePolicy`, `AttendanceEvaluationFlags`, `AttendanceRecordItem`, dan `LivenessMetaPayload`.
- **Komponen Kamera WebRTC (`resources/js/components/attendance/camera-capture.tsx`):** Preview kamera `aspect-[4/3]` bebas CLS dengan manajemen lifecycle `MediaStream`, kompresi gambar client-side (WebP dengan fallback JPEG, maks dimensi 960px) beserta indikator ukuran berkas `tabular-nums`, penanganan izin/perangkat/konteks tidak aman dengan tombol coba ulang, serta slot ekstensi `livenessSlot` untuk Langkah 7.3.
- **Halaman Presensi Pegawai (`resources/js/pages/tenant/attendance/check-in.tsx`):** Antarmuka Check-In/Check-Out menggunakan Wayfinder (`checkInRoute`, `checkOutRoute`) dan shadcn/ui: jam server real-time `tabular-nums`, ringkasan status presensi hari ini & aturan kebijakan aktif, pemilihan metode sesuai kebijakan (`gps_selfie` dengan Geolocation + WebRTC selfie, serta mode `wifi_ip` / `browser_remote` / `qr_kiosk` tanpa kamera), pemilihan shift pada pola `shift`, empty/loading/error states lengkap, dan tabel/kartu responsif riwayat 7 hari terakhir.
- **Menu & Pengujian (`database/seeders/TenantMenuSeeder.php`, `tests/Feature/Attendance/CheckInTest.php`):** Menautkan menu `Catat Kehadiran` ke `route_name => 'tenant.attendance.check-in.index'` serta memverifikasi rendering komponen Inertia `tenant/attendance/check-in` dan rute menu pada feature test.

#### Ditambah — Langkah 7.1: Migrasi Kolom Integritas `att_attendances` & Backend Check-In/Check-Out Core

**Verifikasi:** `php artisan test` -> **163 passed (1763 assertions)**; `npm run build` (`vp build`) -> **2391 modul (0 error)**; `npx tsc --noEmit` -> **0 error**; `vendor/bin/phpstan analyse` (level 7, file Langkah 7.1) -> **0 error** (4 error pra-ada di modul Auth luar cakupan); `vendor/bin/pint --test` (file Langkah 7.1) -> **passed** (17 file pra-ada luar cakupan tidak disentuh).

- **Migrasi & Model (`database/migrations/tenant/2026_12_01_000001_add_integrity_columns_to_att_attendances_table.php`, `app/Models/Attendance.php`):** Menambahkan kolom `client_uuid` (unique nullable), `check_in_photo_path`, `check_out_photo_path`, `device_fingerprint` (terindeks), `liveness_meta` (JSON), `integrity_flags` (JSON), `client_recorded_at`, dan `offline_payload_signature` pada `att_attendances` serta metode `auditLabel()` pada model `Attendance`.
- **FormRequests (`app/Http/Requests/Tenant/Attendance/AttendanceCaptureRequest.php`, `CheckInRequest.php`, `CheckOutRequest.php`):** Validasi metode absen, koordinat GPS opsional (`latitude`, `longitude`, `accuracy_meters`), swafoto terkompresi (`photo` max 2MB), `device_fingerprint`, `client_uuid`, `client_recorded_at`, dan parsing/validasi `liveness_meta` (termasuk JSON string pada multipart `FormData`).
- **OOP Service (`app/Services/Attendance/AttendanceCheckInService.php`):** Resolusi kebijakan aktif via `PolicyManagementService`, validasi metode/IP/geofence dan evaluasi ketepatan waktu + kuota toleransi bulanan via `PolicyEvaluatorService`, dukungan check-out shift lintas tengah malam, penyimpanan foto selfie terisolasi ke disk `local` tenant, pencegahan double check-in/out serta duplikasi `client_uuid`, dan pencatatan audit via `AuditTrailService`.
- **Thin Controller & Routes (`app/Http/Controllers/Tenant/Attendance/CheckInController.php`, `routes/tenant/attendance.php`):** Endpoint `GET /attendance/check-in` (`tenant.attendance.check-in.index`, `permission:attendances.view`), `POST /attendance/check-in` (`tenant.attendance.check-in.store`, `permission:attendances.create`), dan `POST /attendance/check-out` (`tenant.attendance.check-out.store`, `permission:attendances.create`) mendukung respons Inertia maupun JSON.
- **Pengujian (`tests/Feature/Attendance/CheckInTest.php`):** 4 test cases (66 assertions) memverifikasi kolom integritas di Tenant DB saja, isolasi domain & penegakan izin `attendances.*` (403/404), alur check-in & check-out `fixed`, `shift` lintas tengah malam, dan `flexi`, pencegahan double check-in/out & duplikasi `client_uuid`, penyimpanan foto selfie ke disk tenant `local`, serta pencatatan audit dengan redaksi `device_fingerprint`.

---

## [Unreleased] — Fase 1: Core System, Dynamic Engine & Workflow

### 2026-12-01

#### Diubah — Filter Form Izin Dinamis per Jenis Pengajuan (`request_types`)

**Verifikasi:** `php artisan test tests/Feature/Attendance/CustomFieldSchemaTest.php tests/Feature/Workflow/ApprovalExecutionTest.php` -> **8 passed (148 assertions)**; `npm run build` (`vp build`) -> **2391 modul (0 error)**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (103 file)**; `pint --test` & `phpstan analyse` (level 7, file terkait) -> **0 error**.

- **Skema & Validasi Backend (`app/Services/Attendance/CustomFieldBuilderService.php`, `app/Http/Requests/Tenant/Attendance/SaveCustomFieldsSchemaRequest.php`, `app/Services/Workflow/ApprovalExecutionService.php`):** Menambahkan properti `request_types` pada setiap field skema kustom (kosong = tampil di semua jenis pengajuan), menautkan cakupan bawaan pada 3 preset template (`medical_leave` -> `sick`, `official_travel` -> `official_travel`, `special_leave` -> `permit`/`leave`), memfilter aturan validasi `buildValidationRules()` serta `validateCustomFields()` berdasarkan `request_type` yang diajukan pegawai.
- **Form Builder & Pengajuan Izin React (`resources/js/components/attendance/dynamic-form-renderer.tsx`, `resources/js/pages/tenant/attendance/policies/custom-fields.tsx`, `resources/js/pages/tenant/attendance/leave-requests/index.tsx`, `resources/js/types/attendance.ts`):** Menambahkan pemilihan jenis pengajuan per field di Form Builder + dropdown _Simulasi Jenis Pengajuan_ di pratinjau langsung, serta memfilter field dinamis secara real-time saat pegawai mengganti `Jenis Pengajuan` (sekaligus memangkas kunci `custom_data` tersembunyi sebelum submit).
- **Pengujian (`tests/Feature/Attendance/CustomFieldSchemaTest.php`, `tests/Feature/Workflow/ApprovalExecutionTest.php`):** Menambahkan verifikasi penyimpanan & pembangkitan aturan validasi per `request_type` serta pengujian pengajuan izin sakit yang tidak memaksakan field wajib khusus `official_travel`.

### 2026-11-30

#### Ditambah — Langkah 6.4: Laporan Kehadiran Kustom & Ekspor Data (`att_attendances`)

**Verifikasi:** `php artisan test` -> **157 passed (1680 assertions)**; `npm run build` (`vp build`) -> **2391 modul (0 error)**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (103 file)**; `pint` & `phpstan analyse` (level 7, file Langkah 6.4) -> **0 error**.

- **Migrasi & Model (`database/migrations/tenant/2026_11_30_000005_create_att_attendances_table.php`, `app/Models/Attendance.php`):** Menambahkan tabel `att_attendances` di Tenant DB (`member_id`, `unit_id`, `policy_id`, `attendance_date`, `work_pattern`, `shift_code`, `check_in_at`, `check_out_at`, `check_in_method`, `check_out_method`, `status`, `late_minutes`, `early_leave_minutes`, `worked_minutes`, `geo_data`, `fraud_score`, `is_offline_sync`, `notes`) beserta model `Attendance` yang terintegrasi dengan `Auditable`.
- **FormRequest, OOP Services & PDF Builder (`app/Http/Requests/Tenant/Attendance/AttendanceReportFilterRequest.php`, `app/Services/Attendance/AttendanceReportService.php`, `app/Services/Attendance/SimplePdfBuilder.php`):** Mengimplementasikan filter hierarkis per unit kerja beserta turunannya (`UnitHierarchyService`), agregasi KPI (`on_time_rate`, akumulasi terlambat, rata-rata jam kerja) dan rekap per unit (`unit_breakdown`), pemilihan kolom kustom dinamis, ekspor CSV _streaming_ (UTF-8 BOM), serta generator laporan PDF 1.4 tabular lanskap bebas dependensi eksternal (`SimplePdfBuilder`).
- **Controller, Routes & Menu (`app/Http/Controllers/Tenant/Attendance/AttendanceReportController.php`, `routes/tenant/attendance.php`, `database/seeders/TenantMenuSeeder.php`, `app/Services/Audit/AuditTrailService.php`):** Endpoint `/attendance/reports` (`permission:attendance_reports.view`) dan `/attendance/reports/export` (`permission:attendance_reports.export`), integrasi menu `Laporan Kehadiran` (termasuk pemisahan parent menu `Pengaturan` dan `RBAC`), serta label audit entitas `Kehadiran`.
- **UI Laporan Kehadiran React (`resources/js/pages/tenant/attendance/reports/index.tsx`, `resources/js/types/attendance.ts`):** Antarmuka laporan kustom lengkap dengan ringkasan metrik `tabular-nums`, filter multi-kriteria, tabel agregasi per unit, pemilih kolom dinamis yang tersinkron ke tombol ekspor CSV/PDF, dan paginasi.
- **Pengujian (`tests/Feature/Attendance/AttendanceReportTest.php`):** 2 test cases (49 assertions) menguji isolasi tabel di Tenant DB, isolasi domain & penegakan izin `attendance_reports.*`, filter hierarki unit induk -> anak, agregasi KPI & rekap unit, ekspor CSV kolom kustom, serta validitas biner `%PDF-1.4`.

#### Ditambah — Langkah 6.3: Immutable Audit Trail & Activity Logger (`log_audit_trails`)

**Verifikasi:** `php artisan test` -> **155 passed (1629 assertions)**; `npm run build` (`vp build`) -> **2389 modul (0 error)**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (102 file)**; `pint --test` & `phpstan analyse` (level 7, file Langkah 6.3) -> **0 error**.

- **Migrasi & Model Immutable (`database/migrations/tenant/2026_11_30_000004_create_log_audit_trails_table.php`, `app/Models/AuditTrail.php`):** Menambahkan tabel append-only `log_audit_trails` di Tenant DB (tanpa `updated_at`) berisi konteks aktor (`actor_user_id`, `actor_member_id`, snapshot `actor_name`), target polimorfik (`auditable_type`, `auditable_id`, `auditable_label`), `before_json`, `after_json`, `metadata_json`, IP address, dan user agent; dilengkapi proteksi `LogicException` pada hook `updating` dan `deleting` untuk menjamin sifat _immutable_.
- **Service, Trait & Observer (`app/Services/Audit/AuditTrailService.php`, `app/Concerns/Auditable.php`, `app/Observers/AuditableObserver.php`):** Mengimplementasikan pencatat audit (`record()`, `recordModelEvent()`, masking otomatis field sensitif seperti `password` / `device_fingerprint` / `token_hash` -> `[REDACTED]`, dan `getWorkspaceData()`), trait `Auditable` (termasuk `withoutAuditing()`), serta `AuditableObserver` yang terpasang pada `Unit`, `Member`, `Delegation`, `AttendancePolicy`, `Workflow`, `LeaveRequest`, dan `Approval`.
- **FormRequest, Thin Controller, Routes & Menu (`app/Http/Requests/Tenant/Audit/AuditLogFilterRequest.php`, `app/Http/Controllers/Tenant/Audit/AuditLogController.php`, `routes/tenant/audit.php`, `database/seeders/TenantMenuSeeder.php`):** Endpoint `/audit-logs` (`tenant.audit-logs.index`, dilindungi middleware `permission:audit.view`) beserta tautan menu sidebar `Log Audit` di bawah grup Pengaturan & RBAC.
- **UI Audit Viewer React (`resources/js/pages/tenant/audit/index.tsx`, `resources/js/types/audit.ts`):** Antarmuka peninjauan log audit _append-only_ (ringkasan metrik `tabular-nums`, filter pencarian/aksi/entitas/rentang tanggal, tabel desktop + kartu mobile, paginasi, serta dialog perbandingan diff `before_json` vs `after_json`).
- **Pengujian (`tests/Feature/Audit/AuditTrailTest.php`):** 3 test cases (44 assertions) memverifikasi isolasi tabel di Tenant DB, penegakan immutabilitas (`LogicException`), masking field sensitif, pencatatan otomatis `created`/`updated`/`deleted` oleh `AuditableObserver`, `Auditable::withoutAuditing()`, serta isolasi domain & filter endpoint `/audit-logs`.

#### Ditambah — Seeder Contoh Alur Persetujuan (`TenantWorkflowSeeder`)

**Verifikasi:** `php artisan test tests/Feature/Workflow` -> **8 passed (151 assertions)**; `pint --test` & `phpstan analyse` (level 7) -> **0 error**.

- **Seeder Idempoten (`database/seeders/TenantWorkflowSeeder.php`):** Menanamkan data contoh alur persetujuan (`wf_workflows`) secara idempoten dengan `updateOrCreate` berdasarkan `code`, memelihara invarian default tunggal per `target_type` (`leave_request` dan `attendance_correction`), menautkan `unit_id` otomatis jika `TenantUnitSeeder` telah dijalankan, serta mengisi `approver_role_id` dari `rbac_roles` (`verifier`, `admin_tenant`): 4 definisi untuk template instansi pemerintah/default (termasuk 1 alur arsip nonaktif) dan 3 definisi untuk template sekolah (`sman1contoh`).
- **Integrasi & Pengujian (`database/seeders/CentralDatabaseSeeder.php`, `tests/Feature/Workflow/WorkflowSeederTest.php`):** Memanggil `TenantWorkflowSeeder` pada inisialisasi tenant contoh serta memverifikasi idempotency dan keterhubungan unit/peran melalui Pest feature test.

#### Ditambah — Langkah 6.2: Workflow Execution Engine & In-App Approvals

**Verifikasi:** `php artisan test` -> **151 passed (1573 assertions)**; `npm run build` (`vp build`) -> **2387 modul (0 error)**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (100 file)**; `pint --test` & `phpstan analyse` (level 7, file Langkah 6.2) -> **0 error**.

- **OOP Service (`app/Services/Workflow/ApprovalExecutionService.php`):** Mengimplementasikan mesin eksekusi persetujuan berjenjang: pengajuan izin/cuti (`submitLeaveRequest()`) dengan validasi skema `custom_fields_schema` dari `AttendancePolicy` aktif serta resolusi `Workflow` otomatis per unit; validasi wewenang bertingkat (`canMemberActOnApproval()`) lintas tipe approver (`unit_leader`, `parent_unit_leader`, `specific_member`, `role`), isolasi unit, pencegahan _self-approval_, validasi delegasi aktif (`Delegation::activeAt`) beserta guard `allow_delegation`; pemrosesan keputusan (`processDecision()` dengan pelacakan `delegation_id`, _step advancement_, auto-skip pemohon, serta pembatalan sisa langkah saat ditolak); pembatalan pengajuan (`cancelLeaveRequest()`); dan penyajian data `getInboxData()` & `getLeaveWorkspaceData()`.
- **FormRequest, Thin Controller & Routes (`app/Http/Requests/Tenant/Workflow/ProcessApprovalRequest.php`, `app/Http/Requests/Tenant/Attendance/StoreLeaveRequestRequest.php`, `app/Http/Controllers/Tenant/Workflow/ApprovalInboxController.php`, `app/Http/Controllers/Tenant/Attendance/LeaveRequestController.php`, `routes/tenant/workflow.php`, `routes/tenant/attendance.php`, `database/seeders/TenantMenuSeeder.php`):** Endpoint `/approvals` (`tenant.approvals.index|decide`, `permission:approvals.*`) dan `/leave-requests` (`tenant.leave-requests.index|store|cancel`, `permission:leaves.*`) beserta penautan `route_name` di seeder menu tenant.
- **UI React & Wayfinder (`resources/js/pages/tenant/workflow/approvals/index.tsx`, `resources/js/pages/tenant/attendance/leave-requests/index.tsx`, `resources/js/types/workflow.ts`):** Antarmuka Kotak Persetujuan In-App (ringkasan metrik `tabular-nums`, banner delegasi Plt. aktif, tab antrean & riwayat keputusan, dialog tinjauan detail beserta `custom_data` dan jejak langkah, tombol Setujui/Tolak dengan validasi alasan penolakan) serta halaman Pengajuan Izin & Cuti terintegrasi dengan `DynamicFormRenderer`.
- **Pengujian (`tests/Feature/Workflow/ApprovalExecutionTest.php`):** 4 test cases (98 assertions) menguji isolasi domain & izin `approvals.*`/`leaves.*`, eksekusi berjenjang 3 tahap beserta validasi `custom_data`, isolasi lintas unit, delegasi aktif Plt. vs kadaluwarsa, guard `allow_delegation = false`, auto-skip atasan, pembatalan berjenjang saat ditolak, serta pembatalan pengajuan oleh pemohon.

#### Ditambah — Langkah 6.1: Migrasi & Model Approval Workflow (`wf_*` & `att_leave_requests`)

**Verifikasi:** `php artisan test` -> **147 passed (1470 assertions)**; `npm run build` (`vp build`) -> **2383 modul (0 error)**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `npm run check:fix` (`vp check --fix`) -> **0 warning/error (98 file)**; `pint --test` & `phpstan analyse` (level 7, file Langkah 6.1) -> **0 error**.

- **Migrasi Tenant (`database/migrations/tenant/2026_11_30_000001_create_wf_workflows_table.php`, `2026_11_30_000002_create_att_leave_requests_table.php`, `2026_11_30_000003_create_wf_approvals_table.php`):** Menambahkan tabel `wf_workflows` (definisi rantai persetujuan dinamis `steps_json`, cakupan unit/instansi, `target_type`, `priority`, `is_default`, `is_active`), `att_leave_requests` (pengajuan izin/cuti beserta `custom_data`, `ocr_payload`, `status`, dan `current_step`), serta `wf_approvals` (jejak langkah persetujuan polimorfik per pengajuan termasuk pelacakan delegasi `delegation_id`).
- **Model Eloquent (`app/Models/Workflow.php`, `app/Models/LeaveRequest.php`, `app/Models/Approval.php`):** Relasi dan konstanta status/tipe persetujuan di koneksi tenant aktif (`direct_supervisor`, `unit_head`, `role`, `specific_member`).
- **FormRequest, OOP Service & Thin Controller (`app/Http/Requests/Tenant/Workflow/StoreWorkflowRequest.php`, `app/Services/Workflow/WorkflowDefinitionService.php`, `app/Http/Controllers/Tenant/Workflow/WorkflowController.php`, `routes/tenant/workflow.php`):** Endpoint `/workflows*` (`tenant.workflows.*`) dengan middleware `permission:workflows.*`, normalisasi dan validasi bersyarat langkah persetujuan, dukungan default tunggal per `target_type`, proteksi hapus ketika masih ada pengajuan berstatus `pending`, serta `resolveWorkflowForMember()` untuk resolusi alur otomatis berdasarkan `unit_id` pegawai, prioritas, atau fallback default.
- **Menu & UI Builder Rantai Persetujuan (`database/seeders/TenantMenuSeeder.php`, `resources/js/lib/rbac-icons.ts`, `resources/js/types/workflow.ts`, `resources/js/pages/tenant/workflow/workflows/index.tsx`):** Menu `Alur Persetujuan` dengan ikon `GitBranch` serta antarmuka pengelolaan alur persetujuan (ringkasan metrik, filter target/status, tabel & kartu mobile, serta dialog penyusun langkah persetujuan berjenjang).
- **Pengujian (`tests/Feature/Workflow/WorkflowDefinitionTest.php`):** 3 test cases (42 assertions) memverifikasi skema tabel & isolasi domain, penegakan izin `workflows.*`, CRUD & validasi langkah bersyarat, proteksi hapus pengajuan pending, dan resolusi alur per unit/target/prioritas.

#### Ditambah — Langkah 5.3: Form Builder Izin Dinamis (JSON Schema)

**Verifikasi:** `php artisan test` -> **144 passed (1423 assertions)**; `npm run build` -> **2381 modul (0 error)**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `npm run check:fix` (`vp check`) -> **0 warning/error (96 file)**; `pint --test` & `phpstan analyse` (level 7, file Langkah 5.3) -> **0 error**.

- **FormRequest, OOP Service & Thin Controller (`app/Http/Requests/Tenant/Attendance/SaveCustomFieldsSchemaRequest.php`, `app/Services/Attendance/CustomFieldBuilderService.php`, `app/Http/Controllers/Tenant/Attendance/CustomFieldSchemaController.php`, `routes/tenant/attendance.php`):** Endpoint `/policies/{policy}/custom-fields` (`tenant.policies.custom-fields.edit|update|reset`) terlindungi `permission:policies.*`, validasi ketat 7 tipe field (`text`, `textarea`, `number`, `date`, `select`, `checkbox`, `file`), generator JSON Schema Draft 2020-12 (`toJsonSchema()`), pembentuk aturan validasi Laravel dinamis `custom_data.*` (`buildValidationRules()`), serta 3 template cepat (Izin Sakit, Dinas Luar/SPT, Keperluan Penting).
- **Dynamic Form Renderer & Form Builder UI (`resources/js/components/attendance/dynamic-form-renderer.tsx`, `resources/js/pages/tenant/attendance/policies/custom-fields.tsx`, `resources/js/pages/tenant/attendance/policies/index.tsx`, `resources/js/types/attendance.ts`):** Komponen reusable `DynamicFormRenderer`, editor skema interaktif (tambah/ubah/urutkan/hapus field, opsi dropdown dinamis, preset cepat, pratinjau langsung + uji validasi formulir, dan tab salin JSON Schema), serta tautan langsung dari daftar kebijakan presensi.
- **Pengujian (`tests/Feature/Attendance/CustomFieldSchemaTest.php`):** 2 test cases (39 assertions) menguji isolasi domain & penegakan izin `policies.*`, validasi kunci `snake_case`/duplikat/opsi dropdown, penyimpanan & reset skema, generasi JSON Schema, serta validasi payload dinamis via `buildValidationRules()`.

### 2026-11-28

#### Ditambah — Langkah 5.2: Engine Evaluator Jam Kerja & Toleransi Keterlambatan

**Verifikasi:** `php artisan test` -> **142 passed (1384 assertions)**; `npm run build` -> **2378 modul (0 error)**; `pint --test` & `phpstan analyse` (level 7, file Langkah 5.2) -> **0 error**.

- **OOP Service (`app/Services/Attendance/PolicyEvaluatorService.php`):** Mengimplementasikan evaluator kebijakan presensi untuk validasi hari kerja (`isWorkingDay()`), metode check-in, IP/CIDR kantor (`IpUtils::checkIp`), radius geofence Haversine (`evaluateGeofence()`, `validateMethodAndLocation()`), evaluasi jam kerja lintas 3 pola (`fixed`, `shift` termasuk `crosses_midnight`, dan `flexi` pemenuhan durasi harian), serta kalkulasi dan ringkasan kuota akumulasi toleransi keterlambatan bulanan (`summarizeMonthlyTolerance()`).
- **Unit Tests (`tests/Unit/Attendance/PolicyEvaluatorServiceTest.php`):** 5 unit test cases (69 assertions) menguji hari kerja, IP/CIDR & radius Haversine, pola jam tetap, shift lintas tengah malam, flexi-time, serta akumulasi & batas kuota toleransi keterlambatan bulanan.

#### Ditambah — Seeder Contoh Kebijakan Presensi (`TenantPolicySeeder`)

**Verifikasi:** `php artisan test tests/Feature/Attendance` -> **4 passed (48 assertions)**; `pint --test` & `phpstan analyse` (level 7) -> **0 error**.

- **Seeder Idempoten (`database/seeders/TenantPolicySeeder.php`):** Menanamkan contoh kebijakan lintas pola kerja (`fixed`, `shift`, `flexi`) secara idempoten dengan `updateOrCreate` berdasarkan `code`, memelihara invarian default tunggal, dan mengaitkan `unit_id` otomatis jika `TenantUnitSeeder` sudah dijalankan (4 kebijakan untuk template instansi pemerintah/default termasuk 1 arsip nonaktif, dan 3 kebijakan untuk template sekolah `sman1contoh`).
- **Integrasi & Pengujian (`database/seeders/CentralDatabaseSeeder.php`, `tests/Feature/Attendance/PolicySeederTest.php`):** Memanggil `TenantPolicySeeder` pada tenant contoh `disdukcapil` & `sman1contoh` serta memverifikasi idempotency seeder.

#### Ditambah — Langkah 5.1: Migrasi & Model Attendance Policy (`att_policies`)

**Verifikasi:** `php artisan test` -> **136 passed (1308 assertions)**; `npm run build` -> **2378 modul (0 error)**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `npm run check:fix` (`vp check`) -> **0 warning/error (94 file)**; `pint --test` & `phpstan analyse` (level 7, file Langkah 5.1) -> **0 error**.

- **Migrasi & Model (`database/migrations/tenant/2026_11_28_000004_create_att_policies_table.php`, `app/Models/AttendancePolicy.php`):** Menambahkan tabel `att_policies` (`name`, `code`, `description`, `unit_id`, `target_position`, `work_pattern`, `rules_json`, `custom_fields_schema`, `priority`, `is_default`, `is_active`) dan model `AttendancePolicy` beserta konstanta pola kerja (`fixed`, `shift`, `flexi`) dan metode presensi (`gps_selfie`, `wifi_ip`, `qr_kiosk`, `browser_remote`).
- **Routes, Seeder, FormRequest, OOP Service & Thin Controller (`routes/tenant/attendance.php`, `database/seeders/TenantMenuSeeder.php`, `app/Http/Requests/Tenant/Attendance/StorePolicyRequest.php`, `app/Services/Attendance/PolicyManagementService.php`, `app/Http/Controllers/Tenant/Attendance/PolicyController.php`):** Endpoint `/policies*` (`tenant.policies.index|store|update|toggle-status|destroy`) terlindungi `permission:policies.*`, validasi terstruktur per pola kerja, pemeliharaan invarian kebijakan default tunggal, serta `resolvePolicyForMember()` berdasarkan hierarki unit, jabatan target, prioritas, dan fallback default.
- **Frontend React (`resources/js/pages/tenant/attendance/policies/index.tsx`, `resources/js/types/attendance.ts`, `resources/js/types/index.ts`):** Halaman manajemen kebijakan presensi dengan ringkasan metrik nyata (`tabular-nums`), filter pencarian/pola/status, tabel desktop + kartu mobile responsif, serta dialog Tambah/Ubah dinamis untuk pola Jam Tetap, Shift Bergilir (tambah/hapus baris + lintas tengah malam), dan Flexi-Time.
- **Pengujian (`tests/Feature/Attendance/PolicyManagementTest.php`):** 3 test cases (46 assertions) menguji skema `att_policies`, isolasi domain & proteksi permission `policies.*`, CRUD lintas 3 pola kerja, invarian single-default, serta resolusi kebijakan `resolvePolicyForMember()` lintas hierarki unit dan jabatan.

#### Ditambah — Langkah 4.4: Modul Delegasi Sementara (Plt. / Wewenang Sementara) (`org_delegations`)

**Verifikasi:** `php artisan test` -> **133 passed (1262 assertions)**; `npm run build` -> **2376 modul (0 error)**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `npm run check:fix` (`vp check`) -> **0 warning/error (92 file)**; `pint --test` & `phpstan analyse` (level 7, file Langkah 4.4) -> **0 error**.

- **Migrasi & Model (`database/migrations/tenant/2026_11_28_000003_create_org_delegations_table.php`, `app/Models/Delegation.php`):** Menambahkan tabel `org_delegations` (`from_member_id`, `to_member_id`, `unit_id`, `starts_at`, `ends_at`, `notes`, `is_active`) dan model `Delegation` dengan relasi `fromMember()`, `toMember()`, `unit()`, scope `activeAt()`, serta helper `isCurrentlyActive()`.
- **FormRequest, OOP Service & Thin Controller (`app/Http/Requests/Tenant/Organization/StoreDelegationRequest.php`, `app/Services/Organization/DelegationService.php`, `app/Http/Controllers/Tenant/Organization/DelegationController.php`, `routes/tenant/organization.php`, `database/seeders/TenantMenuSeeder.php`):** Validasi rentang tanggal (`ends_at > starts_at`), penolakan self-delegation dan jadwal aktif bertumpukan, endpoint `/organization/delegations*` terlindungi `permission:delegations.*`, serta evaluator scope wewenang aktif atasan (`getAuthorizedUnitIdsForMember()`, `canApproveForUnit()`, `canApproveForMember()`) yang menggabungkan unit pimpinan + turunannya dan unit delegasi aktif + turunannya.
- **Frontend React (`resources/js/pages/tenant/organization/delegations/index.tsx`, `resources/js/types/organization.ts`):** Halaman manajemen delegasi sementara dengan ringkasan metrik nyata (`tabular-nums`), filter status runtime (`Aktif Sekarang`, `Terjadwal`, `Kedaluwarsa`, `Dicabut`) & unit kerja, tabel desktop + kartu mobile responsif, toggle cabut/aktifkan cepat, serta dialog Tambah/Ubah & Hapus.
- **Pengujian (`tests/Feature/Organization/DelegationTest.php`):** 3 test cases (83 assertions) menguji skema `org_delegations`, isolasi domain & penegakan permission `delegations.*`, validasi rentang tanggal & overlap, toggle status & hapus, serta evaluator scope persetujuan atasan dan kedaluwarsa otomatis.

#### Ditambah — Peningkatan Langkah 4.3: Tambah Pegawai dari Pengguna Tenant (`sys_tenant_user`)

**Verifikasi:** `php artisan test tests/Feature/Organization` -> **12 passed (186 assertions)**; `npm run build` -> **2374 modul (0 error)**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `npm run check:fix` (`vp check`) -> **0 warning/error (91 file)**; `pint --test` & `phpstan analyse` (level 7) -> **0 error**.

- **Backend (`app/Http/Requests/Tenant/Organization/StoreMemberRequest.php`, `app/Services/Organization/MemberManagementService.php`, `app/Http/Controllers/Tenant/Organization/MemberController.php`):** Menambahkan `available_tenant_users` (daftar akun `sys_tenant_user` aktif pada tenant berjalan yang belum tercatat di `org_members`, lengkap dengan peran bawaannya) serta dukungan parameter `tenant_user_id` tervalidasi lintas tenant untuk memetakan pengguna langsung ke `org_members` tanpa input email/password ulang.
- **Frontend & Pengujian (`resources/js/pages/tenant/organization/members/index.tsx`, `resources/js/types/organization.ts`, `tests/Feature/Organization/MemberManagementTest.php`):** Menambahkan tab sumber akun (_Dari Pengguna Tenant_ dengan penghitung jumlah kandidat vs _Akun Baru / Email_) pada dialog Tambah Pegawai yang otomatis mengisi nama & peran tenant yang sudah dimiliki pengguna, serta pengujian isolasi `tenant_user_id` lintas tenant.

#### Ditambah — Langkah 4.3: Manajemen Member Instansi & Penempatan Unit (`org_members`)

**Verifikasi:** `php artisan test` -> **129 passed (1179 assertions)**; `npm run build` -> **2374 modul (0 error)**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `npm run check:fix` (`vp check`) -> **0 warning/error (91 file)**; `pint --test` & `phpstan analyse` (file Langkah 4.3, level 7) -> **0 error**.

- **Migrasi & Model (`database/migrations/tenant/2026_11_28_000002_add_device_fingerprint_and_is_active_to_org_members_table.php`, `app/Models/Member.php`, `app/Services/Rbac/TenantUserManagementService.php`):** Menambahkan kolom `device_fingerprint` dan `is_active` pada `org_members`, menyelaraskan `$fillable`, `casts()`, dan `scopeActive()` pada `Member`, serta menyinkronkan kolom `is_active` pada layanan user tenant.
- **Routes, Seeder, FormRequests, OOP Service & Thin Controller (`routes/tenant/organization.php`, `database/seeders/TenantMenuSeeder.php`, `app/Http/Requests/Tenant/Organization/`, `app/Services/Organization/MemberManagementService.php`, `app/Http/Controllers/Tenant/Organization/MemberController.php`):** Endpoint `/organization/members*` (`tenant.organization.members.index|store|update|unit.update|destroy`) terlindungi middleware eksplisit `permission:members.*`, validasi NIP unik lokal & penempatan unit (`StoreMemberRequest`, `UpdateMemberUnitRequest`), pemetaan akun global baru/eksisting ke `sys_tenant_user` & `org_members`, filter berbasis hierarki unit (`UnitHierarchyService::descendantsOf()`), sinkronisasi peran tenant & invalidasi cache RBAC, serta proteksi terhadap penonaktifan diri sendiri atau penghapusan pimpinan unit aktif.
- **Frontend React (`resources/js/pages/tenant/organization/members/index.tsx`, `resources/js/types/organization.ts`):** Halaman direktori pegawai & anggota dengan ringkasan metrik nyata (`tabular-nums`), filter pencarian/unit (termasuk opsi sub-unit)/status, tabel desktop + kartu mobile responsif, dialog Tambah/Ubah Pegawai (dukungan tautan email akun global), dialog Penempatan Unit cepat, dan dialog Konfirmasi Hapus.
- **Pengujian (`tests/Feature/Organization/MemberManagementTest.php`):** 3 test cases (64 assertions) menguji skema `org_members`, isolasi domain & proteksi permission `members.*`, pembuatan dari akun global baru/eksisting + validasi NIP unik + filter sub-unit, pemindahan unit cepat, serta proteksi self-deactivation dan pimpinan unit aktif.

#### Ditambah — Seeder Contoh Data Unit Kerja (`TenantUnitSeeder`)

**Verifikasi:** `php artisan test tests/Feature/Organization` -> **8 passed (105 assertions)**; `pint --test` & `phpstan analyse` (level 7) -> **0 error**.

- **Seeder Idempoten (`database/seeders/TenantUnitSeeder.php`):** Menambahkan seeder hierarki unit kerja 3 tingkat (`depth` 0–2) untuk tenant instansi pemerintah (`disdukcapil` / default: 14 unit termasuk 1 unit nonaktif untuk uji filter) dan tenant sekolah (`sman1contoh`: 11 unit), menggunakan `updateOrCreate` berdasarkan `code` serta otomatis menghitung `path` & `depth` via `UnitObserver`.
- **Integrasi & Pengujian (`database/seeders/CentralDatabaseSeeder.php`, `tests/Feature/Organization/UnitSeederTest.php`):** Memanggil `TenantUnitSeeder` pada demo tenant `disdukcapil` & `sman1contoh` (tanpa mengotori `TenantDatabaseSeeder` agar pengujian unit terisolasi tetap bersih) dan memverifikasi idempotency seeder.

#### Ditambah — Langkah 4.2: Unit Hierarchy Management UI (Tree View)

**Verifikasi:** `php artisan test` -> **125 passed (1115 assertions)**; `npm run build` -> **2371 modul (0 error)**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `npm run check:fix` (`vp check`) -> **0 warning/error (90 file)**; `pint --test` & `phpstan analyse` (file Langkah 4.2, level 7) -> **0 error**.

- **Routes & Seeder (`routes/tenant/organization.php`, `database/seeders/TenantMenuSeeder.php`):** Menambahkan endpoint `/organization/units*` (`tenant.organization.units.index|store|update|move|destroy`) dengan proteksi middleware eksplisit `permission:units.*` dan menautkan `route_name` pada menu `Unit Kerja`.
- **FormRequests, OOP Service & Thin Controller (`app/Http/Requests/Tenant/Organization/`, `app/Services/Organization/UnitManagementService.php`, `app/Http/Controllers/Tenant/Organization/UnitController.php`):** `StoreUnitRequest` (validasi nama, kode unik lokal, induk, pimpinan, status aktif), `MoveUnitRequest`, `UnitManagementService` (penyusun pohon hierarki, filter pencarian/status dengan konteks leluhur, ringkasan metrik nyata, CRUD, validasi circular dependency via `UnitHierarchyService`, serta blokir hapus unit yang masih memiliki sub-unit/anggota), dan Thin Controller `UnitController`.
- **Frontend React Collapsible Tree View (`resources/js/components/organization/unit-tree.tsx`, `resources/js/pages/tenant/organization/units/index.tsx`, `resources/js/types/organization.ts`):** Antarmuka pohon organisasi interaktif dengan `Collapsible` shadcn/ui, panel inspektor detail jalur hierarki & pimpinan unit, pencarian + filter status, dialog tambah/ubah unit, dialog pindah induk (mengecualikan diri sendiri & seluruh turunan), dialog konfirmasi hapus dengan pesan galat inline, dukungan `useTerminology()`, `tabular-nums`, serta state kosong, loading, dan validasi lengkap.
- **Pengujian (`tests/Feature/Organization/UnitManagementTest.php`):** 3 test cases (66 assertions) mencakup isolasi domain & penegakan izin `units.*`, pembuatan/pembaruan/filter pohon unit + penolakan kode duplikat, pemindahan subtree + proteksi circular move, serta penolakan hapus unit yang masih memiliki anak atau anggota.

#### Ditambah — Langkah 4.1: Migrasi Unit Kerja Materialized Path & Service Path (`org_units`)

**Verifikasi:** `php artisan test` -> **122 passed (1049 assertions)**; `npm run build` -> **2368 modul (0 error)**; `pint --test` (file Langkah 4.1) -> **passed**; `phpstan analyse` (file Langkah 4.1, level 7) -> **0 error**.

- **Migrasi Tenant DB (`database/migrations/tenant/2026_11_28_000001_create_org_units_table.php`):** Menambahkan tabel `org_units` (`id`, `parent_id`, `path`, `depth`, `name`, `code`, `leader_member_id`, `is_active`, timestamps) dengan index pada `parent_id`, `path`, `depth`, dan `is_active`.
- **Model Eloquent (`app/Models/Unit.php` & `app/Models/Member.php`):** Model `Unit` (`protected $table = 'org_units';`) dengan relasi `parent()`, `children()`, `leader()`, `members()`, scope `active()`, `descendantsOf()`, `ancestorsOf()`, serta atribut `#[ObservedBy([UnitObserver::class])]`; ditambah relasi `unit()` pada `Member`.
- **OOP Service & Observer (`app/Services/Organization/UnitHierarchyService.php` & `app/Observers/UnitObserver.php`):** Kalkulasi otomatis `path` & `depth` saat create/move unit, pembaruan atomik seluruh subtree turunan saat perpindahan induk, pencegahan self-parenting/circular dependency (`ValidationException`), serta query `descendantsOf()` dan `ancestorsOf()` dalam 1 query SQL tanpa tabrakan prefix ID.
- **Pengujian (`tests/Feature/Organization/UnitHierarchyTest.php`):** 4 test cases (38 assertions) mencakup skema tabel tenant, kalkulasi otomatis `path` & `depth`, eksekusi 1-query `descendantsOf()`/`ancestorsOf()` tanpa false prefix match (`1` vs `10`), perpindahan subtree + proteksi circular move, relasi `leader()`/`members()`, dan isolasi antar tenant.

#### Diubah — Peningkatan Langkah 3.2: Theme Customizer Lengkap (Style, Base Color, Chart, Typography, Menu & Preset Code)

**Verifikasi:** `php artisan test` -> **118 passed (1011 assertions)**; `npm run build` -> **2368 modul (0 error)**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `vp check --fix` -> **0 warning/error (87 file)**; `pint --test` & `phpstan analyse` -> **0 error**.

- **Backend Service & Validasi (`app/Services/Tenant/ThemeCustomizerService.php`, `app/Http/Requests/Tenant/UpdateThemeConfigRequest.php`, `app/Http/Controllers/Tenant/ThemeController.php`):** Memperluas skema `theme_config` agar mendukung 5 _style_ (`vega`, `nova`, `maia`, `lyra`, `mira`), 5 _base color_ (`neutral`, `stone`, `zinc`, `slate`, `gray`) dengan token oklch light/dark lengkap, 10 palet warna tema + kustom Hex/HSL, 9 palet `--chart-1..5`, 10 pilihan Google Fonts untuk `heading_font` & `body_font`, pengaturan `menu_style` (`inset`, `sidebar`, `floating`, `inverted`) & `menu_accent` (`subtle`, `bold`), pembuatan stylesheet URL font dinamis (`buildFontStylesheetUrl()`), serta encode/decode kode preset (`--preset prs_...`).
- **SSR & Global App Shell (`resources/views/app.blade.php`, `resources/css/app.css`, `resources/js/components/app-shell.tsx`, `resources/js/components/app-sidebar.tsx`):** Menambahkan sinkronisasi `<link id="tenant-theme-fonts">`, atribut `data-theme-style` / `data-menu-style` / `data-menu-accent`, aturan CSS heading `--font-heading`, dan pemilihan varian sidebar (`inset`, `sidebar`, `floating`) secara dinamis di `AppSidebar`.
- **Frontend Theme Customizer & Live Preview (`resources/js/pages/tenant/theme/edit.tsx`, `resources/js/components/tenant/theme-preview-canvas.tsx`, `resources/js/lib/tenant-theme.ts`, `resources/js/types/tenant.ts`):** Merancang ulang halaman editor dengan panel kontrol ringkas di kiri (_Style_, _Base Color_, _Theme_ + kustom Hex/HSL, _Chart Color_, _Heading_, _Font_, _Icon Library: Lucide_, _Radius_, _Menu_, _Menu Accent_, tombol salin `--preset`, dialog _Open Preset_, _Shuffle_, dan dialog _Get Code_ CSS/JSON) serta kanvas pratinjau multi-kartu interaktif (_Terang_/_Gelap_) di kanan.
- **Pengujian (`tests/Feature/Tenant/TenantThemeTest.php`):** Menambahkan cakupan uji untuk round-trip preset code, URL font dinamis, token `--chart-*` & `--sidebar-accent` bold/inverted, output Blade SSR, dan validasi seluruh opsi tema baru.

### 2026-11-27

#### Ditambah — Langkah 3.3: Kamus Terminologi Dinamis (Terminology Engine)

**Verifikasi:** `php artisan test` -> **117 passed (946 assertions)**; `npm run build` -> **2365 modul (0 error)**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `vp check` -> **0 warning/error**; `pint --test` & `phpstan analyse` -> **0 error**.

- **FormRequest & OOP Service:** `app/Http/Requests/Tenant/UpdateTerminologyRequest.php` dan `app/Services/Tenant/TerminologyService.php` untuk pengelolaan kamus istilah JSON `terminology` pada `sys_tenants`, penggabungan non-destruktif terhadap 8 kunci istilah baku (`employee`, `unit`, `supervisor`, `delegation`, `attendance`, `leave`, `nip`, `office`), 4 template sektor instansi (_Instansi Pemerintah_, _Sekolah / Kampus_, _Klinik / Rumah Sakit_, _Perusahaan Swasta_), serta operasi `updateTerminology()` dan `resetTerminology()`.
- **Thin Controller, Routes & Seeder:** `app/Http/Controllers/Tenant/TerminologyController.php`, route `/tenant/terminology` (`tenant.terminology.edit|update|reset`) pada `routes/tenant/settings.php` dengan middleware eksplisit `permission:tenant_terminology.view|update`, serta menu `Kamus Terminologi` pada `database/seeders/TenantMenuSeeder.php`.
- **Shared Props, React Hook & UI:** Sharing `tenancy.terminology` pada `HandleInertiaRequests.php`, custom hook `useTerminology(key, defaultText)` & `useTerminologyMap()` di `resources/js/hooks/use-terminology.ts`, tipe `resources/js/types/{tenant,auth}.ts`, ikon `Languages` di `resources/js/lib/rbac-icons.ts`, halaman editor + pratinjau kalimat antarmuka `resources/js/pages/tenant/terminology/edit.tsx`, serta pengujian fitur di `tests/Feature/Tenant/TenantTerminologyTest.php`.

#### Ditambah — Langkah 3.2: Dynamic White-Label CSS Theme Engine

**Verifikasi:** `php artisan test` -> **114 passed (871 assertions)**; `npm run build` -> **2363 modul (0 error)**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `vp check` -> **0 warning/error**; `pint --test` & `phpstan analyse` -> **0 error**.

- **FormRequest & OOP Service:** `app/Http/Requests/Tenant/UpdateThemeConfigRequest.php` dan `app/Services/Tenant/ThemeCustomizerService.php` untuk validasi & normalisasi palet warna Hex/HSL (`#RGB`, `#RRGGBB`, `hsl(...)`) serta token `--radius`, kalkulasi otomatis kontras foreground WCAG (`#ffffff` / `#09090b`), adaptasi warna untuk dark mode, daftar preset instansi, pembaruan/reset `theme_config` di `sys_tenants`, dan formatting variabel CSS shadcn/ui.
- **Perbaikan VirtualColumn Cast (`app/Models/Tenant.php`):** Menghapus cast `'array'` ganda pada `theme_config` dan `terminology` karena `stancl/tenancy` `VirtualColumn` sudah menserialisasi atribut ke kolom JSON `data` secara native tanpa double JSON-encoding.
- **Thin Controller, Routes & Seeder:** `app/Http/Controllers/Tenant/ThemeController.php`, route `/tenant/theme` (`tenant.theme.edit|update|reset`) di `routes/tenant/settings.php` dengan proteksi `permission:tenant_theme.view|update`, serta menu `Tema & Tampilan` di `database/seeders/TenantMenuSeeder.php`.
- **Injeksi CSS Variabel & Frontend React:** Sharing `tenancy.current.theme` di `HandleInertiaRequests.php`, injeksi dinamis CSS variables pada `document.documentElement` (dengan `MutationObserver` untuk mode terang/gelap) di `resources/js/components/app-shell.tsx`, `<style id="tenant-theme-initial">` anti-FOUC di `resources/views/app.blade.php`, halaman editor + pratinjau langsung `resources/js/pages/tenant/theme/edit.tsx`, serta pengujian di `tests/Feature/Tenant/TenantThemeTest.php`.

#### Ditambah — Langkah 3.1: Profil Instansi & Pengaturan Identitas (White-Label Branding Dasar)

**Verifikasi:** `php artisan test` -> **111 passed (785 assertions)**; `npm run build` -> **2361 modul (0 error)**; `npm run types:check` (`tsc --noEmit`) -> **0 error**; `npm run check` (`vp check`) -> **92 file terformat, 0 warning/error**; `pint --test` & `phpstan analyse` -> **0 error**.

- **FormRequests (`app/Http/Requests/Tenant/`):** `UpdateTenantProfileRequest` (validasi `name`, `contact_email`, `phone`, `address`, `website`, `tagline` dengan otorisasi `tenant_profile.update`) dan `UploadLogoRequest` (validasi unggahan `logo`/`favicon` serta format MIME PNG/JPG/WebP/ICO).
- **OOP Service (`app/Services/Tenant/TenantProfileService.php`):** Pembaruan profil `sys_tenants` (`name`, `contact_email`, dan kolom virtual `phone`, `address`, `website`, `tagline`), unggah + resize otomatis via GD (`<= 512 px` logo, `<= 128 px` favicon) ke disk `public` berisolasi tenant, penghapusan berkas sebelumnya, serta `getAssetFilePath()` anti-traversal.
- **Thin Controller & Routes:** `app/Http/Controllers/Tenant/TenantProfileController.php` + `routes/tenant/settings.php` (`/tenant/profile` dilindungi `permission:tenant_profile.view|update` dan `/tenant-assets/{path}` untuk penyajian logo/favicon tenant).
- **Model, Seeder & Shared Props:** Penambahan `logoUrl()` / `faviconUrl()` pada `app/Models/Tenant.php`, menu `Profil Instansi` pada `database/seeders/TenantMenuSeeder.php`, dan sharing `logo_url` + `favicon_url` pada `app/Http/Middleware/HandleInertiaRequests.php`.
- **Frontend React & Feature Tests:** Halaman `resources/js/pages/tenant/profile/edit.tsx`, tipe `resources/js/types/tenant.ts`, pembaruan logo pada `resources/js/components/workspace-switcher.tsx`, sinkronisasi favicon dinamis di `resources/js/components/app-shell.tsx` & `resources/views/app.blade.php`, serta pengujian di `tests/Feature/Tenant/TenantProfileTest.php`.

### 2026-11-26

#### Ditambah — Langkah 2.5: User Management (Central & Tenant)

**Verifikasi:** _(Belum dijalankan di sandbox — `php`/`composer`/internet tidak tersedia; wajib verifikasi lokal: `php artisan db:seed --class=CentralMenuSeeder`, `php artisan tenants:seed --class=TenantMenuSeeder`, `php artisan test`, `npm run build`)_

**Routes (1-Level, Anti Bentrok URI)**

- `routes/central/rbac.php` — endpoint Central User Management (`/rbac/central-users`, `central.rbac.users.*`) dilindungi middleware `permission:users.*` & `PreventAccessFromTenantDomains`.
- `routes/tenant/rbac.php` — endpoint Tenant User Management (`/rbac/tenant-users`, `tenant.rbac.users.*`) dilindungi middleware `permission:users.*`, `InitializeTenancyBySubdomain`, & `PreventAccessFromCentralDomains`.

**FormRequests, OOP Services & Thin Controllers**

- `app/Http/Requests/Central/Rbac/StoreCentralUserRequest.php`, `UpdateCentralUserRequest.php`, `app/Http/Requests/Tenant/Rbac/StoreTenantUserRequest.php`, & `UpdateTenantUserRequest.php` — validasi ketat akun global, keanggotaan tenant (dukungan tautkan email eksisting tanpa password ulang), NIP opsional, dan peran aktif pada koneksi masing-masing.
- `app/Services/Rbac/CentralUserManagementService.php` — CRUD akun global & sinkronisasi peran Central, proteksi penghapusan akun sendiri, serta invalidasi cache `PermissionRegistrar` & `MenuService`.
- `app/Services/Rbac/TenantUserManagementService.php` — daftar keanggotaan `sys_tenant_user`, buat akun baru atau tautkan akun global ke tenant aktif, sinkronisasi peran Tenant & `org_members`, `toggleStatus()` dengan proteksi penonaktifan akun sendiri, serta invalidasi cache.
- `app/Http/Controllers/Central/Rbac/UserController.php` & `app/Http/Controllers/Tenant/Rbac/UserController.php` — Thin Controller mendelegasikan seluruh logika ke service layer.

**Seeders, Frontend React (shadcn/ui + Wayfinder) & Feature Test**

- `database/seeders/CentralMenuSeeder.php` & `database/seeders/TenantMenuSeeder.php` — menambahkan menu `Manajemen Pengguna` (`central.rbac.users.index` & `tenant.rbac.users.index`) beserta aksi izin `users.*`.
- `resources/js/types/rbac.ts` — menambahkan tipe `RbacRoleOption`, `CentralUserListItem`, `CentralUserDetail`, `TenantUserListItem`, & `TenantUserDetail`.
- `resources/js/pages/central/rbac/user/{index,form}.tsx` & `resources/js/pages/tenant/rbac/user/{index,form}.tsx` — halaman manajemen pengguna Central & Tenant (pencarian, filter peran/status, tabel desktop + kartu mobile, dialog konfirmasi hapus, toggle status aktif, dan form peran berbasis checkbox shadcn/ui).
- `tests/Feature/Rbac/UserManagementTest.php` — pengujian isolasi domain 404 lintas Central/Tenant, proteksi permission 403, CRUD Central User + proteksi self-delete, serta create/attach existing global user ke Tenant, update role, sinkronisasi `org_members`, dan toggle status + proteksi self-deactivate.

---

#### Ditambah — Langkah 2.4: Frontend React Universal RBAC (shadcn/ui) & Integrasi Dynamic Sidebar

**Verifikasi:** `php artisan test` → 104 passed, 665 assertions ✓ | `npm run build` → 2352 modules, 0 errors ✓ | `tsc --noEmit` → 0 errors ✓ | `vp lint` (13 file, 111 rules) → 0 warnings, 0 errors ✓ | `pint --test` → passed ✓

**Types, Hooks & Dynamic Sidebar**

- `resources/js/types/rbac.ts`, `resources/js/types/auth.ts`, & `resources/js/types/index.ts` — definisi tipe TypeScript eksplisit untuk pohon menu dinamis (`MenuNode`), manajemen menu/sort, menu actions, paginated standalone permissions, role summary/detail, dan matriks role.
- `resources/js/hooks/use-permission.ts` — hook `usePermission()` (`can()`, `canAny()`, `canAll()`) membaca `auth.permissions` dari Inertia shared props.
- `resources/js/lib/rbac-icons.ts`, `resources/js/components/nav-main.tsx`, & `resources/js/components/app-sidebar.tsx` — pemetaan ikon Lucide serta sidebar dinamis dari `auth.menus` mendukung parent-child collapsible (auto-expand saat submenu aktif) dan grup divider.

**Halaman Universal RBAC (`resources/js/pages/universal/rbac/`)**

- `menu/index.tsx`, `menu/form.tsx`, & `menu/sort.tsx` — daftar hierarki menu (pencarian, filter status, toggle aktif, dialog konfirmasi hapus, tabel desktop + kartu mobile), form tambah/ubah menu dengan pratinjau ikon & prefix izin, serta halaman urutkan menu via drag-and-drop maupun tombol/keyboard (naik, turun, indent, outdent).
- `permission/index.tsx` — 2 tab (_Menu Actions_ dengan collapsible per menu + dialog tambah/ubah aksi berpratinjau langsung `{prefix}.{action}`, serta _Standalone Permissions_ dengan pencarian, filter grup, paginasi, dan dialog CRUD).
- `role/index.tsx` & `role/form.tsx` — daftar peran (`users_count`, `menus_count`, `permissions_count`, badge proteksi `superadmin_saas`) dan form matriks pohon menu dengan checkbox _tri-state_ (`checked` / `indeterminate` / `unchecked`) untuk parent ↔ child ↔ semua aksi ↔ per-aksi serta grup standalone permissions.

**Feature Test**

- `tests/Feature/Rbac/UniversalRbacManagementTest.php` — menambah verifikasi eksistensi komponen halaman Inertia nyata untuk seluruh 6 halaman (`menu/index`, `menu/form`, `menu/sort`, `permission/index`, `role/index`, `role/form`).

---

#### Ditambah — Langkah 2.3: Backend Universal RBAC (FormRequest, Service, Thin Controller) & Shared Inertia Props

**Verifikasi:** `php artisan test` → 104 passed, 633 assertions ✓ | `npm run build` → 2335 modules, 0 errors ✓ | `tsc --noEmit` → 0 errors ✓ | `phpstan analyse` (file Langkah 2.3, level 7) → 0 errors ✓ | `pint --test` (file Langkah 2.3) → passed ✓

**FormRequests (`app/Http/Requests/Universal/Rbac/`)**

- `MenuRequest`, `MenuReorderRequest`, `MenuActionRequest`, `PermissionRequest`, & `RoleRequest` — validasi ketat input menu, urutan hierarki, aksi menu, standalone permission, serta peran & matriks pada koneksi DB aktif.

**OOP Services (`app/Services/Rbac/`)**

- `MenuManagementService` — CRUD menu, proteksi relasi induk-anak melingkar, sinkronisasi `permission_prefix` ke aksi/permission terikat, `toggleStatus()`, `reorder()` atomik dalam transaksi DB, serta invalidasi cache `MenuService` & `PermissionRegistrar`.
- `MenuActionManagementService` — CRUD aksi menu terkelompok beserta sinkronisasi otomatis baris `rbac_permissions` (`{prefix}.{action}`) dan pembersihan cache Spatie.
- `PermissionManagementService` — paginasi, filter pencarian/grup, dan CRUD standalone permissions (`doesntHave('menuAction')`) dengan penolakan perubahan izin terikat menu melalui endpoint standalone.
- `RoleManagementService` — CRUD role, penyedia matriks pohon menu + grup standalone permissions, sinkronisasi `rbac_menu_roles`, `rbac_menu_actions`, dan `rbac_permissions`, proteksi `superadmin_saas`, serta invalidasi cache per role.

**Thin Controllers, Routes & Shared Props**

- `app/Http/Controllers/Universal/Rbac/MenuController.php`, `MenuActionController.php`, `PermissionController.php`, & `RoleController.php` — Thin Controller mendelegasikan seluruh logika ke service layer.
- `routes/universal/rbac.php` — seluruh endpoint `/rbac/menus*`, `/rbac/menu-actions*`, `/rbac/permissions*`, dan `/rbac/roles*` dilindungi eksplisit oleh middleware Spatie (`permission:menus.*`, `permission:permissions.*`, `permission:roles.*`).
- `app/Http/Middleware/HandleInertiaRequests.php` & `resources/js/types/auth.ts` — men-share `auth.permissions` dan `auth.menus` (dari `MenuService`) secara otomatis ke seluruh halaman React.

**Feature Test**

- `tests/Feature/Rbac/UniversalRbacManagementTest.php` — 4 test cases (30+ skenario assertions) meliputi redirect guest Central vs Tenant, proteksi 403 & isolasi izin antar koneksi, CRUD + toggle + reorder menu dengan invalidasi cache, sinkronisasi otomatis `rbac_menu_actions` ↔ `rbac_permissions`, CRUD standalone permissions, CRUD role + proteksi `superadmin_saas`, serta verifikasi `auth.permissions` & `auth.menus` di Central dan Tenant.

---

#### Ditambah — Langkah 2.2: Fondasi Spatie RBAC, Migrasi Central & Tenant (`rbac_*`), Model & Seeder

**Verifikasi:** `php artisan test` → 100 passed, 518 assertions ✓ | `npm run build` → 2335 modules, 0 errors ✓ | `tsc --noEmit` → 0 errors ✓ | `phpstan analyse` (file Langkah 2.2, level 7) → 0 errors ✓ | `pint --test` (file Langkah 2.2) → passed ✓

**Package, Konfigurasi & Migrasi Identik (Central & Tenant)**

- `composer.json` & `config/permission.php` — memasang `spatie/laravel-permission` v8.5.0 dengan konfigurasi tabel berprefix `rbac_*` (`rbac_roles`, `rbac_permissions`, `rbac_model_has_permissions`, `rbac_model_has_roles`, `rbac_role_has_permissions`) serta model kustom `App\Models\Role` & `App\Models\Permission`.
- `database/migrations/2026_11_26_000001_create_rbac_tables.php`, `database/migrations/2026_11_26_000002_create_rbac_menus_tables.php`, `database/migrations/tenant/2026_11_26_000001_create_rbac_tables.php`, & `database/migrations/tenant/2026_11_26_000002_create_rbac_menus_tables.php` — skema identik Central DB & Tenant DB dengan primary key ULID pada `rbac_roles`, `rbac_permissions`, `rbac_menus`, `rbac_menu_actions`, kolom `group` nullable pada `rbac_permissions`, `rbac_menu_roles`, dan `model_id` bertipe `unsignedBigInteger` menyesuaikan `users.id`.

**Model, Trait Tenant-Aware & Service**

- `app/Models/Role.php`, `app/Models/Permission.php`, `app/Models/Menu.php`, & `app/Models/MenuAction.php` — model ULID tanpa `CentralConnection` agar otomatis mengikuti koneksi DB aktif; `Permission::scopeStandalone()` (`doesntHave('menuAction')`) dan `Role::assignedUsersCount()`.
- `app/Concerns/HasTenantAwareRoles.php` & `app/Models/User.php` — membungkus `Spatie\Permission\Traits\HasRoles` dengan override `newRelatedInstance()` dan sinkronisasi konteks agar relasi `roles()` dan `permissions()` selalu membaca/menulis pada koneksi DB aktif meski `User` memakai `CentralConnection`.
- `app/Services/Rbac/MenuService.php` — penyusun pohon menu aktif sesuai role dengan cache terisolasi `menus:{tenant_id|central}:{user_id}`, `invalidateForUser()`, `invalidateForRole()`, dan `invalidateAllInContext()`.
- `app/Providers/TenancyServiceProvider.php`, `config/tenancy.php`, `app/Providers/AppServiceProvider.php`, & `bootstrap/app.php` — mengaktifkan `Jobs\SeedDatabase` dengan `TenantDatabaseSeeder`, mereset cache `PermissionRegistrar` dan relasi auth user saat perpindahan konteks tenancy, serta mengikat alias middleware `role`, `permission`, `role_or_permission` ke Spatie.

**Seeder Idempoten & Feature Test**

- `database/seeders/Concerns/SeedsCrudMenus.php`, `CentralRolesAndPermissionsSeeder.php`, `CentralMenuSeeder.php`, `TenantRolesAndPermissionsSeeder.php`, `TenantMenuSeeder.php`, `TenantDatabaseSeeder.php`, & `CentralDatabaseSeeder.php` — seeding non-destruktif (`updateOrCreate` & `syncWithoutDetaching`) dalam transaksi DB untuk Central (`superadmin_saas`) dan Tenant (5 role bawaan: `superadmin_saas`, `admin_tenant`, `verifier`, `member`, `kiosk`).
- `tests/Feature/Rbac/UniversalSpatieRbacTest.php` — 6 test cases mencakup skema identik Central/Tenant + ULID, idempotency seeder, auto-seeding tenant baru, isolasi `HasTenantAwareRoles` lintas Central/Tenant A/Tenant B, caching & invalidasi `MenuService`, serta penegakan middleware `permission:*` Spatie. _(Kode RBAC pra-Spatie lama dibersihkan agar tidak bentrok dengan implementasi Langkah 2.3–2.4)._

---

#### Ditambah — Langkah 2.1: Arsitektur 3-Layer Routing Berbasis Middleware (Flat 1-Level Folder)

**Verifikasi:** `php artisan test` → 114 passed, 529 assertions ✓ | `npm run build` → 2340 modules, 0 errors ✓ | `tsc --noEmit` → 0 errors ✓ | `phpstan analyse` (file Langkah 2.1, level 7) → 0 errors ✓ | `pint --test` (file Langkah 2.1) → passed ✓

**RouteLoader, Middleware & Konfigurasi Prioritas**

- `app/Support/RouteLoader.php` — helper `RouteLoader::load($context)` untuk memuat file `*.php` langsung pada level pertama `routes/{context}/` (`File::files()`, tanpa rekursi subfolder).
- `app/Http/Middleware/Universal/EnsureKnownDomain.php` — middleware universal yang memastikan host termasuk `tenancy.central_domains` atau tenant sudah terinisialisasi, selain itu mengembalikan `404`.
- `app/Http/Middleware/InitializeTenancyBySubdomainIfApplicable.php` — menangkap `TenantCouldNotBeIdentifiedException | NotASubdomainException` agar penolakan domain tak dikenal ditangani konsisten oleh `EnsureKnownDomain` / `PreventAccessFromTenantDomains` sebagai `404`.
- `bootstrap/app.php` — mengatur prioritas middleware (`InitializeTenancyBySubdomainIfApplicable` setelah `StartSession`; `EnsureKnownDomain` & `PreventAccessFromTenantDomains` sebelum `AuthenticatesRequests`), menyiapkan registrasi alias middleware Spatie (`role`, `permission`, `role_or_permission`), serta merender `TenantCouldNotBeIdentifiedException | NotASubdomainException` sebagai `404`.

**Penataan Ulang 3-Layer Route (Flat 1-Level)**

- `routes/web.php` & `routes/tenant.php` — memisahkan grup Central (`PreventAccessFromTenantDomains` → `RouteLoader::load('central')`), Universal (`EnsureKnownDomain` → `RouteLoader::load('universal')`), dan Tenant (`web`, `InitializeTenancyBySubdomain`, `PreventAccessFromCentralDomains` → `RouteLoader::load('tenant')`) tanpa `Route::domain()`.
- `routes/central/home.php` & `routes/central/auth.php` — route khusus domain central (`/`, `/workspace*`, `/logout-all`, `/auth/sso/*`, `/auth/otp*`).
- `routes/tenant/auth.php` — route khusus subdomain tenant (`/sso/login`, `/sso/callback`, `/sso/logout`, `/sso/switch`).
- `routes/universal/dashboard.php`, `routes/universal/settings.php`, & `routes/universal/rbac.php` — route universal yang berjalan di Central maupun Tenant (`/dashboard`, `/settings/*`, `/settings/roles*`, `.well-known/passkey-endpoints`); `routes/settings.php` lama dihapus.

**Feature Test**

- `tests/Feature/Routing/ThreeLayerRoutingTest.php` & `tests/Feature/Rbac/RoleBuilderTest.php` — verifikasi isolasi Central, Tenant, dan Universal lintas seluruh `central_domains`, penolakan `404` untuk domain/subdomain tak dikenal sebelum redirect `auth`, tidak adanya binding `Route::domain()`, serta struktur flat 1-level di `RouteLoader`.

---

#### Ditambah — Langkah 1.4: Multi-Tenant Workspace Picker, SP-Initiated SSO (`state`) & Signed Single Logout (SLO)

**Verifikasi:** `php artisan test` → 109 passed, 431 assertions ✓ | `npm run build` → 2340 modules, 0 errors ✓ | `tsc --noEmit` → 0 errors ✓ | `phpstan analyse` (file Langkah 1.4, level 7) → 0 errors ✓ | `pint --test` (file Langkah 1.4) → passed ✓

**SP-Initiated SSO (`state`) & Signed SLO**

- `bootstrap/app.php` — konfigurasi `$middleware->redirectGuestsTo(...)` agar guest di subdomain tenant otomatis diarahkan ke `tenant.sso.login` (bukan `/login` lokal).
- `app/Http/Requests/Central/Auth/SsoAuthorizeRequest.php` & `app/Http/Requests/Auth/SsoCallbackRequest.php` — validasi `domain` + `state` (40 karakter) untuk SP-initiated authorize serta parameter `state` opsional pada `/sso/callback`.
- `app/Services/Auth/SsoService.php` — menambah `initiateSpLogin()`, `authorizeSpInitiated()`, validasi `hash_equals` anti-CSRF `state` pada `validateAndLogin()`, mempertahankan `url.intended` untuk `/auth/sso/authorize` pada `resolvePostLoginResponse()`, `logoutTenantAndRedirectToCentralSlo()`, `createCentralSloUrl()`, serta perbaikan `resolveCentralRootDomain()` saat dipanggil dari subdomain tenant.
- `app/Http/Controllers/Tenant/Auth/SsoClientController.php` & `routes/tenant.php` — endpoint `GET /sso/login` (`tenant.sso.login`), `POST /sso/switch` (`tenant.sso.switch`), dan `POST /sso/logout` (`tenant.sso.logout`) yang menghapus sesi lokal tenant lalu memicu `Inertia::location` ke signed URL Central SLO.
- `app/Http/Controllers/Central/Auth/SsoAuthorizeController.php`, `app/Http/Controllers/Central/Auth/SsoLogoutController.php`, `app/Http/Controllers/Auth/SsoCallbackController.php`, & `app/Http/Responses/LogoutResponse.php` — endpoint Central `GET /auth/sso/authorize` (`auth`, `throttle:30,1`) dan `GET /auth/sso/logout` (`signed:relative`), validasi `state` pada callback, serta penyatuan jalur SLO melalui `SsoService::createCentralSloUrl()`.

**Workspace Picker, Instansi Switcher & Shared Props**

- `app/Http/Requests/Central/Auth/SwitchTenantRequest.php`, `app/Http/Controllers/Central/Auth/WorkspaceController.php`, & `app/Services/Auth/WorkspaceService.php` — pemindahan FormRequest dan Thin Controller ke namespace `Central\Auth` untuk pemilih instansi (`workspace.picker`), switch instansi (`workspace.switch`), dan `logout-all`.
- `app/Models/Domain.php` & `app/Http/Middleware/HandleInertiaRequests.php` — deklarasi relasi generic `Domain::tenant()` untuk Larastan serta shared prop `tenancy` (`current` dan `tenants`) ke seluruh halaman React.
- `resources/js/types/auth.ts` & `resources/js/types/global.d.ts` — tipe TypeScript `TenantSummary` dan `TenancyState` pada shared Inertia props.
- `resources/js/components/workspace-switcher.tsx`, `resources/js/components/app-sidebar.tsx`, `resources/js/components/user-menu-content.tsx`, & `resources/js/pages/auth/tenant-picker.tsx` — komponen dropdown _Instansi Switcher_ pada sidebar, pengarah logout subdomain ke `tenant.sso.logout`, serta penyempurnaan kartu pemilih instansi (inline error alert, empty state informatif, dan `tabular-nums`).

**Feature Test**

- `tests/Feature/Auth/WorkspacePickerTest.php`, `tests/Feature/Auth/SsoHandshakeTest.php`, & `tests/Feature/Rbac/RoleBuilderTest.php` — pengujian `redirectGuestsTo` ke `tenant.sso.login`, penerbitan & validasi `state` (`hash_equals`) untuk mencegah login CSRF, SP-initiated `url.intended`, switch instansi dari subdomain tenant, Signed SLO + penolakan URL unsigned/expired, serta shared Inertia props `tenancy`.

---

### 2026-11-25

#### Ditambah — Langkah 2.3: Custom Role Builder UI & 2-Tier Permission Engine

**Verifikasi:** `phpstan analyse` (modul RBAC, level 7) → 0 errors ✓ | `tsc --noEmit` → 0 errors ✓ | `npm run build` → 2339 modules, 0 errors ✓ | `php artisan test` → 100 passed, 368 assertions ✓

**Models, Gate & Middleware**

- `app/Models/Role.php` & `app/Models/Member.php` — perbaikan relasi `BelongsToMany` `menuBoundPermissions()`, `globalPermissions()`, `members()`, serta helper `scopeActive()`, `findActiveForUser()`, `assignRole()`, dan `syncRoles()`.
- `app/Services/Rbac/PermissionService.php` — evaluator 2-tier permission (`allows()`, `allowsAny()`, `hasKnownPermission()`, `getEffectivePermissionsForUser()`) dengan memoization per tenant+user, bypass untuk `superadmin_saas`, serta kewajiban izin `view` aktif untuk aksi menu-bound non-`view`.
- `app/Http/Middleware/EnsureHasPermission.php` & `bootstrap/app.php` — middleware alias `permission` dengan dukungan sintaks OR (`permission:settings.roles.view|manage_tenant`).
- `app/Providers/AppServiceProvider.php` — registrasi singleton `PermissionService`, `Gate::define('has-permission', ...)`, serta `Gate::before()` agar `$user->can()` / `Gate::allows()` bekerja langsung untuk permission tenant.

**FormRequests, OOP Service, Thin Controller & Routes**

- `app/Http/Requests/Rbac/StoreRoleRequest.php` & `app/Http/Requests/Rbac/UpdateRolePermissionsRequest.php` — validasi input role & permission beserta method `payload()` bertipe ketat.
- `app/Services/Rbac/RoleBuilderService.php` — CRUD role transaksional, pembentuk matriks 2-tier (`getPermissionMatrix()`), auto-slug unik, proteksi penghapusan role sistem (`is_system`), dan auto-inclusion izin `view` untuk aksi menu-bound non-`view`.
- `app/Http/Controllers/Rbac/RoleController.php` & `routes/tenant.php` — Thin Controller (`index`, `create`, `store`, `edit`, `update`, `destroy`) dengan proteksi middleware `permission` per aksi pada subdomain tenant.

**Frontend (Inertia React + shadcn/ui)**

- `resources/js/pages/settings/roles/index.tsx` — daftar peran bawaan & kustom, pencarian & filter jenis peran, tabel desktop + kartu mobile, dialog konfirmasi hapus peran kustom.
- `resources/js/pages/settings/roles/role-editor.tsx` — editor peran & matriks 2-tier (Tier 1: matriks menu dengan auto-toggle `view` saat aksi lain dipilih; Tier 2: daftar izin global lintas modul), dukungan layout responsif desktop/mobile.
- `resources/js/app.tsx` & `resources/css/app.css` — routing layout lebar penuh (`AppLayout`) untuk `settings/roles/*` serta base CSS `cursor: pointer` / `cursor: not-allowed` untuk elemen interaktif.

**Feature Test**

- `tests/Feature/Rbac/RoleBuilderTest.php` — 10 test cases (isolasi central domain, redirect guest, 403 akses tanpa izin, akses `admin_tenant` & custom role `settings.roles.view`, auto-slug + auto-include `view` pada Tier-1, proteksi slug & penghapusan role sistem, penegakan 2-tier via `Gate` & `PermissionService`, dan rendering Inertia editor).

---

#### Ditambah — Langkah 2.2: Master Registry Menu & Non-Destructive Sync

**Verifikasi:** `php artisan test` → 90 passed, 298 assertions ✓ | `npm run build` → 2334 modules, 0 errors ✓

**Config**

- `config/presentify-menus.php` — master registry 17 menu sistem: Dashboard, Presensi (Catat/Riwayat/Izin), Persetujuan, Laporan, Pengaturan (Organisasi, Peran, Menu, Kebijakan, Profil, Tema, Workflow, Audit). Setiap entri memiliki `key` immutable, `permissions` list untuk Tier-1, dan `parent` reference.

**OOP Service**

- `app/Services/Rbac/MenuSyncService.php` — sinkronisasi non-destructive: upsert menu sistem dari registry, **tidak menimpa** `custom_label`, `icon`, `sort_order` yang telah dikustomisasi tenant; upsert menu-bound permissions otomatis sesuai action list; idempotent (aman dijalankan berulang).

**Artisan Command**

- `app/Console/Commands/SyncMenusCommand.php` — `tenants:sync-menus [--tenant=UUID]`: menjalankan `MenuSyncService::sync()` untuk semua tenant atau tenant tertentu, dengan progress bar.

**Feature Test**

- `tests/Feature/Rbac/MenuSyncServiceTest.php` — 10 test cases: jumlah menu sesuai registry, jumlah permission menu-bound, hierarki parent_id benar, non-destructive pada `custom_label`/`icon`/`sort_order`, idempotency, pemulihan `label` sistem, isolasi permission global, konvensi nama `key.action`.

---

#### Ditambah — Langkah 2.1: Migrasi & Model Tenant RBAC (`org_members` & `rbac_*`)

**Verifikasi:** `php artisan test` → 80 passed, 286 assertions ✓ | `npm run build` → 2334 modules, 0 errors ✓

**Migrasi Tenant DB** (`database/migrations/tenant/`)

- `2026_11_25_000001_create_org_members_table.php` — tabel `org_members`: member lokal instansi, NIP unik, penempatan `unit_id`, status, soft-deletes.
- `2026_11_25_000002_create_rbac_menus_table.php` — tabel `rbac_menus`: master menu sistem dengan `key` immutable, hierarki `parent_id`, `custom_label` untuk overriding label per tenant, `sort_order`.
- `2026_11_25_000003_create_rbac_roles_table.php` — tabel `rbac_roles`: 5 role standar dengan flag `is_system` (tidak bisa dihapus).
- `2026_11_25_000004_create_rbac_permissions_table.php` — tabel `rbac_permissions`: 2-tier permission (`menu_id != null` = menu-bound Tier-1; `menu_id = null` = global Tier-2).
- `2026_11_25_000005_create_rbac_role_has_permissions_table.php` — pivot `rbac_role_has_permissions`: relasi many-to-many role ↔ permission.
- `2026_11_25_000006_create_rbac_model_has_roles_table.php` — pivot `rbac_model_has_roles`: relasi polymorphic member ↔ role.

**Eloquent Models** (`app/Models/`)

- `Member.php` (`org_members`) — relasi `unit()`, `roles()` (via pivot polymorphic), helper `hasRole()` & `hasPermission()`.
- `Menu.php` (`rbac_menus`) — relasi `parent()`, `children()`, `permissions()`, accessor `getDisplayLabelAttribute()` (custom_label > label).
- `Role.php` (`rbac_roles`) — relasi `permissions()`, helper `givePermissions()` & `syncPermissions()`.
- `Permission.php` (`rbac_permissions`) — relasi `menu()`, `roles()`, helper `isGlobal()` & `isMenuBound()`.

**Seeder**

- `database/seeders/RbacSeeder.php` — upsert idempotent 5 role sistem (superadmin_saas, admin_tenant, verifier, member, kiosk) + 6 global permission + matriks assignment per role.

---

#### Ditambah — Langkah 1.4: Multi-Tenant Workspace Picker & Single Logout (SLO)

**Verifikasi:** `phpstan analyse` (file Langkah 1.4, level 7) → 0 errors ✓ | `php artisan test` → 77 passed, 277 assertions ✓ | `tsc --noEmit` → 0 errors ✓ | `npm.cmd run build` → 2333 modules ✓

**Backend (FormRequest, Service, Controller & Routes)**

- `app/Http/Requests/Auth/SwitchTenantRequest.php` — validasi `tenant_id` terhadap daftar tenant aktif milik pengguna pada `sys_tenant_user`.
- `app/Services/Auth/WorkspaceService.php` — `getActiveTenants()`, `switchTenant()` (menerbitkan token SSO melalui `SsoService` dan mengarahkan ke callback subdomain), serta `singleLogout()` (logout guard `web`, invalidasi & regenerasi token sesi, redirect ke login).
- `app/Http/Controllers/Auth/WorkspaceController.php` — Thin Controller (`index`, `switch`, `logout`) yang mendelegasikan proses ke `WorkspaceService` dan merender `auth/tenant-picker`.
- `routes/web.php` — mendaftarkan `GET /workspace` (`workspace.picker`), `POST /workspace/switch` (`workspace.switch`) dengan middleware `auth` + `PreventAccessFromTenantDomains`, serta `POST /logout-all` (`logout.slo`).

**Frontend & Test**

- `resources/js/pages/auth/tenant-picker.tsx` — halaman pemilih instansi menggunakan komponen shadcn/ui `Card`, form switch instansi via Wayfinder (`switchMethod.url()`), state kosong, dan tombol Single Logout (`logoutSlo.url()`).
- `tests/Feature/Auth/WorkspacePickerTest.php` — 11 test cases (tampilan picker multi-tenant, atribut tenant, redirect guest, isolasi 404 di subdomain tenant, switch tenant ke SSO callback, penolakan tenant tidak sah/non-aktif, dan Single Logout), serta penyesuaian `tests/Feature/Auth/SsoHandshakeTest.php`.

#### Diperbarui — Isolasi Route Central dari Subdomain Tenant

**Verifikasi:** `pint --test` ✓ | `phpstan analyse` → 0 errors ✓ | `php artisan test` → 66 passed, 231 assertions ✓ | `npm run build` → 2330 modules ✓

- `app/Http/Middleware/PreventAccessFromTenantDomains.php` _(baru)_ — mengembalikan `404` jika route central-only diakses melalui subdomain tenant (dengan pengecualian route `logout` agar pengguna tenant tetap dapat keluar sesi).
- `routes/web.php` & `config/fortify.php` — memasang `PreventAccessFromTenantDomains` pada landing page `/`, endpoint OTP `/auth/otp*`, serta route autentikasi Fortify (`/login`, `/register`, `/forgot-password`, `/reset-password`).
- `tests/Feature/Auth/SsoHandshakeTest.php` — menambah verifikasi bahwa akses ke `/`, `/login`, `/register`, dan `/auth/otp` melalui subdomain tenant mengembalikan `404`.

#### Ditambah — Langkah 1.3: One-Time SSO Token & Handshake Subdomain

**Verifikasi:** `pint --test` (file Langkah 1.3) ✓ | `phpstan analyse` (file terkait, level 7) → 0 errors ✓ | `php artisan test` → 65 passed, 227 assertions ✓ | `npm run build` → 2330 modules ✓

**Service, Request & Controller**

- `app/Services/Auth/SsoService.php` — penerbitan one-time SSO token 64-hex (hash SHA-256 di `auth_sso_tokens`, TTL 60 detik), builder URL subdomain (mendukung host `app.*` dan port non-standar), `validateAndLogin()` dalam transaksi Central DB (`lockForUpdate()`) yang langsung menghapus token setelah digunakan/invalid, memperbarui `sys_tenant_user.last_accessed_at`, mengautentikasi sesi lokal, serta `resolvePostLoginResponse()` (auto-redirect via `Inertia::location` bagi user 1 tenant aktif).
- `app/Http/Requests/Auth/SsoCallbackRequest.php` — validasi parameter `token` (`required`, `string`, `size:64`).
- `app/Http/Controllers/Auth/SsoCallbackController.php` — Thin Controller invokable menerima callback `/sso/callback` pada route tenant, memanggil `SsoService::validateAndLogin()`, dan mengarahkan ke dashboard tenant.
- `app/Http/Responses/LoginResponse.php` & `app/Providers/FortifyServiceProvider.php` — mengikat kontrak `LoginResponse` & `TwoFactorLoginResponse` Fortify serta memperbarui `OtpVerificationController@store` agar seluruh alur login terpusat (Password, 2FA, dan OTP Email) memakai `SsoService::resolvePostLoginResponse()`.

**Tenancy, Middleware & Model Central DB**

- `bootstrap/providers.php` — mendaftarkan `App\Providers\TenancyServiceProvider::class`.
- `app/Http/Middleware/InitializeTenancyBySubdomainIfApplicable.php` & `bootstrap/app.php` — middleware pada group `web` yang menginisialisasi tenancy + `ScopeSessions` ketika request datang melalui subdomain tenant, dan memastikan tenancy kembali berakhir pada request domain central.
- `routes/tenant.php` — mendaftarkan `GET /sso/callback` (`tenant.sso.callback`) dengan middleware `InitializeTenancyBySubdomain` + `PreventAccessFromCentralDomains`.
- `app/Models/User.php`, `app/Models/TenantUser.php`, `app/Models/OtpToken.php`, `app/Models/SsoToken.php`, `app/Models/Tenant.php`, `app/Models/Domain.php` — menambahkan trait `CentralConnection` agar tabel Central DB tetap terbaca saat koneksi default beralih ke DB tenant, memperbaiki relasi generic Larastan (termasuk `Tenant::domains()` dan `Tenant::getCustomColumns()`), serta menyelaraskan tipe UUID string `target_tenant_id`.
- `config/tenancy.php`, `database/seeders/CentralDatabaseSeeder.php`, `.gitignore` — menambahkan `app.presentify.test` ke `central_domains`, menyelaraskan domain seeder menjadi label subdomain (`disdukcapil`, `sman1contoh`) untuk `InitializeTenancyBySubdomain`, dan mengabaikan SQLite tenant DB testing/lokal di `.gitignore`.

**Test**

- `tests/Feature/Auth/SsoHandshakeTest.php` — 13 test cases mencakup: user 0 tenant tetap di dashboard central, redirect otomatis user 1 tenant via Password & OTP login, respons Inertia `409 X-Inertia-Location`, penolakan tenant/keanggotaan non-aktif, fallback user multi-tenant, handshake token valid & pembersihan token instan, proteksi replay, token kedaluwarsa, token lintas tenant, keanggotaan dicabut, isolasi `/sso/callback` dari domain central (404), validasi token, dan resolusi URL `app.*`.

### 2026-11-24

#### Ditambah — Langkah 1.2: Central Auth dengan OTP Email 6-Digit (Tuntas)

**Verifikasi:** `php artisan test` → 52 passed, 173 assertions ✓ | `npm run build` → 2330 modules ✓

**Service & Requests**

- `app/Services/Auth/OtpService.php` — generasi kode 6-digit kriptografis (`random_int`), hashing SHA-256, TTL 5 menit, rate limiting 3 percobaan/menit via `RateLimiter`, invalidasi token aktif sebelumnya saat generate baru.
- `app/Http/Requests/Auth/SendOtpRequest.php` — validasi `email` wajib & exists di tabel `users`.
- `app/Http/Requests/Auth/VerifyOtpRequest.php` — validasi `code` wajib, `digits:6`.

**Notification**

- `app/Notifications/Auth/OtpCodeNotification.php` — mail notification dengan subject, greeting, kode OTP, dan TTL.

**Controller**

- `app/Http/Controllers/Auth/OtpVerificationController.php` — Thin Controller: 3 method (`show`, `send`, `store`). Delegasi ke `OtpService`, otomatis login ke sesi aplikasi via `Auth::login($user)` dan regenerasi session ID setelah OTP tervalidasi.

**Routes**

- `routes/web.php` — 3 route di middleware `guest`: `GET /auth/otp`, `POST /auth/otp`, `POST /auth/otp/send`.

**Frontend**

- `resources/js/pages/auth/login.tsx` — integrasi switcher metode masuk ("Kata Sandi" dan "Kode OTP Email") dengan sinkronisasi nilai email saat berpindah mode, submit form OTP ke `send.form`, tombol outline peralihan, dan tata letak responsif bebas slop.
- `resources/js/pages/auth/verify-otp.tsx` — halaman verifikasi Inertia React dengan shadcn `InputOTP` (6 slot), toast notifikasi `sonner`, form kirim ulang kode terintegrasi, dan tautan kembali ke login.

**Test**

- `tests/Feature/Auth/OtpVerificationTest.php` — 10 test case: generate hash, verify valid OTP, expired OTP, used OTP, rate limiting, send route notification, show route accessible, no-session rejection, invalidate previous token, serta autentikasi sesi user saat verifikasi berhasil.

#### Diperbarui — Migrasi ke stancl/tenancy (penyesuaian Langkah 1.1)

**Package**

- `stancl/tenancy` v3.10.1 diinstall (`stancl/virtualcolumn`, `stancl/jobpipeline` sebagai dependency).

**Migrasi — dimodifikasi / ditambah**

- `2019_09_15_000010_create_sys_tenants_table.php` — menggantikan migrasi manual lama; `sys_tenants` kini memakai UUID string PK dan kolom `data` JSON untuk virtual columns (theme_config, terminology, logo_path, favicon_path).
- `2019_09_15_000020_create_sys_domains_table.php` — tabel `sys_domains` (FK ke `sys_tenants.id` string UUID); menggantikan tabel `domains` default stancl.
- `2026_11_24_000002_create_sys_tenant_user_table.php` — FK `tenant_id` diubah dari `bigint` menjadi `string` agar kompatibel dengan UUID `sys_tenants.id`.

**Model Eloquent — diperbarui / ditambah**

- `app/Models/Tenant.php` — kini extends `BaseTenant` (stancl) + traits `HasDatabase` + `HasDomains`; virtual columns `theme_config`, `terminology`, `logo_path`, `favicon_path` disimpan di kolom `data` JSON via VirtualColumn.
- `app/Models/Domain.php` _(baru)_ — extends `BaseDomain` (stancl), `protected $table = 'sys_domains';`.
- `app/Models/TenantUser.php` — `tenant_id` diubah ke `string`.

**Konfigurasi & Provider**

- `config/tenancy.php` — dikonfigurasi dengan model `Tenant` & `Domain` kustom, `central_domains`, dan prefix DB `presentify_tenant_`.
- `app/Providers/TenancyServiceProvider.php` — dirapikan (typed return, komentar slop dihapus).
- `routes/tenant.php` — middleware diubah ke `InitializeTenancyBySubdomain` + `PreventAccessFromCentralDomains`.
- `database/seeders/CentralDatabaseSeeder.php` — seeder menggunakan `$tenant->domains()->create()` via stancl HasDomains.

**Verifikasi**

- `php artisan test`: 42 passed, 147 assertions ✓
- `npm run build`: built in 18.48s, 2328 modules ✓

**Migrasi (Central DB)**

- `database/migrations/2026_11_24_000001_create_sys_tenants_table.php` — tabel `sys_tenants` menyimpan profil instansi, konfigurasi tema, dan kamus terminologi.
- `database/migrations/2026_11_24_000002_create_sys_tenant_user_table.php` — pivot `sys_tenant_user` memetakan user global ke tenant.
- `database/migrations/2026_11_24_000003_create_auth_otp_tokens_table.php` — tabel `auth_otp_tokens` menyimpan hash SHA-256 token OTP email (TTL 5 menit).
- `database/migrations/2026_11_24_000004_create_auth_sso_tokens_table.php` — tabel `auth_sso_tokens` menyimpan one-time SSO token (TTL 30–60 detik, single-use).

**Model Eloquent**

- `app/Models/Tenant.php` — model `sys_tenants` dengan casting JSON untuk `theme_config` dan `terminology`, relasi ke `User` dan `TenantUser`.
- `app/Models/TenantUser.php` — model `sys_tenant_user` dengan relasi `tenant()` dan `user()`.
- `app/Models/OtpToken.php` — model `auth_otp_tokens` dengan method `isValid()` untuk validasi TTL dan status penggunaan.
- `app/Models/SsoToken.php` — model `auth_sso_tokens` dengan method `isValid()` dan relasi ke `Tenant` via `targetTenant()`.
- `app/Models/User.php` — ditambah relasi `tenants()`, `activeTenants()`, `tenantUsers()`, `otpTokens()`, `ssoTokens()` ke model-model Central DB.

**Seeder**

- `database/seeders/CentralDatabaseSeeder.php` — seeder 2 user (Superadmin, Demo User), 2 tenant contoh (Dinas Kependudukan & SMA Negeri 1) lengkap dengan konfigurasi tema dan terminologi awal.
- `database/seeders/DatabaseSeeder.php` — diperbarui untuk memanggil `CentralDatabaseSeeder`.

**Verifikasi**

- `php artisan test`: 42 passed, 147 assertions ✓
- `npm run build`: built in 20.18s, 2328 modules ✓
