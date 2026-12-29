# Product Requirements Document (PRD): Sistem Presensi Dinamis Multi-Tenant

**Tech Stack:** Laravel 13, stancl/tenancy, spatie/laravel-permission, Inertia.js v3, React 19, shadcn/ui, Tailwind CSS v4, Wayfinder  
**Target Pengguna:** Instansi Pemerintah, Sekolah/Kampus, Klinik/RS, Perusahaan Swasta, & Bisnis Berbasis Shift  
**Status Dokumen:** Draft v1.4 (Jadwal Presensi Mingguan Dinamis, Roster Shift & Kalender Hari Libur Terintegrasi)

## 1. Ringkasan Eksekutif & Visi Produk

### 1.1 Latar Belakang

Sebagian besar aplikasi presensi di pasar bersifat kaku (hanya mendukung jam masuk-pulang standar dan satu metode absen) sehingga sulit diterapkan lintas jenis instansi. Selain itu, instansi di Indonesia memiliki kebutuhan spesifik seperti alur birokrasi berjenjang, kondisi jaringan lapangan yang tidak stabil, serta potensi kecurangan presensi (_fake GPS_, titip absen, atau foto layar).

### 1.2 Visi Produk

Membangun platform SaaS presensi multi-tenant yang **dapat dikonfigurasi tanpa coding ulang** (_dynamic policy & workflow_), memiliki **tampilan white-label instan** per instansi melalui shadcn/ui, **tahan terhadap kecurangan serta kondisi offline**, dan dilengkapi **fitur AI praktis** untuk efisiensi admin maupun pimpinan.

## 2. Arsitektur Multi-Tenant, 3-Layer Routing, Central SSO & White-Label

| Aspek                                                | Spesifikasi Teknis                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                               |
| :--------------------------------------------------- | :--------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Model Isolasi Data**                               | **Database-per-Tenant** (satu database terpisah per instansi dengan prefix `presentify_tenant_`) dengan subdomain routing (`{tenant}.domain.com`), dipadukan dengan **Central Database** untuk identitas global (`users`) dan orkestrasi tenant (`sys_tenants`, `sys_domains`, `sys_tenant_user`).                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                               |
| **Arsitektur 3-Layer Routing (Berbasis Middleware)** | Route dipisah menjadi 3 konteks tanpa menggunakan `Route::domain()`, melainkan dikendalikan murni lewat middleware agar mendukung seluruh daftar `central_domains` (`presentify.test`, `app.presentify.test`, `localhost`, `127.0.0.1`):<br>1. **Central (`routes/central/*.php`):** Hanya bisa diakses di domain central (middleware `PreventAccessFromTenantDomains`).<br>2. **Tenant (`routes/tenant/*.php`):** Hanya bisa diakses di subdomain tenant (middleware `InitializeTenancyBySubdomain` + `PreventAccessFromCentralDomains`).<br>3. **Universal (`routes/universal/*.php`):** Bisa diakses di Central maupun Tenant; koneksi database otomatis mengikuti konteks aktif (middleware `InitializeTenancyBySubdomainIfApplicable` + `EnsureKnownDomain`).<br>Struktur file route dijaga datar maksimal **1 level folder** di bawah `routes/{context}/`. |
| **Akun Global & Member Lokal**                       | Data identitas utama (`users`, `CentralConnection`) disimpan di Central DB dan dipetakan ke tenant lewat `sys_tenant_user`. Relasi role/permission pada `User` bersifat _tenant-aware_ sehingga otomatis membaca tabel RBAC di Central DB saat di Central dan di Tenant DB saat di Tenant. Di masing-masing Tenant DB terdapat `org_members` (`global_user_id`, NIP/ID pegawai, `unit_id`, `device_fingerprint`) untuk relasi operasional internal tenant.                                                                                                                                                                                                                                                                                                                                                                                                       |
| **Centralized SSO Login**                            | Login terpusat di domain utama (`presentify.test/login` atau `app.presentify.test/login`) mendukung **Email + Password**, **Passkeys/2FA**, dan **OTP Email** (6 digit hash SHA-256, TTL 5 menit, rate-limited).                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                 |
| **Alur Redirect & Multi-Tenant Picker**              | Punya 1 tenant aktif -> langsung terbitkan _One-Time SSO Token_ (TTL 60 detik, single-use, `lockForUpdate()`) dan redirect ke `{tenant}.domain.com/sso/callback`. Punya 2+ tenant -> tampilkan halaman **Pilih Instansi** (shadcn/ui card) terlebih dahulu, lalu redirect tanpa login ulang.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                     |
| **SP-Initiated SSO, Switch Instansi & Signed SLO**   | Guest yang langsung membuka subdomain tenant otomatis diarahkan ke Central SSO (`redirectGuestsTo` -> `/sso/login` -> `/auth/sso/authorize`) dengan proteksi `state` anti-CSRF. User multi-tenant dapat berpindah instansi lewat _Instansi Switcher_ di sidebar tanpa login ulang. Tombol Logout di subdomain mana pun memicu **Single Logout (SLO)** melalui _temporary signed URL_ (berlaku 1 menit) yang menghapus sesi lokal sekaligus sesi Central.                                                                                                                                                                                                                                                                                                                                                                                                         |
| **White-Label UI**                                   | Pengaturan logo, nama instansi, dan palet warna utama yang diinjeksi langsung ke CSS variables shadcn/ui (`--primary`, `--accent`, `--radius`).                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                  |
| **Kamus Terminologi**                                | Tenant dapat mengganti label bawaan aplikasi secara dinamis (contoh: _Pegawai / ASN / Karyawan / Siswa_, _Divisi / Bidang / Kelas_).                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                             |

## 3. Core RBAC (Universal Spatie), Custom Role Builder & Dynamic Menu

### 3.1 Peran Bawaan (Default Roles) & Custom Role Builder

Modul RBAC bersifat **Universal** (berjalan di Central DB untuk pengelola SaaS maupun di masing-masing Tenant DB secara terisolasi untuk pengelola instansi) menggunakan **`spatie/laravel-permission`** dengan tabel berprefix `rbac_`:

1. **Superadmin SaaS (Central DB):** Mengelola daftar tenant, paket langganan, kuota token AI, menu/role central, dan monitoring kesehatan sistem.
2. **Admin Tenant (Tenant DB — HRD / Operator Instansi):** Mengatur struktur unit kerja, _custom role & permission_, tata letak menu sidebar tenant, _policy_ presensi, alur persetujuan, _white-labeling_, reset perangkat, dan ekspor laporan.
3. **Atasan / Verifikator (Tenant DB):** Menyetujui/menolak pengajuan izin, cuti, dinas luar, atau koreksi presensi dalam lingkup `unit_id` bawahannya (serta unit delegasi aktif).
4. **Pegawai / Anggota (Tenant DB):** Melakukan presensi (online/offline), melihat riwayat kehadiran, serta mengajukan izin/cuti/dinas luar.
5. **Akun Kiosk (Tenant DB — Anjungan):** Perangkat terotorisasi via _6-digit pairing code_ (ditukar _scoped token_) khusus tablet/monitor lobi dengan akses terbatas (`kiosk.qr.display`, `kiosk.scan`).

### 3.2 Struktur 2-Tier Permission (`rbac_permissions` & `rbac_menu_actions`)

1. **Menu-Bound Permission (terhubung ke `rbac_menu_actions`):** Setiap menu dengan `permission_prefix` (misal `menus`, `roles`, `permissions`, `units`, `attendances`) memiliki daftar aksi di `rbac_menu_actions` (`action`, `label`, `permission_name` berbentuk `{prefix}.{action}`, `route_name`, `order`). Saat aksi dibuat/diubah/dihapus, permission terkait di `rbac_permissions` ikut disinkronkan secara otomatis.
2. **Standalone / Global Permission (`doesntHave('menuAction')`):** Hak akses fungsional lintas modul atau sistem yang tidak terikat pada satu menu (misal: `attendance.override`, `attendance.bypass_geofence`, `device.reset`, `leave.approve_all_units`, `ai.command_bar.use`, `audit.view`), dikelompokkan berdasarkan kolom `group`.
3. **Proteksi Route Eksplisit:** Setiap endpoint dilindungi langsung oleh middleware Spatie (`permission:{name}`), bukan pemetaan implisit per nama controller.

### 3.3 Dynamic Sidebar Menu (`rbac_menus` & `MenuService`)

- **Manajemen Menu Universal:** Admin (Central maupun Tenant) dapat mengelola label (`label_name`), ikon (`icon`), hierarki (`parent_id`), urutan (`sort_num` lewat halaman drag/reorder), status aktif (`is_active`), divider (`is_divider`), serta penugasan menu & aksinya ke setiap role melalui matriks pohon checkbox (_tri-state_ parent-child-action).
- **Caching Per Konteks & User:** `MenuService` menyusun pohon menu aktif sesuai role user dengan cache key terisolasi `menus:{tenant_id|central}:{user_id}`, lalu membagikannya ke React via `HandleInertiaRequests` (`auth.menus` & `auth.permissions`).
- **Non-Destructive Seeding:** Trait `SeedsCrudMenus` menanamkan menu dan aksi bawaan secara idempoten (`updateOrCreate` & `syncWithoutDetaching`) untuk Central maupun Tenant baru.

### 3.4 Hierarki Unit Kerja & Delegasi Sementara

- Setiap `member` memiliki **1 unit kerja utama (`unit_id`)**.
- Struktur organisasi mendukung kedalaman bertingkat dinamis menggunakan pola **Parent ID + Materialized Path** (`path`, `depth`) sehingga filter data bawahan berjalan dalam 1 query tanpa rekursi berat.
- Untuk kebutuhan pelaksana tugas (Plt.) atau cuti atasan, sistem menyediakan tabel **Delegasi Sementara** (`org_delegations` dengan rentang tanggal mulai–selesai) yang otomatis memperluas scope persetujuan penerima delegasi.

## 4. Spesifikasi Fitur Fungsional (Bertahap)

### Fase 1: Core System, Dynamic Engine & Workflow

- **F1.1 Core Auth, Central SSO, 3-Layer Routing & Universal RBAC:** Login terpusat (Email/Password + OTP Email), _Workspace Picker_, _Instansi Switcher_, Single Logout, 3-layer middleware routing (`central`, `tenant`, `universal`), serta modul Universal RBAC (_Menu Management + Sort_, _Permission Management: Menu Actions & Standalone_, _Role Management + Tri-State Tree Matrix_, dan _Dynamic Sidebar_).
- **F1.2 Tenant Onboarding & White-Labeling:** Pengaturan profil instansi, upload logo, tema warna shadcn/ui, dan kamus istilah.
- **F1.3 Struktur Organisasi & Delegasi:** Pengelolaan unit kerja bertingkat (_Materialized Path_), pemetaan member lokal (`org_members`), dan penugasan delegasi wewenang sementara.
- **F1.4 Dynamic Policy & Rule Engine:**
    - Penentuan metode presensi berbeda per unit/jabatan (GPS + Selfie, WiFi/IP Kantor, QR Kiosk, atau Browser Check-in untuk _remote_).
    - Dukungan pola kerja: jam tetap, _shift_, _flexi-time_ (durasi jam terpenuhi), dan toleransi keterlambatan akumulatif per bulan.
    - _Custom Field Builder_ berbasis JSON Schema pada form izin/dinas luar.
- **F1.5 Dynamic Approval Workflow & Audit Trail:** Rantai persetujuan bertingkat, pencatatan log _immutable_ setiap perubahan data, serta ekspor laporan kustom (CSV/PDF).

### Fase 2: Smart Integrity, Offline-First & Mode Kiosk

- **F2.1 Client-Side Liveness Detection:** Deteksi wajah dan gerakan sederhana (kedip mata / toleh kepala) langsung di browser React via WebRTC sebelum tombol presensi aktif.
- **F2.2 Deteksi Anomali Lokasi & Device Binding:** Pengecekan radius _geofence_, deteksi _impossible travel_, serta penguncian 1 akun ke 1 _device fingerprint_ dengan alur _reset device_ via admin.
- **F2.3 Offline-First Mode (PWA + IndexedDB):** Penyimpanan lokal terenkripsi (_signed payload_ berisi koordinat, timestamp, dan foto) saat tanpa sinyal dengan auto-sync saat online.
- **F2.4 Mode Kiosk / Anjungan Bersama:** Perangkat lobi hasil _pairing_ menampilkan **QR Code dinamis** (rotasi token TOTP setiap 15–30 detik) atau pemindaian bergantian.

### Fase 3: Integrasi AI Asinkron & Command Bar

- **F3.1 AI Fraud Scoring:** Job asinkron di Laravel Queue yang menilai risiko kecurangan dari pantulan layar (_screen moiré_), kesesuaian latar belakang lokasi (_scene check_), dan pola waktu absen mekanis.
- **F3.2 AI OCR + Validator Surat:** Ekstraksi otomatis data dari foto surat dokter, surat izin, atau SPT ke form React beserta validasi kecocokan tanggal surat.
- **F3.3 AI Command Bar (`Cmd+K`):** Integrasi komponen `Command` shadcn/ui untuk **Text-to-Query** (terisolasi per database tenant) dan **Text-to-Policy** (penyusunan draf JSON _policy_ dari kalimat natural).
- **F3.4 Panel Monitoring & Pengaturan Kuota AI Tenant (Central Superadmin):** Dasbor terpusat bagi Superadmin SaaS di domain Central untuk memantau pemakaian token AI lintas instansi per bulan (`sys_ai_quotas`) serta log aktivitas/latensi/status pemanggilan AI per fitur (`sys_ai_usage_logs`), mengatur batas kuota bulanan (`monthly_token_limit`), dan mengaktifkan/menonaktifkan layanan AI (`is_enabled`) per instansi.

### Fase 4: Penyempurnaan Admin SaaS (Central Superadmin)

- **F4.1 Manajemen Tenant & Provisioning (Central Superadmin):** Pengelolaan siklus hidup instansi dari UI Central (`/tenants`, terproteksi `tenants.*` / `tenants.manage`): provisioning tenant baru (membuat `sys_tenants`, `sys_domains`, database `presentify_tenant_*`, seeder default, dan akun Admin Tenant pertama), edit profil/domain, aksi **Suspend / Aktifkan** (`is_active`), pengelolaan pemetaan pengguna & admin instansi (`sys_tenant_user`), serta penghapusan tenant secara aman.
- **F4.2 Central System Audit Log (`system.audit.view`):** Pencatatan jejak aktivitas _immutable_ tingkat platform pada Central DB (`sys_audit_trails`) untuk setiap aksi sensitif (provisioning/suspend/hapus tenant, pembaruan kuota AI, pengelolaan user/role Central, retry/flush job, dan sesi impersonation).
- **F4.3 Dashboard Eksekutif Central (`/dashboard` Konteks Central):** Ringkasan real-time lintas sistem bagi Superadmin SaaS berupa total instansi aktif/suspend, total akun pengguna global, ringkasan pemakaian kuota AI bulan berjalan, status antrean `jobs`/`failed_jobs`, serta daftar tenant terbaru dan tenant yang mendekati batas kuota.
- **F4.4 Monitoring Queue & Failed Jobs (Central Superadmin):** Panel pemantauan antrean job asinkron (`jobs`) dan daftar job gagal (`failed_jobs`) dengan detail exception serta aksi **Retry** dan **Hapus/Flush** langsung dari UI Central.
- **F4.5 Support Impersonation Ter-Audit:** Fasilitas bagi Superadmin SaaS untuk masuk sementara sebagai Admin Tenant via _One-Time SSO Token_ (`auth_sso_tokens`) guna membantu troubleshooting tanpa meminta kata sandi pengguna, dilengkapi banner penanda sesi dukungan dan pencatatan otomatis ke `sys_audit_trails`.
- **F4.6 Paket Langganan & Pengumuman Global (Tahap Lanjut — `plans.manage`):** Pengelompokan tenant ke dalam paket/tier langganan (batas pegawai, kuota AI default, dan modul aktif) serta banner pengumuman pemeliharaan global.

### Fase 5: Modular Multi-Dashboard & Restrukturisasi Navigasi Sidebar

- **F5.1 Restrukturisasi Sidebar & Fondasi Visualisasi (`CentralMenuSeeder` & `TenantMenuSeeder`):** Mengelompokkan navigasi Admin SaaS secara tegas ke dalam 3 grup (**Pemantauan & Analitik**, **Operasional SaaS**, **Sistem & Akses**), menjadikan **Dashboard** sebagai *parent menu collapsible* dengan child menu terpisah per domain, menyingkat label sub-menu RBAC (*Menu*, *Pengguna*) agar bebas *truncation*, serta menyediakan komponen grafik standar (`recharts` + shadcn/ui Chart) yang adaptif terhadap tema *white-label*.
- **F5.2 Modular Central SaaS Dashboards (5 Tipe):**
    - *Ringkasan Eksekutif* (`/dashboard`): KPI makro, grafik pertumbuhan tenant, distribusi status, dan *Actionable Alerts*.
    - *Operasional Tenant* (`/dashboard/tenants`): Status provisioning, pemetaan domain, adopsi fitur, distribusi user per tenant, dan *quick actions*.
    - *Analitik & Kuota AI* (`/dashboard/ai-analytics`): Tren konsumsi token/request 30 hari, pecahan per fitur AI (*Command Bar, OCR, Fraud*), latensi driver, dan leaderboard tenant mendekati limit.
    - *Keamanan & Audit* (`/dashboard/security-audit`): Volume aktivitas sensitif, tingkat keberhasilan OTP/SSO, adopsi 2FA/Passkey admin Central, dan feed audit interaktif.
    - *Kesehatan Sistem & Antrean* (`/dashboard/system-health`): Throughput vs kegagalan job, backlog per jenis job, dan tabel *failed jobs* dengan aksi *retry/delete*.
- **F5.3 Modular Tenant Operational Dashboards (5 Tipe):**
    - *Kehadiran Harian* (`/dashboard`): Pantauan *real-time* hadir/terlambat/izin/alfa, grafik jam *check-in*, *live feed*, dan daftar belum absen.
    - *Persetujuan & Pengajuan* (`/dashboard/approvals`): Antrean prioritas cuti (dengan status OCR), lembur, koreksi absensi, grafik SLA persetujuan, dan monitor delegasi aktif.
    - *Integritas & Fraud* (`/dashboard/integrity-fraud`): Distribusi skor risiko AI, tren anomali lokasi, antrean review fraud, pelanggaran *device binding*, dan audit *manual override*.
    - *Kiosk & Sinkronisasi Offline* (`/dashboard/kiosk-offline`): Status armada perangkat Kiosk, perbandingan metode absen (*Mobile vs Kiosk vs Offline*), aktivitas per lokasi, dan log *offline sync batch*.
    - *Analitik Unit & Disiplin* (`/dashboard/unit-analytics`): Tren kehadiran multi-bulan, perbandingan disiplin antar-unit (`org_units`), beban lembur per unit, dan cakupan kebijakan (`att_policies`).
- **F5.4 Granular Dashboard RBAC, AI Shortcut & Caching:** Pengaturan hak akses per sub-dashboard sesuai peran (termasuk scoping otomatis berdasarkan unit kerja untuk `verifier` dan data pribadi untuk `member`), tombol pintas *"Tanya AI"* menuju Command Bar pada tiap dashboard Tenant, serta *short-TTL caching* untuk menjaga responsivitas agregasi grafik.

### Fase 6: Jadwal Presensi Mingguan Dinamis, Roster Shift & Kalender Hari Libur

- **F6.1 Template Jadwal Mingguan & Kalender Hari Libur (`att_work_schedules`, `att_holidays`):**
    - Template jadwal mingguan yang dapat dipakai ulang berisi konfigurasi berbeda per hari dalam seminggu (Senin sampai Minggu: jam masuk/pulang `fixed`, `shift`, `flexi`, atau `off`/libur, durasi istirahat, dan toleransi telat).
    - Template dapat ditetapkan sebagai default tenant atau terikat ke unit kerja tertentu (`org_units`) dengan pewarisan hierarki.
    - Kalender hari libur nasional, cuti bersama, atau libur instansi (`att_holidays`) termasuk dukungan libur berulang tahunan (`is_recurring`) dan cakupan opsional per unit.
- **F6.2 Penugasan Jadwal Individu & Roster Override Per Tanggal (`att_member_schedules`, `att_schedule_overrides`):**
    - Penugasan template jadwal mingguan atau override jadwal mingguan kustom per karyawan dengan masa berlaku efektif (`effective_from`–`effective_to`) agar riwayat presensi masa lalu tetap akurat saat jadwal berubah.
    - Roster override harian per tanggal (`working`, `off`, atau `shift` dengan kode/jam khusus termasuk lintas tengah malam) yang dapat menimpa jadwal mingguan maupun hari libur untuk operasional shift.
    - Urutan prioritas resolusi jadwal: **Roster Override Tanggal** → **Kalender Hari Libur** → **Jadwal Mingguan Individu** → **Template Jadwal Unit (leluhur terdekat)** → **Fallback `att_policies`**.
- **F6.3 Matriks Roster Mingguan, Bulk Assign, Salin Minggu Lalu & CSV:**
    - Antarmuka kalender/matriks interaktif (`karyawan × 7 hari`) untuk menyusun dan mengubah jadwal mingguan per unit/pegawai dengan *bulk assign*, tombol **Salin Minggu Sebelumnya**, serta impor/ekspor CSV tervalidasi.
    - Kontrol akses berbasis peran: `admin_tenant` mengelola seluruh unit, template, dan hari libur; `verifier`/atasan mengelola penugasan & roster terbatas pada unit dipimpin/sendiri, turunan aktif, dan unit delegasi aktif; `member` melihat jadwal pribadinya secara *read-only* (`/my-schedule`).
- **F6.4 Integrasi Evaluasi Presensi, Dashboard Harian & Auto-Absent:**
    - Integrasi penuh `ScheduleResolverService` ke `PolicyEvaluatorService`, `AttendanceCheckInService`, `DailyAttendanceDashboardService` (tidak menghitung pegawai libur terjadwal/hari libur sebagai belum hadir), dan `MarkAbsentAttendanceCommand` / `AttendanceAbsenceService` (tidak menandai hari libur/off sebagai alpa dan otomatis menyinkronkan hari libur bila diperlukan).
- *Catatan cakupan:* Fitur pengajuan **tukar jadwal/shift antar karyawan** (*shift swap workflow*) ditunda sebagai pengembangan lanjutan di luar Fase 6 ini.

### Fase 7: Analitik Prediktif & Enterprise

- **F7.1 Early Warning System (_Burnout_ & Kedisiplinan):** Analisis tren mingguan untuk mendeteksi perubahan pola mikro keterlambatan atau jam pulang tidak wajar.
- **F7.2 AI Shift & Roster Optimizer:** Rekomendasi penyusunan jadwal shift otomatis berbasis histori ketidakhadiran musiman.
- **F7.3 AI Briefing Pimpinan:** Ringkasan otomatis kondisi kehadiran per unit kerja dalam 2–3 kalimat melalui Laravel Scheduler/Queue.

## 5. Arsitektur Data Inti (Konseptual)

### 5.1 Central Database

| Tabel               | Fungsi Utama                                                     | Kolom Kunci                                                                                                                                                               |
| :------------------ | :--------------------------------------------------------------- | :------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `users`             | Identitas akun global lintas instansi                            | `id` (`bigIncrements`), `name`, `email`, `password`, `email_verified_at`                                                                                                  |
| `auth_otp_tokens`   | Penyimpanan hash OTP email & TTL                                 | `id`, `user_id`, `token_hash`, `expires_at`, `used_at`                                                                                                                    |
| `auth_sso_tokens`   | One-Time SSO token lintas subdomain                              | `token_hash`, `user_id`, `target_tenant_id`, `expires_at`                                                                                                                 |
| `sys_tenants`       | Profil instansi, koneksi DB, tema shadcn/ui, kamus (`data` JSON) | `id` (UUID), `name`, `slug`, `is_active`, `contact_email`, `data`                                                                                                         |
| `sys_domains`       | Subdomain/domain milik tenant                                    | `id`, `domain`, `tenant_id`                                                                                                                                               |
| `sys_tenant_user`   | Pemetaan keanggotaan user global ke tenant                       | `tenant_id`, `user_id`, `is_active`, `last_accessed_at`                                                                                                                   |
| `sys_ai_quotas`     | Batas kuota & pemakaian token AI bulanan per tenant              | `tenant_id`, `period_month`, `monthly_token_limit`, `tokens_used`, `is_enabled`                                                                                           |
| `sys_ai_usage_logs` | Log pemakaian token, latensi & status pemanggilan AI per fitur   | `tenant_id`, `user_id`, `feature`, `model`, `prompt_tokens`, `completion_tokens`, `latency_ms`, `status`                                                                  |
| `sys_audit_trails`  | Jejak aktivitas _immutable_ Admin SaaS di Central DB             | `id`, `actor_user_id`, `tenant_id`, `action`, `auditable_type`, `auditable_id`, `summary`, `before_json`, `after_json`, `ip_address`                                      |
| `rbac_*`            | Skema RBAC Central (Superadmin SaaS)                             | `rbac_roles`, `rbac_permissions`, `rbac_model_has_roles`, `rbac_model_has_permissions`, `rbac_role_has_permissions`, `rbac_menus`, `rbac_menu_roles`, `rbac_menu_actions` |

### 5.2 Tenant Database (Per Instansi)

| Tabel                             | Fungsi Utama                                                                                                                    | Kolom Kunci                                                                                                                     |
| :-------------------------------- | :------------------------------------------------------------------------------------------------------------------------------ | :------------------------------------------------------------------------------------------------------------------------------ |
| `rbac_menus`                      | Konfigurasi tampilan, hierarki & urutan menu sidebar                                                                            | `id` (ULID), `parent_id`, `sort_num`, `icon`, `label_name`, `route_name`, `url`, `permission_prefix`, `is_active`, `is_divider` |
| `rbac_menu_actions`               | Aksi granular terikat menu (`{prefix}.{action}`)                                                                                | `id` (ULID), `menu_id`, `action`, `label`, `permission_name`, `route_name`, `order`                                             |
| `rbac_menu_roles`                 | Pivot akses menu per role                                                                                                       | `menu_id`, `role_id`                                                                                                            |
| `rbac_roles` & `rbac_permissions` | Spatie RBAC (`guard_name`, `group`) + pivot (`rbac_model_has_roles`, `rbac_model_has_permissions`, `rbac_role_has_permissions`) | `id` (ULID), `name`, `guard_name`, `group` (nullable); `model_id` (`unsignedBigInteger`)                                        |
| `org_members`                     | Profil lokal pegawai/anggota & unit utama                                                                                       | `id`, `global_user_id`, `unit_id`, `nip`, `device_fingerprint`, `is_active`                                                     |
| `org_units`                       | Struktur organisasi bertingkat dinamis                                                                                          | `id`, `parent_id`, `path`, `depth`, `name`, `code`, `leader_member_id`                                                          |
| `org_delegations`                 | Pelimpahan wewenang sementara antar atasan                                                                                      | `id`, `from_member_id`, `to_member_id`, `unit_id`, `starts_at`, `ends_at`                                                       |
| `att_policies`                    | Aturan metode absen, jam kerja, & custom fields                                                                                 | `id`, `rules_json`, `custom_fields_schema`                                                                                      |
| `att_holidays`                    | Kalender hari libur nasional, cuti bersama & instansi                                                                           | `id`, `holiday_date`, `name`, `holiday_type`, `is_recurring`, `unit_id`                                                         |
| `att_work_schedules`              | Template jadwal mingguan (Senin–Minggu) untuk tenant/unit                                                                       | `id`, `name`, `code`, `unit_id`, `policy_id`, `weekly_days_json`, `is_default`, `is_active`                                     |
| `att_member_schedules`            | Penugasan jadwal mingguan per pegawai bermasa berlaku efektif                                                                   | `id`, `member_id`, `work_schedule_id`, `custom_weekly_days_json`, `effective_from`, `effective_to`                              |
| `att_schedule_overrides`          | Roster harian per tanggal (`working`/`off`/`shift`) per pegawai                                                                 | `id`, `member_id`, `schedule_date`, `override_type`, `shift_code`, `start_time`, `end_time`, `crosses_midnight`                 |
| `att_attendances`                 | Catatan presensi, koordinat, fraud score, & sync                                                                                | `id`, `member_id`, `check_in_at`, `geo_data`, `fraud_score`, `is_offline_sync`                                                  |
| `att_leave_requests`              | Pengajuan izin/cuti/dinas luar + data OCR                                                                                       | `id`, `member_id`, `custom_data` (JSON), `ocr_payload`, `status`                                                                |
| `wf_workflows` & `wf_approvals`   | Rantai persetujuan bertingkat & eksekusi step                                                                                   | `id`, `name`, `steps_json`                                                                                                      |
| `log_audit_trails`                | Jejak perubahan data _immutable_                                                                                                | `id`, `actor_member_id`, `action`, `before_json`, `after_json`                                                                  |

## 6. Kebutuhan Non-Fungsional & Keamanan

1. **Isolasi Data & Domain Mutlak:** Setiap tenant memiliki database terpisah; route Central, Tenant, dan Universal dipisahkan ketat lewat middleware tanpa `Route::domain()`, dan eksekusi _AI Text-to-Query_ wajib menggunakan koneksi tenant aktif dengan _read-only query whitelist_.
2. **Keamanan SSO, RBAC & Kiosk:** _One-Time SSO Token_ hanya berlaku 60 detik dan langsung dihapus setelah diverifikasi. Seluruh endpoint terlindungi middleware `permission:*` Spatie, dan relasi `User` bersifat _tenant-aware_ agar izin tidak pernah bocor antar Central dan Tenant. Akun Kiosk memakai token perangkat terikat dengan cakupan izin minimal.
3. **Efisiensi Biaya AI:** Deteksi wajah dan _liveness_ dijalankan di sisi klien (browser), sedangkan pemanggilan API LLM/Vision eksternal berjalan asinkron di Laravel Queue dengan batas kuota per tenant.
4. **Reliabilitas Offline:** Payload presensi offline ditandatangani (_HMAC/signature_) saat pengambilan data untuk mencegah manipulasi jam perangkat secara manual.

## 7. Roadmap Implementasi

| Fase                               | Estimasi Durasi                 | Fokus Deliverable                                                                                                                                             |
| :--------------------------------- | :------------------------------ | :------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| **Fase 1 (Core & Fondasi)**        | Minggu 1–4                      | Central SSO + OTP Email, Multi-DB Tenancy, 3-Layer Middleware Routing, Universal Spatie RBAC & Dynamic Menu, Unit Hierarchy + Delegasi, Dynamic Policy Engine |
| **Fase 2 (Diferensiasi Lapangan)** | Minggu 5–7                      | Browser Liveness Detection, Anti-Fraud GPS/Device, PWA Offline Queue, Mode Kiosk                                                                              |
| **Fase 3 (AI Praktis)**            | Minggu 8–10                     | Laravel Queue AI OCR Surat, AI Command Bar (`Cmd+K`), AI Fraud Scoring, Kuota AI Tenant                                                                       |
| **Fase 4 (Admin SaaS Central)**    | Minggu 11–12                    | Manajemen Tenant & Provisioning (`/tenants`), Central Audit Log (`sys_audit_trails`), Dashboard Eksekutif Central, Queue Monitor, Support Impersonation       |
| **Fase 5 (Multi-Dashboard & UX)**  | Minggu 13–14                    | Restrukturisasi Sidebar Central & Tenant, Fondasi Chart UI, 5 Modular Central Dashboards, 5 Modular Tenant Dashboards, Granular RBAC & Caching                |
| **Fase 6 (Jadwal Mingguan & Roster)** | Minggu 15–16                 | Kalender Hari Libur (`att_holidays`), Template Jadwal Mingguan (`att_work_schedules`), Roster Individu & Override (`att_member_schedules`, `att_schedule_overrides`), Matriks Mingguan, Bulk Assign, Copy Previous Week, CSV, & Integrasi Auto-Absent |
| **Fase 7 (Enterprise)**            | Pasca-rilis (Data >= 1–2 bulan) | Early Warning Burnout, AI Roster Optimizer, AI Briefing Pimpinan                                                                                              |
