# Rencana Implementasi Bertahap: Fase 3 (Integrasi AI Asinkron & Command Bar)

Dokumen ini adalah rencana teknis lanjutan setelah tuntasnya `docs/plans/fase-2-smart-integrity-offline-kiosk.md` untuk proyek **Presentify (Sistem Presensi Dinamis Multi-Tenant)** berdasarkan spesifikasi **PRD Fase 3 (F3.1–F3.3)** pada `docs/prd.md` dan pedoman arsitektur operasional `AGENTS.md`.

---

## 1. Ringkasan & Tujuan Fase 3

Fase 3 menambahkan kapabilitas kecerdasan praktis berbiaya efisien di atas fondasi presensi, integritas lapangan, workflow persetujuan, dan RBAC dari Fase 1–2:

1. **Fondasi AI Gateway, Kuota Tenant & Aktivasi `leave.approve_all_units`:** Abstraksi penyedia AI (dengan _mock/deterministic fallback_ untuk pengujian tanpa internet), pembatasan kuota token per instansi di Central DB, pencatatan pemakaian token, serta aktivasi izin `leave.approve_all_units` untuk verifikator lintas unit.
2. **AI Fraud Scoring Asinkron (PRD F3.1):** Analisis asinkron berbasis Laravel Queue untuk menilai risiko kecurangan presensi (_screen moiré_, kesesuaian latar belakang lokasi / _scene check_, dan pola waktu absen mekanis berulang) dengan tinjauan admin yang tercatat di audit trail.
3. **AI OCR + Validator Surat (PRD F3.2):** Unggahan surat dokter, surat izin, atau SPT dengan ekstraksi otomatis data ke form React (_auto-fill_) serta validasi kecocokan tanggal surat terhadap rentang pengajuan di `att_leave_requests`.
4. **AI Command Bar `Cmd+K` (PRD F3.3):** Antarmuka `Command` shadcn/ui yang terlindungi `ai.command_bar.use` untuk **Text-to-Query** (eksekusi query _read-only_ terisolasi per database tenant) dan **Text-to-Policy** (penyusunan draf `att_policies.rules_json` dari instruksi bahasa natural).
5. **Panel Monitoring & Pengaturan Kuota AI Tenant (PRD F3.4):** Antarmuka Central Superadmin di domain Central untuk memantau penggunaan token AI per instansi, riwayat log pemakaian per fitur (`sys_ai_usage_logs`), serta mengatur batas kuota bulanan dan status aktif layanan AI per tenant (`sys_ai_quotas`).

---

## 2. Aturan Arsitektur & Operasional (Sesuai `AGENTS.md`)

### 2.1 Penambahan Tabel & Model (Table Prefix Conventions)

- **Central DB (`database/migrations/`):** Menggunakan trait `CentralConnection`:
    - `sys_ai_quotas` (`tenant_id`, `monthly_token_limit`, `tokens_used`, `period_month`, `is_enabled`).
    - `sys_ai_usage_logs` (`tenant_id`, `user_id`, `feature` [`fraud_scoring` | `ocr_document` | `command_bar` | `policy_draft`], `model`, `prompt_tokens`, `completion_tokens`, `latency_ms`, `status`, `error_message`).
- **Tenant DB (`database/migrations/tenant/`):** Tanpa `CentralConnection`:
    - `att_fraud_assessments` (`attendance_id`, `member_id`, `risk_score` `0..100`, `risk_level` [`low` | `medium` | `high` | `critical`], `signals_json`, `model_name`, `analyzed_at`, `review_status` [`pending` | `confirmed_fraud` | `false_positive`], `reviewed_by_member_id`, `reviewed_at`, `review_notes`).
    - Kolom eksisting yang diaktifkan penuh: `att_attendances.fraud_score` dan `att_leave_requests.ocr_payload` + `attachment_path`.

### 2.2 Arsitektur 3-Layer Routing, Keamanan AI & Eksekusi

- **Routing Flat 1-Level:** Endpoint AI ditempatkan pada `routes/central/tenancy.php` (panel monitoring & pengaturan kuota AI tenant di Central), `routes/tenant/ai.php` (Command Bar & Text-to-Policy), dan `routes/tenant/attendance.php` (fraud assessment & OCR), tanpa `Route::domain()` dan maksimal 1 level folder.
- **Proteksi Route Eksplisit:** Seluruh endpoint Command Bar dilindungi middleware Spatie `permission:ai.command_bar.use`; tinjauan fraud memakai `permission:attendance.override`; pratinjau OCR memakai `permission:leaves.create`.
- **Isolasi Data Mutlak pada Text-to-Query:** Query yang dihasilkan AI wajib melewati validator SQL _read-only_ (`SELECT` tunggal, hanya tabel tenant `org_*`, `att_*`, `wf_*`; menolak mutasi, multi-statement, akses `sys_*`/`users`/`rbac_*` sensitif, dan wajib memakai koneksi `tenant` dengan batas baris & timeout).
- **Thin Controller & OOP Service Layer:** Logika pemanggilan AI, guard kuota, validator SQL, job queue, dan kalkulasi skor berada di `app/Services/AI/` dan `app/Jobs/AI/`.
- **1 Langkah per Giliran & Verifikasi Wajib:** Kerjakan tepat 1 langkah checklist per turn, pastikan `php artisan test --parallel --processes=4`, `npm run check:fix`, `npx tsc --noEmit`, `npm run build`, `phpstan analyse`, dan `pint --test` lulus sebelum mencatat `[x]` dan memperbarui `docs/CHANGELOG.md`.

---

## 3. Rencana Checklist Langkah-Langkah Kecil

### Milestone 11: Fondasi AI Gateway, Kuota Tenant & `leave.approve_all_units`

Fokus: Menyiapkan infrastruktur AI multi-tenant yang aman terhadap kuota dan menyelesaikan izin verifikator lintas unit.

- [x] **Langkah 11.1: Konfigurasi AI Gateway, Kuota Token & Logging (`sys_ai_*`)**
    - Konfigurasi `config/ai.php` dengan abstraksi driver (`gemini`, `openai_compatible`, dan `mock` deterministik untuk pengujian tanpa akses internet).
    - Migrasi Central DB: `sys_ai_quotas` & `sys_ai_usage_logs` beserta Model Eloquent ber-`CentralConnection` (`AiQuota`, `AiUsageLog`).
    - OOP Service `App\Services\AI\AiGatewayService`: memeriksa ketersediaan kuota tenant aktif, mencatat pemakaian token per fitur, dan menyediakan metode terstruktur untuk teks, JSON tervalidasi, dan vision/dokumen.
    - Unit & feature test penegakan batas kuota per tenant, pencatatan log ke Central DB, dan isolasi antar tenant.

- [x] **Langkah 11.2: Aktivasi Standalone Permission `leave.approve_all_units`**
    - Perbarui `App\Services\Workflow\ApprovalExecutionService::canMemberActOnApproval()` dan `getInboxData()` agar pegawai/verifikator yang memiliki permission `leave.approve_all_units` dapat memproses persetujuan izin/cuti lintas semua unit (tetap memblokir _self-approval_ dan tetap menghormati urutan `current_step`).
    - Feature test verifikasi lintas unit untuk pemegang `leave.approve_all_units` vs penolakan untuk verifikator tanpa izin tersebut.

---

### Milestone 12: AI Fraud Scoring Asinkron (PRD F3.1)

Fokus: Menilai risiko kecurangan presensi secara asinkron di background queue tanpa memperlambat proses check-in/out.

- [x] **Langkah 12.1: Migrasi `att_fraud_assessments`, Service & Queued Job**
    - Migrasi Tenant DB: `att_fraud_assessments` (`attendance_id`, `member_id`, `risk_score`, `risk_level`, `signals_json`, `model_name`, `analyzed_at`, `review_status`, `reviewed_by_member_id`, `reviewed_at`, `review_notes`) & Model `AttendanceFraudAssessment`.
    - OOP Service `App\Services\AI\AttendanceFraudScoringService`: menggabungkan sinyal heuristik (keteraturan jam absen mekanis berulang, anomali lokasi, durasi liveness terlalu seragam) dan analisis vision opsional foto selfie pada tenant disk (_screen moiré_ & _scene check_) melalui `AiGatewayService`, lalu memperbarui `att_attendances.fraud_score`.
    - Queued Job `App\Jobs\AI\AnalyzeAttendanceFraudJob` (menjaga konteks `stancl/tenancy`) yang di-dispatch dari `AttendanceCheckInService` saat check-in/out maupun `OfflineAttendanceSyncService`.
    - Unit & feature test dispatch job (`Queue::fake()`) serta eksekusi sinkron pada driver `mock` yang mengisi `fraud_score` dan `att_fraud_assessments`.

- [x] **Langkah 12.2: UI Skor Fraud & Tinjauan Admin pada Laporan Kehadiran**
    - FormRequest `ReviewFraudAssessmentRequest`, Thin Controller `FraudAssessmentController`, serta rute di `routes/tenant/attendance.php` (`GET /attendance/fraud-assessments`, `POST /attendance/fraud-assessments/{assessment}/review` berproteksi `permission:attendance.override`).
    - Perluasan `AttendanceReportService` dan `resources/js/pages/tenant/attendance/reports/index.tsx`: menampilkan kolom/badge **Skor Risiko (`fraud_score`)** (`tabular-nums`), dialog rincian sinyal kecurangan, dan tombol tinjauan admin (_Konfirmasi Pelanggaran_ / _False Positive_) yang tercatat ke `AuditTrailService`.
    - Feature test proteksi permission, perubahan `review_status`, dan jejak audit.

---

### Milestone 13: AI OCR + Validator Surat Izin & SPT (PRD F3.2)

Fokus: Mempercepat pengisian form izin/cuti/dinas luar sekaligus membantu verifikator mendeteksi ketidaksesuaian tanggal surat.

- [x] **Langkah 13.1: Upload Lampiran Surat, Service OCR & Queued Job**
    - Perbarui `StoreLeaveRequestRequest` dan `LeaveRequestController::store` untuk mendukung unggahan berkas lampiran surat (`jpg`, `jpeg`, `png`, `webp`, `pdf`) ke tenant storage disk (`att_leave_requests.attachment_path`).
    - OOP Service `App\Services\AI\DocumentOcrService` & Queued Job `App\Jobs\AI\ProcessLeaveDocumentOcrJob`: mengekstrak `document_type`, `document_number`, `issuer_name`, `extracted_start_date`, `extracted_end_date`, `patient_or_employee_name`, `confidence`, dan `date_mismatch` ke `att_leave_requests.ocr_payload`.
    - Endpoint pratinjau langsung `POST /leave-requests/ocr-preview` (`permission:leaves.create`) untuk auto-fill sebelum pengajuan dikirim, serta endpoint unduh aman lampiran surat.
    - Feature test preview OCR, deteksi ketidaksesuaian tanggal surat, penyimpanan lampiran terisolasi per tenant, dan dispatch job.

- [x] **Langkah 13.2: UI Auto-Fill OCR & Validasi Surat di Form Izin & Kotak Persetujuan**
    - Frontend React (`resources/js/pages/tenant/attendance/leave-requests/index.tsx`): komponen unggah lampiran surat + tombol **Pindai Surat (AI OCR)**, state loading/error, auto-fill `start_date`, `end_date`, dan ringkasan alasan, serta banner peringatan jika tanggal surat tidak cocok.
    - Frontend React (`resources/js/pages/tenant/workflow/approvals/index.tsx`): menampilkan badge status validasi OCR, ringkasan metadata surat yang diekstrak, dan tautan pratinjau/unduh lampiran bagi atasan/verifikator.

---

### Milestone 14: AI Command Bar `Cmd+K` — Text-to-Query & Text-to-Policy (PRD F3.3)

Fokus: Menyediakan asisten perintah cepat bagi admin/pimpinan untuk membaca data kehadiran dan menyusun draf kebijakan secara aman.

- [x] **Langkah 14.1: Tenant-Isolated Read-Only `TextToQueryService`**
    - OOP Service `App\Services\AI\TextToQueryService`: menyusun prompt dengan skema terbatas tabel tenant (`org_units`, `org_members`, `att_attendances`, `att_policies`, `att_leave_requests`, `att_overtime_requests`), memvalidasi SQL hasil AI dengan parser/whitelist ketat (hanya 1 statement `SELECT`, menolak DDL/DML, menolak akses tabel `users`, `sys_*`, `rbac_*`, `auth_*`), mengeksekusi query pada koneksi `tenant` dengan batas maksimal `100` baris, dan merangkum hasil.
    - Endpoint `POST /ai/command/query` pada `routes/tenant/ai.php` (`permission:ai.command_bar.use`) dengan pencatatan audit ke `AuditTrailService`.
    - Unit & feature test keamanan: memblokir query mutasi, multi-statement, akses tabel terlarang, serta memastikan isolasi koneksi tenant.

- [x] **Langkah 14.2: `TextToPolicyService` (Draft Generator Kebijakan Presensi)**
    - OOP Service `App\Services\AI\TextToPolicyService`: mengubah deskripsi aturan bahasa natural menjadi payload terstruktur (`name`, `work_pattern`, `allowed_methods`, dan `rules_json` lengkap sesuai standar `StorePolicyRequest` termasuk zona waktu, toleransi harian/bulanan, dan geofence) tanpa langsung menyimpan ke database.
    - Endpoint `POST /ai/command/policy-draft` pada `routes/tenant/ai.php` (`permission:ai.command_bar.use` + `permission:policies.create`).
    - Unit & feature test validasi output JSON terhadap aturan `StorePolicyRequest`.

- [x] **Langkah 14.3: UI Global AI Command Bar (`Cmd+K`) & Integrasi Halaman Kebijakan**
    - Komponen React global (`resources/js/components/ai/command-bar.tsx` menggunakan `Command` / `Dialog` shadcn/ui): shortcut keyboard `Ctrl+K` / `Cmd+K` dan tombol pemicu di header sidebar (`resources/js/components/app-sidebar-header.tsx`) yang hanya tampil jika `can('ai.command_bar.use')`.
    - Menyediakan 2 tab fungsional: **Tanya Data** (_Text-to-Query_ dengan tabel hasil `tabular-nums`, pratinjau SQL _read-only_, empty/loading/error state) dan **Draf Kebijakan** (_Text-to-Policy_ dengan pratinjau aturan + tombol **Buka di Form Kebijakan** ke `/policies` membawa draf awal).
    - Pembaruan `resources/js/pages/tenant/attendance/policies/index.tsx` untuk menerima draf kebijakan dari Command Bar ke dialog buat kebijakan baru.

---

### Milestone 15: Panel Monitoring & Pengaturan Kuota AI Tenant (PRD F3.4 — Central Superadmin)

Fokus: Memberikan visibilitas penuh dan kendali batas kuota token AI per instansi kepada Superadmin SaaS di domain Central tanpa menyentuh database tenant.

- [x] **Langkah 15.1: Backend Monitoring & Pengaturan Kuota AI Tenant (Central DB)**
    - OOP Service `App\Services\AI\CentralAiQuotaManagementService`: agregasi kuota bulanan (`sys_ai_quotas`) lintas seluruh tenant (`sys_tenants`), statistik pemakaian & rincian log per fitur/status (`sys_ai_usage_logs`), serta pembaruan `monthly_token_limit` dan `is_enabled` (termasuk reset/penyesuaian kuota periode aktif).
    - FormRequest `UpdateTenantAiQuotaRequest`, Thin Controller `App\Http\Controllers\Central\AiQuotaController` (`index`, `update`), dan rute 1-level di `routes/central/tenancy.php` (`GET /ai-quotas` berproteksi `permission:tenants.view`, `PATCH /ai-quotas/{tenant}` berproteksi `permission:tenants.update`).
    - Feature test isolasi domain (404 di subdomain tenant), proteksi permission Central (`403` untuk non-Superadmin), pembaruan batas kuota & toggle status AI tenant, serta filter log pemakaian.

- [x] **Langkah 15.2: UI Panel Monitoring & Pengaturan Kuota AI Tenant (Central React)**
    - Perbarui `CentralMenuSeeder` untuk menambahkan menu `Kuota AI Tenant` (`/ai-quotas`, `permission_prefix: 'tenants'` atau sub-menu di bawah `Manajemen Tenant`).
    - Frontend React (`resources/js/pages/central/ai-quotas/index.tsx`, shadcn/ui + Wayfinder):
        - Ringkasan metrik agregat (`tabular-nums`: total token terpakai bulan ini, jumlah tenant aktif AI, jumlah tenant mendekati/melebihi batas, total request gagal/quota exceeded).
        - Filter periode bulan (`YYYY-MM`), pencarian instansi, serta tabel kuota per tenant (progress bar pemakaian terhadap `monthly_token_limit`, sisa token, status aktif/nonaktif, dan dialog **Atur Kuota** untuk mengubah batas token atau menonaktifkan AI tenant).
        - Tab/panel **Log Pemakaian AI** (`sys_ai_usage_logs`) dengan filter tenant, fitur (`fraud_scoring`, `ocr_document`, `command_bar`, `policy_draft`), status (`success`, `failed`, `quota_exceeded`), model, token, dan latensi (`tabular-nums`), lengkap dengan empty/loading/error state.

---

## 4. Strategi Pengujian & Verifikasi Fase 3

Setiap langkah wajib lulus verifikasi sebelum dicentang `[x]` dan dicatat ke `docs/CHANGELOG.md`:

1. `php artisan test --parallel --processes=4` (lulus 100%, menggunakan driver AI `mock` agar deterministik dan bebas ketergantungan jaringan eksternal).
2. `./vendor/bin/phpstan analyse` & `./vendor/bin/pint --test` (0 errors pada berkas perubahan).
3. `npm run check:fix`, `npx tsc --noEmit`, dan `npm run build` (`vp build`, 0 errors).
