# Rencana Implementasi Bertahap: Fase 5 (Modular Multi-Dashboard & Restrukturisasi Sidebar)

Dokumen ini adalah rencana teknis bertahap untuk membangun arsitektur **Multi-Dashboard Modular** (Central SaaS & Tenant) lengkap dengan visualisasi chart, KPI widget, dan tabel operasional, serta merestrukturisasi **Menu Navigation Sidebar** berdasarkan pembaruan **PRD Fase 5 (F5.1–F5.4)** pada `docs/prd.md` dan pedoman arsitektur operasional `AGENTS.md`.

---

## 1. Ringkasan & Tujuan Fase 5

1. **Restrukturisasi Sidebar & Fondasi Chart UI (PRD F5.1):** Memperbarui `CentralMenuSeeder` dan `TenantMenuSeeder` agar **Dashboard** menjadi _parent menu_ bertipe _collapsible_ dengan sub-menu khusus per domain operasional, memperbaiki pengelompokan divider (`Pemantauan & Analitik`, `Operasional SaaS`, `Sistem & Akses`), menyingkat label yang terpotong (_truncated_), serta memasang fondasi komponen grafik (`recharts` + `components/ui/chart.tsx`).
2. **Modular Central SaaS Dashboards (PRD F5.2):** Memecah pemantauan Central ke dalam 5 sub-dashboard terisolasi (`Executive Overview`, `Tenant Operations`, `AI & Quota Analytics`, `Security & Audit`, dan `System Health & Queue`) agar query agregat tetap ringan dan fokus.
3. **Modular Tenant Operational Dashboards (PRD F5.3):** Membangun 5 sub-dashboard operasional pada domain Tenant (`Daily Attendance Pulse`, `Approvals & Requests`, `Integrity & Fraud Monitor`, `Kiosk & Offline Sync`, dan `Unit & Discipline Analytics`) yang menghormati cakupan role (`member`, `verifier`, `admin_tenant`) dan mendukung pintasan **AI Command Bar**.
4. **Kontrol Akses Granular & Optimasi Query Dashboard (PRD F5.4):** Menambahkan izin granular per tipe dashboard di `CentralRolesAndPermissionsSeeder` dan `TenantRolesAndPermissionsSeeder` serta _short-TTL caching_ agar agregasi grafik lintas tabel tetap responsif.

---

## 2. Aturan Arsitektur & Operasional (Sesuai `AGENTS.md`)

- **Isolasi Central vs Tenant DB:** Seluruh service dashboard Central (`App\Services\Central\Dashboard\*`) hanya membaca model Central (`CentralConnection`), sedangkan service dashboard Tenant (`App\Services\Tenant\Dashboard\*`) berjalan ketat dalam konteks `tenancy()->initialized`.
- **3-Layer Routing Flat 1-Level:**
    - Rute sub-dashboard Central ditempatkan di `routes/central/dashboard.php` (atau `routes/central/operations.php`) dengan prefix `/dashboard/*` tanpa `Route::domain()`.
    - Rute sub-dashboard Tenant ditempatkan di `routes/tenant/dashboard.php` dengan prefix `/dashboard/*`.
    - Rute `/dashboard` pada `routes/universal/dashboard.php` tetap menjadi _entry point_ utama (mengarahkan ke _Executive Overview_ di Central atau _Daily Attendance Pulse_ di Tenant).
- **Proteksi Route Eksplisit:**
    - Central: `permission:dashboard.view` sebagai dasar, ditambah izin spesifik (`tenants.view`, `system.audit.view`, atau izin baru `dashboard.ai.view`, `dashboard.health.view`).
    - Tenant: `permission:dashboard.view` ditambah izin per modul (`approvals.view`, `fraud.view`, `kiosks.view`, `reports.view`) agar _Staff/Member_ tidak dapat mengakses dashboard manajerial.
- **Thin Controller & Modular OOP Service Layer:** Pisahkan agregasi data ke service khusus per sub-dashboard agar tidak menumpuk di satu file raksasa.
- **Standar Frontend & Visualisasi:** React 19 + TypeScript ketat (tanpa `any`), shadcn/ui + `recharts` (`ChartContainer`, `ChartTooltip`, `ChartLegend`), Wayfinder (tanpa URL hardcode), angka menggunakan `tabular-nums`, serta state _loading_ (`Skeleton`), _empty_, dan _error_ yang lengkap.
- **1 Langkah per Giliran & Verifikasi Proporsional:** Kerjakan tepat 1 langkah per turn, lalu jalankan verifikasi sesuai cakupan perubahan sebelum menandai `[x]`:
    - **Khusus Frontend (`[Frontend Only]` — TSX/CSS/Package UI):** Cukup jalankan `npm run types:check`, `npm run check`, dan `npm run build` (**tidak perlu** `php artisan test` atau `phpstan`).
    - **Khusus Backend (`[Backend Only]` — PHP/Seeder/Migration/Service/Test):** Cukup jalankan `php artisan test --parallel --processes=4` dan `./vendor/bin/phpstan analyse` (**tidak perlu** pengecekan atau build frontend).
    - **Full-Stack (`[Full-Stack]` — Backend + Frontend):** Wajib jalankan verifikasi penuh (`php artisan test --parallel --processes=4`, `./vendor/bin/phpstan analyse`, `npm run types:check`, `npm run check`, dan `npm run build`).

---

## 3. Rencana Checklist Langkah-Langkah Kecil

### Milestone 21: Fondasi Chart UI & Restrukturisasi Menu Sidebar (PRD F5.1)

Fokus: Memasang library grafik standar shadcn/ui dan merapikan hierarki navigasi sidebar di Central maupun Tenant.

- [x] **Langkah 21.1 `[Frontend Only]`: Setup Library Chart & Komponen Dashboard Reusable**
    - Install `recharts` di `package.json` dan tambahkan komponen shadcn/ui `resources/js/components/ui/chart.tsx`.
    - Buat komponen UI dasar yang konsisten di `resources/js/components/dashboard/`:
        - `kpi-card.tsx` (angka `tabular-nums`, tren persentase naik/turun, ikon, dan _skeleton state_).
        - `chart-card.tsx` (wrapper grafik dengan judul, deskripsi, filter rentang tanggal, dan _empty state_).
        - `dashboard-header.tsx` (judul sub-dashboard, _date range selector_, dan slot _quick action_ / tombol _"Tanya AI"_).
    - **Verifikasi:** `npm run types:check`, `npm run check`, `npm run build`.

- [x] **Langkah 21.2 `[Backend Only]`: Restrukturisasi Sidebar Central (`CentralMenuSeeder` & Permissions)**
    - Perbarui `database/seeders/CentralRolesAndPermissionsSeeder.php` untuk menambahkan izin granular dashboard (`dashboard.executive.view`, `dashboard.tenants.view`, `dashboard.ai.view`, `dashboard.security.view`, `dashboard.health.view`) dan sinkronkan ke `superadmin_saas`.
    - Perbarui `database/seeders/CentralMenuSeeder.php` dengan struktur grup baru:
        - Divider **Pemantauan & Analitik** → Parent `Dashboard` (_collapsible_) dengan 5 child: _Ringkasan Eksekutif_, _Operasional Tenant_, _Analitik & Kuota AI_, _Keamanan & Audit_, _Kesehatan Sistem_.
        - Divider **Operasional SaaS** → _Manajemen Tenant_, _Kuota AI Tenant_, _Monitor Antrean_.
        - Divider **Sistem & Akses** → Parent `Pengaturan RBAC` (_Menu_, _Hak Akses_, _Peran & Matriks_, _Pengguna_ — disingkat agar tidak terpotong di sidebar), dan _Audit Sistem_.
    - Feature test memverifikasi struktur pohon `MenuService` Central dan tidak ada duplikasi/label terpotong.
    - **Verifikasi:** `php artisan test --parallel --processes=4`, `./vendor/bin/phpstan analyse`.

- [x] **Langkah 21.3 `[Backend Only]`: Restrukturisasi Sidebar Tenant (`TenantMenuSeeder` & Permissions)**
    - Perbarui `database/seeders/TenantRolesAndPermissionsSeeder.php` dengan izin granular sub-dashboard tenant sesuai matriks role (`member` hanya akses ringkasan harian pribadi; `verifier` akses harian, approval, dan analitik unit; `admin_tenant` akses penuh 5 sub-dashboard).
    - Perbarui `database/seeders/TenantMenuSeeder.php` menjadikan **Dashboard** sebagai _parent menu collapsible_ dengan 5 child: _Kehadiran Harian_, _Persetujuan & Pengajuan_, _Integritas & Fraud_, _Kiosk & Sinkronisasi Offline_, dan _Analitik Unit & Disiplin_.
    - Feature test memverifikasi visibilitas child menu dashboard untuk setiap role (`admin_tenant`, `verifier`, `member`).
    - **Verifikasi:** `php artisan test --parallel --processes=4`, `./vendor/bin/phpstan analyse`.

---

### Milestone 22: Modular Central SaaS Dashboards (PRD F5.2)

Fokus: Membangun 5 halaman dashboard khusus Admin SaaS Central dengan chart, widget KPI, dan tabel operasional.

- [x] **Langkah 22.1 `[Full-Stack]`: Upgrade Executive Overview (`/dashboard` Konteks Central)**
    - Perluas `App\Services\Central\CentralDashboardService` dengan data time-series pertumbuhan tenant (mingguan/bulanan), distribusi status tenant (_Aktif, Onboarding, Suspended_), dan daftar _Actionable Alerts_ (kuota AI >85%, _failed jobs_, _provisioning_ bermasalah).
    - Perbarui `resources/js/pages/central/dashboard.tsx` menambahkan **Tenant Growth Area Chart**, **Tenant Status Donut Chart**, dan **Actionable Alerts Table** dengan tautan cepat Wayfinder.
    - Feature test akurasi payload time-series dan alert.
    - **Verifikasi:** Full-Stack (Backend + Frontend).

- [x] **Langkah 22.2 `[Full-Stack]`: Dashboard Operasional Tenant (`/dashboard/tenants`)**
    - OOP Service `App\Services\Central\Dashboard\TenantOperationsDashboardService`: agregasi tenant baru bulan ini, total `sys_domains`, status provisioning, rata-rata user per tenant, dan 10 tenant dengan user terbanyak (`sys_tenant_user`).
    - Thin Controller `App\Http\Controllers\Central\Dashboard\TenantOperationsDashboardController` + route di `routes/central/dashboard.php` (`permission:tenants.view`).
    - Frontend `resources/js/pages/central/dashboards/tenant-operations.tsx`: KPI cards, **User Distribution Bar Chart**, dan **Tenant Health & Lifecycle Table** dengan quick action (_Switch/Impersonate_, _Suspend_, _Attach User_).
    - Feature test akses & struktur props Inertia.
    - **Verifikasi:** Full-Stack (Backend + Frontend).

- [x] **Langkah 22.3 `[Full-Stack]`: Dashboard Analitik & Kuota AI (`/dashboard/ai-analytics`)**
    - OOP Service `App\Services\Central\Dashboard\AiAnalyticsDashboardService`: agregasi `sys_ai_quotas` dan `sys_ai_usage_logs` (total request, total token, tenant >85% limit, jumlah error/rate-limit, tren harian 30 hari, pecahan per fitur _Command Bar / OCR / Fraud Scoring_, rata-rata latensi per driver, dan tabel _Top Consuming Tenants_).
    - Thin Controller `AiAnalyticsDashboardController` + route di `routes/central/dashboard.php`.
    - Frontend `resources/js/pages/central/dashboards/ai-analytics.tsx`: KPI cards, **AI Usage Multi-Line Chart**, **Feature Breakdown Pie/Bar Chart**, **Top Consuming Tenants Table** (dengan tombol _Adjust Quota_), dan **Recent AI Error Logs Table**.
    - Feature test agregasi metrik per fitur AI dan filter rentang tanggal.
    - **Verifikasi:** Full-Stack (Backend + Frontend).

- [x] **Langkah 22.4 `[Full-Stack]`: Dashboard Keamanan & Audit (`/dashboard/security-audit`)**
    - OOP Service `App\Services\Central\Dashboard\SecurityAuditDashboardService`: agregasi `sys_audit_trails` (aksi sensitif 24 jam & volume harian per tipe aksi), metrik `auth_otp_tokens` (tingkat keberhasilan OTP), `auth_sso_tokens` (pertukaran sesi SSO), dan adopsi 2FA/`passkeys` pada akun admin Central.
    - Thin Controller `SecurityAuditDashboardController` + route (`permission:system.audit.view`).
    - Frontend `resources/js/pages/central/dashboards/security-audit.tsx`: KPI cards, **Audit Activity Volume Bar Chart**, **Auth Failures Trend Line Chart**, **Central Audit Trail Feed**, dan **Admin Security Posture Table**.
    - Feature test akurasi metrik 2FA/Passkey dan isolasi akses.
    - **Verifikasi:** Full-Stack (Backend + Frontend).

- [x] **Langkah 22.5 `[Full-Stack]`: Dashboard Kesehatan Sistem & Antrean (`/dashboard/system-health`)**
    - OOP Service `App\Services\Central\Dashboard\SystemHealthDashboardService`: agregasi `jobs` dan `failed_jobs` (pending, failed 24 jam, backlog per tipe job seperti `ProcessLeaveDocumentOcrJob` & `AnalyzeAttendanceFraudJob`, driver AI aktif, serta daftar job gagal dengan tombol cepat _Retry_ / _Delete_).
    - Thin Controller `SystemHealthDashboardController` + route (`permission:system.audit.view`).
    - Frontend `resources/js/pages/central/dashboards/system-health.tsx`: KPI cards, **Job Throughput vs Failures Area Chart**, **Queue Backlog Bar Chart**, dan **Failed Jobs Monitor Table**.
    - Feature test agregasi queue dan aksi retry ter-audit.
    - **Verifikasi:** Full-Stack (Backend + Frontend).

---

### Milestone 23: Modular Tenant Operational Dashboards (PRD F5.3)

Fokus: Membangun 5 halaman dashboard operasional di domain Tenant yang terintegrasi dengan AI Command Bar dan scoping unit kerja.

- [ ] **Langkah 23.1 `[Full-Stack]`: Dashboard Kehadiran Harian (`/dashboard` Konteks Tenant)**
    - OOP Service `App\Services\Tenant\Dashboard\DailyAttendanceDashboardService`: metrik real-time hari ini dari `att_attendances`, `org_members`, dan `att_leave_requests` (Hadir, Terlambat, Izin/Cuti, Belum Hadir), distribusi jam _check-in_ per jam, _Live Check-In Feed_, dan daftar _Not Yet Checked-In_ (otomatis terfilter sesuai cakupan unit untuk `verifier` dan profil sendiri untuk `member`).
    - Perbarui `DashboardController` (konteks Tenant) dan `resources/js/pages/dashboard.tsx`: KPI cards, **Hourly Check-In Bar Chart**, **Attendance Status Donut Chart**, **Live Check-In Feed Table**, dan tombol pintas _"Tanya AI"_.
    - Feature test scoping data per role (`admin_tenant` vs `verifier` vs `member`).
    - **Verifikasi:** Full-Stack (Backend + Frontend).

- [ ] **Langkah 23.2 `[Full-Stack]`: Dashboard Persetujuan & Pengajuan (`/dashboard/approvals`)**
    - OOP Service `App\Services\Tenant\Dashboard\ApprovalsDashboardService`: agregasi `wf_approvals`, `att_leave_requests` (termasuk status OCR), `att_overtime_requests`, `att_correction_requests`, dan `org_delegations` (volume per jenis pengajuan, rata-rata _approval turnaround time_, antrean prioritas terlama, dan daftar delegasi aktif).
    - Thin Controller `ApprovalsDashboardController` + route di `routes/tenant/dashboard.php`.
    - Frontend `resources/js/pages/tenant/dashboards/approvals.tsx`: KPI cards, **Request Volume Stacked Bar Chart**, **Approval SLA Line Chart**, **Priority Approval Inbox Table** (quick _Approve/Reject_), dan **Active Delegation Monitor Table**.
    - Feature test penghitungan SLA dan filter delegasi aktif.
    - **Verifikasi:** Full-Stack (Backend + Frontend).

- [ ] **Langkah 23.3 `[Full-Stack]`: Dashboard Integritas & Fraud (`/dashboard/integrity-fraud`)**
    - OOP Service `App\Services\Tenant\Dashboard\IntegrityFraudDashboardService`: agregasi `att_fraud_assessments` (distribusi skor risiko Low/Medium/High/Critical & antrean belum di-review), `att_location_anomalies` (tren 30 hari), `org_member_devices` (reset perangkat), dan jumlah _manual override_.
    - Thin Controller `IntegrityFraudDashboardController` + route di `routes/tenant/dashboard.php`.
    - Frontend `resources/js/pages/tenant/dashboards/integrity-fraud.tsx`: KPI cards, **Fraud Risk Donut Chart**, **Location Anomaly Trend Line Chart**, **Fraud Assessment Review Queue** (terhubung ke `fraud-assessment-dialog.tsx`), dan **Top Repeat Offenders Table**.
    - Feature test akses khusus auditor/admin dan akurasi agregasi skor risiko.
    - **Verifikasi:** Full-Stack (Backend + Frontend).

- [ ] **Langkah 23.4 `[Full-Stack]`: Dashboard Kiosk & Sinkronisasi Offline (`/dashboard/kiosk-offline`)**
    - OOP Service `App\Services\Tenant\Dashboard\KioskOfflineDashboardService`: agregasi `kiosk_devices`, `kiosk_pairing_codes`, perbandingan metode absen (_Mobile vs Kiosk QR vs Offline Sync_), aktivitas scan per lokasi Kiosk, dan log _offline sync batch_ 24 jam terakhir.
    - Thin Controller `KioskOfflineDashboardController` + route di `routes/tenant/dashboard.php`.
    - Frontend `resources/js/pages/tenant/dashboards/kiosk-offline.tsx`: KPI cards, **Check-In Method Pie Chart**, **Kiosk Activity Horizontal Bar Chart**, **Kiosk Fleet Status Table**, dan **Offline Sync Log Table**.
    - Feature test akurasi pemecahan metode absen dan status perangkat kiosk.
    - **Verifikasi:** Full-Stack (Backend + Frontend).

- [ ] **Langkah 23.5 `[Full-Stack]`: Dashboard Analitik Unit & Disiplin (`/dashboard/unit-analytics`)**
    - OOP Service `App\Services\Tenant\Dashboard\UnitAnalyticsDashboardService`: agregasi kehadiran & keterlambatan multi-bulan, perbandingan disiplin per `org_units`, distribusi jam lembur disetujui per unit, serta ringkasan cakupan kebijakan `att_policies`.
    - Thin Controller `UnitAnalyticsDashboardController` + route di `routes/tenant/dashboard.php`.
    - Frontend `resources/js/pages/tenant/dashboards/unit-analytics.tsx`: KPI cards, **Attendance & Punctuality Multi-Line Chart**, **Discipline Comparison Grouped Bar Chart**, **Overtime Hours Bar Chart**, dan **Unit Performance Summary Table** dengan tombol ekspor laporan PDF/CSV.
    - Feature test agregasi hierarki unit dan filter periode bulan.
    - **Verifikasi:** Full-Stack (Backend + Frontend).

---

### Milestone 24: Optimasi Performa, Caching & Audit Akses Dashboard (PRD F5.4)

Fokus: Menjaga performa query grafik tetap cepat saat jumlah tenant dan log presensi membesar.

- [ ] **Langkah 24.1 `[Full-Stack]`: Short-TTL Caching, Query Indexing & Polish Akhir**
    - Terapkan _cache_ ber-TTL pendek (60–300 detik, tenant-aware cache key) pada agregasi grafik berat (seperti tren 30 hari AI usage dan tren kehadiran multi-bulan) dengan tombol manual **Refresh Data**.
    - Evaluasi kebutuhan indeks komposit pada kolom tanggal/status (`att_attendances`, `sys_ai_usage_logs`, `sys_audit_trails`) via migrasi jika diperlukan.
    - Uji menyeluruh responsivitas mobile/desktop serta _dark mode_ / _white-label theme_ (`use-tenant-theme.ts`).
    - **Verifikasi:** Full-Stack (Backend + Frontend).

---

## 4. Strategi Pengujian & Verifikasi Fase 5

### Matriks Perintah Verifikasi

| Cakupan Perubahan         | Perintah Wajib                                                                                                                       | Dilewati                                                |
| :------------------------ | :----------------------------------------------------------------------------------------------------------------------------------- | :------------------------------------------------------ |
| **Frontend Only**         | `npm run types:check`, `npm run check`, `npm run build`                                                                              | `php artisan test`, `phpstan`                           |
| **Backend Only (PHP)**    | `php artisan test --parallel --processes=4`, `./vendor/bin/phpstan analyse`                                                          | `npm run types:check`, `npm run check`, `npm run build` |
| **Full-Stack (PHP + UI)** | `php artisan test --parallel --processes=4`, `./vendor/bin/phpstan analyse`, `npm run types:check`, `npm run check`, `npm run build` | —                                                       |

### Cakupan Pengujian Fungsional

- **Isolasi RBAC & Multi-Tenant:** Setiap endpoint sub-dashboard wajib memiliki feature test yang memastikan user tanpa izin mendapat `403`, rute Central tidak bisa diakses dari subdomain Tenant, dan data antar-tenant tidak pernah bocor.
- **Akurasi Agregasi:** Setiap service dashboard wajib diuji dengan data fixture (status aktif/suspend, fraud score, anomali lokasi, lembur, dan AI usage log) untuk memverifikasi ketepatan hitungan KPI dan seri grafik.
- **Kualitas Frontend:** Pastikan tidak ada warning TypeScript (`npm run types:check`), warna grafik mengikuti variabel CSS tema tenant (`--chart-1` s/d `--chart-5`), dan seluruh angka sejajar menggunakan `tabular-nums`.
