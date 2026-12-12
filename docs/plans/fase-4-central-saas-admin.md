# Rencana Implementasi Bertahap: Fase 4 (Penyempurnaan Admin SaaS Central)

Dokumen ini adalah rencana teknis bertahap untuk menyempurnakan fitur **Admin SaaS (Superadmin Central)** setelah tuntasnya `docs/plans/fase-3-ai-async-command-bar.md`, berdasarkan spesifikasi **PRD Fase 4 (F4.1–F4.5)** pada `docs/prd.md` dan pedoman arsitektur operasional `AGENTS.md`.

---

## 1. Ringkasan & Tujuan Fase 4 (Prioritas 1 & 2)

1. **Manajemen Tenant & Provisioning (PRD F4.1):** Mengaktifkan menu `/tenants` yang sudah terdaftar di `CentralMenuSeeder` agar Superadmin SaaS dapat membuat instansi baru dari UI (termasuk database `presentify_tenant_*`, domain, seeder awal, dan akun Admin Tenant pertama), mengubah profil, men-suspend/mengaktifkan instansi (`is_active`), serta mengelola pemetaan user instansi (`sys_tenant_user`).
2. **Central System Audit Log (PRD F4.2):** Membangun tabel `sys_audit_trails` di Central DB beserta layanan pencatatan _immutable_ untuk mengaktifkan izin `system.audit.view` yang sudah ada di `CentralRolesAndPermissionsSeeder`.
3. **Dashboard Eksekutif Central (PRD F4.3):** Mengganti `/dashboard` statis ketika diakses dari domain Central menjadi dasbor agregat real-time (total tenant aktif/suspend, total user global, kuota AI bulan berjalan, status antrean job, dan daftar tenant terbaru).
4. **Monitoring Queue & Failed Jobs (PRD F4.4):** Menyediakan panel di Central untuk memantau antrean `jobs` dan kegagalan `failed_jobs` beserta aksi **Retry** dan **Hapus/Flush** tanpa akses SSH.
5. **Support Impersonation Ter-Audit (PRD F4.5):** Memungkinkan Superadmin SaaS masuk sementara ke subdomain instansi sebagai Admin Tenant melalui mekanisme `auth_sso_tokens` (one-time token) dengan banner sesi dukungan yang jelas dan tercatat di `sys_audit_trails`.

---

## 2. Aturan Arsitektur & Operasional (Sesuai `AGENTS.md`)

- **Isolasi Central DB (`CentralConnection`):** Seluruh model baru di Central (misal `CentralAuditTrail` pada `sys_audit_trails`) wajib menggunakan trait `CentralConnection` dan tidak boleh menyentuh tabel operasional tenant secara langsung kecuali lewat provisioning resmi `stancl/tenancy`.
- **3-Layer Routing Flat 1-Level:**
    - Endpoint Central ditempatkan di `routes/central/tenancy.php` (atau file baru maksimal 1 level di bawah `routes/central/`, misal `routes/central/operations.php`) tanpa `Route::domain()`, sehingga otomatis terisolasi oleh `PreventAccessFromTenantDomains`.
    - Penyesuaian `/dashboard` Universal tetap berada di `routes/universal/dashboard.php` melalui Controller tipis yang membedakan konteks `tenancy()->initialized` (Tenant vs Central).
- **Proteksi Route Eksplisit:**
    - Manajemen Tenant: `permission:tenants.view`, `permission:tenants.create`, `permission:tenants.update`, `permission:tenants.delete`.
    - Central Audit Log & Queue Monitor: `permission:system.audit.view`.
    - Support Impersonation: `permission:tenants.manage` (atau `permission:tenants.update`).
- **Thin Controller, OOP Service Layer & FormRequest:** Seluruh logika bisnis, provisioning database, retry job, dan audit berada di `app/Services/Central/` (dan `app/Services/Audit/`).
- **Standar Frontend & Anti-Slop UI:** React 19 + TypeScript ketat (tanpa `any`), shadcn/ui, Wayfinder (tanpa URL hardcode), `tabular-nums`, empty/loading/error state lengkap, dan aksesibilitas keyboard.
- **1 Langkah per Giliran & Verifikasi Wajib:** Kerjakan tepat 1 langkah per turn; jalankan `php artisan test --parallel --processes=4`, `./vendor/bin/phpstan analyse`, `./vendor/bin/pint --test`, `npm run check:fix`, `npm run build`, dan `npx tsc --noEmit` hingga lulus 100% sebelum mencentang `[x]` dan memperbarui `docs/CHANGELOG.md`.

---

## 3. Rencana Checklist Langkah-Langkah Kecil

### Milestone 16: Manajemen Tenant & Provisioning (`/tenants` — PRD F4.1)

Fokus: Mengaktifkan penuh pengelolaan siklus hidup instansi dari UI Central sesuai menu `Manajemen Tenant` yang sudah ada di `CentralMenuSeeder`.

- [x] **Langkah 16.1: Backend Manajemen Tenant, Provisioning & Pemetaan User (`sys_tenants`, `sys_domains`, `sys_tenant_user`)**
    - OOP Service `App\Services\Central\CentralTenantManagementService`: daftar/filter tenant beserta jumlah domain & user (`sys_tenant_user`), pembuatan tenant baru (membuat `Tenant` + `Domain`, memicu migrasi & seeder tenant `stancl/tenancy`, serta membuat/menghubungkan akun Admin Tenant pertama ber-role `admin_tenant`), pembaruan profil/status (`is_active` suspend/aktif), pengelolaan anggota `sys_tenant_user`, serta penghapusan tenant aman (termasuk proteksi konfirmasi).
    - FormRequest (`StoreTenantRequest`, `UpdateTenantRequest`, `AttachTenantUserRequest`), Thin Controller `App\Http\Controllers\Central\TenantController`, dan rute 1-level di `routes/central/tenancy.php` (`GET /tenants`, `POST /tenants`, `PUT /tenants/{tenant}`, `PATCH /tenants/{tenant}/toggle-status`, `POST /tenants/{tenant}/users`, `DELETE /tenants/{tenant}/users/{user}`, `DELETE /tenants/{tenant}` berproteksi `permission:tenants.*`).
    - Feature test isolasi domain (`404` di subdomain tenant), proteksi RBAC (`403`), provisioning tenant baru beserta database & Admin Tenant pertamanya, toggle suspend/aktif, serta attach/detach user.

- [x] **Langkah 16.2: UI Halaman Manajemen Tenant (`/tenants`)**
    - Perbarui `CentralMenuSeeder` jika perlu agar `route_name` menu `Manajemen Tenant` mengarah ke `central.tenants.index`.
    - Frontend React (`resources/js/pages/central/tenants/index.tsx` + komponen dialog terkait, shadcn/ui + Wayfinder):
        - Pencarian & filter status (Aktif / Suspend), tabel desktop & kartu mobile (`tabular-nums`: nama, slug/subdomain, jumlah user, status aktif, tanggal dibuat).
        - Dialog **Tambah Instansi Baru** (nama instansi, slug subdomain dengan pratinjau URL, email kontak, opsi buat/pilih Admin Tenant pertama, state loading/validasi inline).
        - Dialog **Ubah Instansi & Kelola Admin/User** (edit profil, toggle **Suspend / Aktifkan**, daftar user terhubung di `sys_tenant_user` beserta form tambah/cabut akses) dan dialog konfirmasi hapus aman.

---

### Milestone 17: Central System Audit Log (`sys_audit_trails` — PRD F4.2)

Fokus: Menyediakan jejak audit _immutable_ tingkat platform untuk seluruh aksi sensitif Admin SaaS dengan mengaktifkan izin `system.audit.view`.

- [x] **Langkah 17.1: Migrasi `sys_audit_trails`, Model & Service Audit Central**
    - Migrasi Central DB (`database/migrations/`): tabel `sys_audit_trails` (`id`, `actor_user_id`, `actor_name`, `actor_email`, `tenant_id` nullable, `action`, `auditable_type`, `auditable_id`, `auditable_label`, `summary`, `before_json`, `after_json`, `metadata_json`, `ip_address`, `user_agent`, `created_at` tanpa `updated_at`) & Model `App\Models\CentralAuditTrail` (`use CentralConnection;`).
    - OOP Service `App\Services\Central\CentralAuditTrailService`: metode `record()` _immutable_ serta `listLogs()` dengan filter `action`, `tenant_id`, `actor_user_id`, rentang tanggal, dan pencarian.
    - Integrasikan pencatatan audit ke aksi Admin SaaS: `TenantController` (buat/ubah/suspend/hapus/kelola user tenant), `AiQuotaController` (ubah kuota/toggle AI), serta `Central\Rbac\UserController` & `RoleController` (perubahan akses Central).
    - Unit & feature test imutabilitas log, pencatatan `before_json`/`after_json` pada perubahan tenant & kuota AI, serta filter query.

- [x] **Langkah 17.2: UI & Endpoint Central System Audit Log (`/system-audit`)**
    - Thin Controller `App\Http\Controllers\Central\SystemAuditController` (`index`), rute `GET /system-audit` di `routes/central/operations.php` berproteksi `permission:system.audit.view`, dan penambahan menu **Audit Sistem** di `CentralMenuSeeder`.
    - Frontend React (`resources/js/pages/central/system-audit/index.tsx`, shadcn/ui + Wayfinder): filter tenant, aksi, pencarian, tabel/kartu `tabular-nums`, dialog detail perubahan (`before_json` vs `after_json`, IP, User Agent), serta empty/loading/error state.
    - Feature test isolasi domain (`404` di tenant) dan proteksi `permission:system.audit.view`.

---

### Milestone 18: Dashboard Eksekutif Central (`/dashboard` Konteks Central — PRD F4.3)

Fokus: Menggantikan tampilan `/dashboard` statis ketika diakses Superadmin di domain Central dengan data operasional platform yang nyata.

- [ ] **Langkah 18.1: Backend & UI Dashboard Eksekutif Central**
    - OOP Service `App\Services\Central\CentralDashboardService`: agregasi metrik real-time Central DB (`total_tenants`, `active_tenants`, `suspended_tenants`, `total_users`, `ai_tokens_used_month`, `ai_tokens_limit_month`, `pending_jobs_count`, `failed_jobs_count`, daftar 5 tenant terbaru, serta daftar tenant mendekati batas kuota AI `>= 80%`).
    - Perbarui `routes/universal/dashboard.php` + Controller tipis `App\Http\Controllers\Universal\DashboardController`: saat `tenancy()->initialized` tetap merender dashboard tenant, dan saat di domain Central merender `resources/js/pages/central/dashboard.tsx` dengan metrik nyata (atau fallback aman bila user Central belum memiliki akses manajemen).
    - Frontend React (`resources/js/pages/central/dashboard.tsx`, shadcn/ui + Wayfinder): metrik `tabular-nums`, daftar tenant terbaru & peringatan kuota AI, serta tautan cepat menuju `/tenants`, `/ai-quotas`, `/queue-monitor`, dan `/system-audit`.
    - Feature test render Inertia `/dashboard` pada konteks Central vs Tenant dan akurasi metrik agregat.

---

### Milestone 19: Monitoring Queue & Failed Jobs (PRD F4.4)

Fokus: Memberikan visibilitas dan kendali pemulihan job asinkron (`jobs` & `failed_jobs`) kepada Superadmin SaaS dari UI Central.

- [ ] **Langkah 19.1: Backend & UI Panel Queue Monitor (`/queue-monitor`)**
    - OOP Service `App\Services\Central\QueueMonitorService`: membaca antrean tertunda (`jobs`), daftar job gagal (`failed_jobs` beserta ringkasan exception dan parsing nama job/payload aman), aksi `retryJob($uuid)`, `retryAll()`, `deleteFailedJob($uuid)`, dan `flushFailedJobs()` melalui `Artisan::call('queue:retry', ...)` / query aman, serta mencatat aksi retry/flush ke `CentralAuditTrailService`.
    - Thin Controller `App\Http\Controllers\Central\QueueMonitorController`, rute 1-level di `routes/central/operations.php` (`GET /queue-monitor`, `POST /queue-monitor/failed/{uuid}/retry`, `POST /queue-monitor/failed/retry-all`, `DELETE /queue-monitor/failed/{uuid}` berproteksi `permission:system.audit.view`), dan menu **Monitor Antrean** di `CentralMenuSeeder`.
    - Frontend React (`resources/js/pages/central/queue-monitor/index.tsx`, shadcn/ui + Wayfinder): metrik ringkas (`pending`, `failed` `tabular-nums`), tab **Job Gagal** & **Antrean Tertunda**, dialog detail stack trace error, tombol **Retry** / **Hapus** dengan konfirmasi, serta empty/loading/error state.
    - Feature test isolasi domain (`404` di tenant), proteksi permission (`403`), retry/hapus `failed_jobs`, dan pencatatan audit.

---

### Milestone 20: Support Impersonation Ter-Audit (PRD F4.5)

Fokus: Memungkinkan Superadmin SaaS masuk sementara ke subdomain instansi untuk troubleshooting tanpa password pengguna dan dengan jejak audit penuh.

- [ ] **Langkah 20.1: Backend & UI Support Impersonation via One-Time SSO Token**
    - Perbarui `SsoService` / `Auth\SsoToken` agar mendukung flag metadata impersonasi (`impersonated_by_user_id` di payload/session) serta metode `CentralTenantManagementService::createImpersonationRedirect()` yang memvalidasi `tenants.manage`, memilih Admin Tenant target aktif di instansi tersebut, mencatat event `tenant.impersonation_started` ke `CentralAuditTrailService`, dan menerbitkan _One-Time SSO Token_ (TTL 60 detik).
    - Rute `POST /tenants/{tenant}/impersonate` di `routes/central/tenancy.php` (`permission:tenants.manage`) dan tombol **Masuk Dukungan** pada halaman `/tenants` (dengan dialog konfirmasi alasan dukungan).
    - Penanda banner di layout aplikasi tenant (`AppSidebarLayout` / `AppSidebarHeader`) ketika sesi aktif merupakan sesi impersonasi dukungan, lengkap dengan tombol **Keluar Sesi Dukungan** untuk kembali ke domain Central.
    - Feature test isolasi domain, proteksi `permission:tenants.manage` (`403`), penolakan jika tenant tidak aktif/tidak memiliki admin aktif, konsumsi one-time token SSO, kemunculan prop sesi impersonasi di Inertia, dan pencatatan ke `sys_audit_trails`.

---

## 4. Strategi Pengujian & Verifikasi Fase 4

Setiap langkah wajib lulus verifikasi 100% sebelum dicentang `[x]` dan dicatat ke `docs/CHANGELOG.md`:

1. `php artisan test --parallel --processes=4`
2. `./vendor/bin/phpstan analyse` & `./vendor/bin/pint --test` (0 error pada berkas perubahan)
3. `npm run check:fix`, `npm run build`, dan `npx tsc --noEmit` (0 error)
