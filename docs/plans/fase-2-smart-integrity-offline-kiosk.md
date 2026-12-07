# Rencana Implementasi Bertahap: Fase 2 (Smart Integrity, Offline-First & Mode Kiosk)

Dokumen ini adalah rencana teknis lanjutan setelah tuntasnya `docs/plans/fase-1-core-system.md` untuk proyek **Presentify (Sistem Presensi Dinamis Multi-Tenant)** berdasarkan spesifikasi **PRD Fase 2 (F2.1–F2.4)** pada `docs/prd.md` dan pedoman arsitektur operasional `AGENTS.md`.

---

## 1. Ringkasan & Tujuan Fase 2

Fase 2 membangun diferensiasi operasional lapangan di atas fondasi Fase 1 (`org_members`, `org_units`, `att_policies`, `PolicyEvaluatorService`, `att_attendances`, `AuditTrailService`, dan Universal Spatie RBAC):

1. **Check-In/Check-Out & Client-Side Liveness Detection (PRD F2.1):** Alur presensi harian pegawai dengan deteksi wajah dan tantangan gerakan (kedip mata / toleh kepala) langsung di browser React via WebRTC sebelum tombol presensi aktif.
2. **Deteksi Anomali Lokasi & Device Binding (PRD F2.2):** Validasi radius _geofence_, whitelist WiFi/IP kantor, deteksi _impossible travel_, penguncian 1 akun ke 1 _device fingerprint_, serta alur admin _reset device_ dan _attendance override_.
3. **Offline-First Mode — PWA + IndexedDB (PRD F2.3):** Penyimpanan lokal terenkripsi dengan _HMAC signed payload_ saat tanpa jaringan dan _auto-sync_ idempoten saat kembali online.
4. **Mode Kiosk / Anjungan Bersama (PRD F2.4):** Pairing perangkat lobi via 6-digit pairing code (ditukar _scoped token_ peran `kiosk`), rotasi QR Code TOTP dinamis setiap 15–30 detik, dan mode pemindaian bergantian.

---

## 2. Aturan Arsitektur & Operasional (Sesuai `AGENTS.md`)

### 2.1 Penambahan Konvensi Prefix & Tabel Fase 2

Seluruh tabel baru ditempatkan di **Tenant DB** (`database/migrations/tenant/`) kecuali dinyatakan lain:

- `att_` : Perluasan `att_attendances` (kolom foto selfie, metadata liveness, fingerprint perangkat, `client_recorded_at`, `client_uuid`, `offline_payload_signature`, `integrity_flags`) serta `att_location_anomalies` untuk log pelanggaran geofence/_impossible travel_.
- `org_` : `org_member_devices` (riwayat perangkat terikat, metadata browser/OS, waktu binding & reset) mendampingi `org_members.device_fingerprint`.
- `kiosk_` : `kiosk_devices` (perangkat anjungan terotorisasi, `token_hash`, `totp_secret`, lokasi/unit, status) dan `kiosk_pairing_codes` (kode 6-digit hash ber-TTL untuk pairing awal).

### 2.2 Aturan Routing, Controller & Eksekusi

- **3-Layer Middleware Routing (Flat 1-Level):** Endpoint baru ditambahkan pada `routes/tenant/attendance.php` dan `routes/tenant/kiosk.php` (maksimal 1 level folder di bawah `routes/tenant/`, dilindungi middleware Spatie `permission:*`).
- **Thin Controller & OOP Service Layer:** Seluruh kalkulasi geofence, Haversine, verifikasi HMAC, TOTP, dan transaksi database wajib berada di `app/Services/<Domain>/`; validasi input wajib lewat `FormRequest`.
- **1 Langkah per Giliran & Verifikasi Wajib:** Kerjakan tepat 1 langkah checklist per turn, pastikan `php artisan test`, `npm run build`, `tsc --noEmit`, `phpstan analyse`, dan `pint --test` lulus sebelum mencatat ke `docs/CHANGELOG.md`.

---

## 3. Rencana Checklist Langkah-Langkah Kecil

### Milestone 7: Alur Presensi Check-In/Out & Client-Side Liveness Detection (PRD F2.1)

Fokus: Menyediakan endpoint dan UI presensi harian end-to-end dengan verifikasi liveness di sisi klien (browser).

- [x] **Langkah 7.1: Migrasi Kolom Integritas `att_attendances` & Backend Check-In/Check-Out Core**
    - Migrasi Tenant DB: menambahkan kolom `client_uuid` (unique nullable), `check_in_photo_path`, `check_out_photo_path`, `device_fingerprint`, `liveness_meta` (JSON), `integrity_flags` (JSON), `client_recorded_at`, dan `offline_payload_signature` pada `att_attendances`.
    - FormRequest: `App\Http\Requests\Tenant\Attendance\CheckInRequest` & `CheckOutRequest` (validasi metode absen, koordinat GPS opsional, selfie terkompresi, dan payload liveness).
    - OOP Service: `App\Services\Attendance\AttendanceCheckInService` (resolve policy aktif via `PolicyManagementService`, evaluasi ketepatan waktu via `PolicyEvaluatorService`, simpan foto selfie ke tenant storage disk, cegah double check-in di tanggal yang sama, dan rekam audit log).
    - Thin Controller & Routes: `App\Http\Controllers\Tenant\Attendance\CheckInController` (`index`, `checkIn`, `checkOut`) di `routes/tenant/attendance.php` (`permission:attendances.view`, `permission:attendances.create`).
    - Feature test: check-in & check-out normal (fixed, shift, flexi-time), pencegahan double check-in, penyimpanan foto ke tenant disk, dan proteksi 403.

- [x] **Langkah 7.2: Halaman Presensi Pegawai & WebRTC Camera Capture UI**
    - Frontend React (`resources/js/pages/tenant/attendance/check-in.tsx`, shadcn/ui + Wayfinder):
        - Ringkasan status presensi hari ini (jam masuk/pulang, policy aktif, metode yang diizinkan, jam server real-time `tabular-nums`).
        - Komponen kamera WebRTC (`resources/js/components/attendance/camera-capture.tsx`) dengan preview responsif, kompresi gambar client-side (WebP/JPEG), izin kamera, fallback pesan error yang jelas, serta mode Browser Check-in / WiFi tanpa kamera jika policy tidak mewajibkan selfie.
        - Riwayat 7 hari terakhir pegawai di bagian bawah halaman.
    - Perbarui `TenantMenuSeeder` agar route menu `Catat Kehadiran` mengarah ke `tenant.attendance.check-in.index`.

- [x] **Langkah 7.3: Client-Side Liveness Detection Engine di Browser React**
    - Modul deteksi wajah & gerakan di sisi klien (`resources/js/lib/liveness/`): deteksi keberadaan wajah tunggal + tantangan acak berurutan (kedip mata / toleh kiri / toleh kanan) di browser via WebRTC tanpa memanggil API LLM eksternal.
    - Integrasi dengan `camera-capture.tsx`: tombol **Catat Kehadiran** tetap terkunci hingga tantangan liveness lulus; hasil skor kepercayaan, jenis tantangan, dan durasi dikirim sebagai `liveness_meta` bersama foto selfie.
    - Validasi backend di `AttendanceCheckInService`: memverifikasi keberadaan dan kelengkapan `liveness_meta` ketika policy mensyaratkan metode `gps_selfie`.
    - Unit/feature test validasi backend untuk payload liveness lengkap vs ditolak jika kosong saat diwajibkan policy.

---

### Milestone 8: Deteksi Anomali Lokasi & Device Binding (PRD F2.2)

Fokus: Mencegah _fake GPS_, absen luar radius, dan titip absen melalui penguncian perangkat.

- [x] **Langkah 8.1: Geofence Radius, WiFi/IP Kantor & Impossible Travel Validator**
    - Migrasi Tenant DB: `att_location_anomalies` (`member_id`, `attendance_id`, `anomaly_type` [`outside_geofence` | `invalid_ip` | `impossible_travel` | `mock_location`], `distance_meters`, `speed_kmh`, `meta_json`, `resolved_at`, `resolved_by_member_id`).
    - OOP Service: `App\Services\Attendance\LocationIntegrityService`:
        - Kalkulasi jarak Haversine terhadap daftar koordinat & radius kantor di `att_policies.rules_json`.
        - Validasi IP / CIDR kantor untuk metode `office_wifi`.
        - Deteksi _impossible travel_ dengan membandingkan koordinat & selisih waktu dari record presensi sebelumnya (ambang kecepatan tidak wajar, misal > 900 km/jam atau perpindahan lintas kota dalam menit).
        - Pengecualian teraudit bagi pengguna yang memiliki standalone permission `attendance.bypass_geofence`.
    - Integrasi `LocationIntegrityService` ke `AttendanceCheckInService` + unit/feature test untuk semua skenario radius, IP, impossible travel, dan bypass permission.

- [x] **Langkah 8.2: Device Fingerprinting & Device Binding (1 Akun = 1 Perangkat)**
    - Migrasi Tenant DB: `org_member_devices` (`member_id`, `fingerprint_hash`, `device_label`, `user_agent`, `bound_at`, `last_seen_at`, `revoked_at`, `revoked_by_member_id`, `revoke_reason`).
    - Helper client-side (`resources/js/lib/device-fingerprint.ts`) untuk menghasilkan fingerprint perangkat stabil (SHA-256) dan mengirimkannya otomatis pada setiap request check-in/out.
    - OOP Service: `App\Services\Organization\DeviceBindingService` (binding otomatis pada presensi pertama ke `org_members.device_fingerprint` & `org_member_devices`, validasi kecocokan pada presensi berikutnya, serta penolakan 422/403 informatif jika perangkat berbeda).
    - Feature test: auto-bind perangkat pertama, akses sukses dari perangkat sama, dan penolakan dari perangkat berbeda.

- [x] **Langkah 8.3: Admin Reset Device & Attendance Override UI**
    - FormRequest: `ResetMemberDeviceRequest` & `OverrideAttendanceRequest`.
    - OOP Service: perluasan `DeviceBindingService::resetDevice()` (mencabut record aktif di `org_member_devices`, mengosongkan `org_members.device_fingerprint`, mencatat ke `AuditTrailService`) dan `AttendanceOverrideService` (koreksi manual jam masuk/pulang/status oleh admin dengan alasan wajib + audit log _before/after_).
    - Thin Controller & Routes: endpoint `POST /organization/members/{member}/reset-device` (`permission:device.reset`) dan `POST /attendance/override` (`permission:attendance.override`).
    - Frontend React (shadcn/ui): tombol & dialog **Reset Perangkat** pada daftar/detail pegawai (`organization/members/index.tsx`) serta dialog **Koreksi Presensi (Override)** pada halaman laporan/riwayat kehadiran.
    - Feature test proteksi permission `device.reset` & `attendance.override` beserta verifikasi jejak audit di `log_audit_trails`.

---

### Milestone 9: Offline-First Mode — PWA, IndexedDB & Signed Sync (PRD F2.3)

Fokus: Memastikan pegawai di area minim sinyal tetap bisa melakukan presensi secara aman dan tersinkronisasi otomatis.

- [x] **Langkah 9.1: HMAC Payload Signing & Backend Batch Offline Sync**
    - OOP Service: `App\Services\Attendance\OfflineAttendanceSyncService`:
        - Endpoint penerbitan _per-session offline signing token/secret_ terikat user & tenant (`GET /attendance/offline-token`).
        - Validasi batch payload offline (`POST /attendance/offline-sync`): verifikasi tanda tangan HMAC-SHA256 (`client_uuid`, `member_id`, `action`, `client_recorded_at`, `lat`, `lng`, `device_fingerprint`), batas _clock-skew_ / umur maksimal offline (misal 72 jam), idempotency berbasis `client_uuid`, evaluasi via `PolicyEvaluatorService` + `LocationIntegrityService`, dan penyimpanan dengan `is_offline_sync = true`.
    - FormRequest: `OfflineSyncBatchRequest` & Thin Controller `OfflineSyncController` di `routes/tenant/attendance.php`.
    - Feature test: verifikasi HMAC valid, penolakan payload yang dimodifikasi jam/koordinatnya, idempotency duplikat `client_uuid`, dan batas umur payload offline.

- [ ] **Langkah 9.2: PWA Manifest, Service Worker & IndexedDB Encrypted Queue**
    - Tambahkan `public/manifest.webmanifest`, ikon PWA, serta pendaftaran Service Worker di `resources/js/` untuk caching aset statis dan halaman presensi.
    - Modul penyimpanan lokal (`resources/js/lib/offline-queue.ts`): penyimpanan antrean presensi (koordinat, timestamp, foto terkompresi, HMAC signature) ke IndexedDB terenkripsi menggunakan Web Crypto API (`AES-GCM`).
    - Integrasi pada `check-in.tsx`: ketika `navigator.onLine === false` atau request gagal karena jaringan terputus, presensi otomatis ditandatangani dan masuk ke antrean offline lokal dengan konfirmasi visual yang jelas.

- [ ] **Langkah 9.3: Auto-Sync Manager & UI Status Antrean Offline**
    - Hook React `resources/js/hooks/use-offline-sync.ts`: mendengarkan event `online`, menjalankan batch sync otomatis ke `/attendance/offline-sync`, menangani retry _exponential backoff_, dan menghapus item yang sudah terkonfirmasi server.
    - Komponen indikator di header/halaman presensi (`resources/js/components/attendance/offline-sync-banner.tsx`): menampilkan status Online/Offline, jumlah antrean tertunda (`tabular-nums`), tombol **Sinkronkan Sekarang**, serta detail error jika ada item yang ditolak server.

---

### Milestone 10: Mode Kiosk / Anjungan Bersama (PRD F2.4)

Fokus: Menyediakan perangkat lobi bersama dengan otorisasi aman dan QR Code dinamis anti-titip-absen.

- [ ] **Langkah 10.1: Migrasi & Pairing Perangkat Kiosk (`kiosk_*`)**
    - Migrasi Tenant DB: `kiosk_devices` (`id` ULID, `name`, `unit_id`, `token_hash`, `totp_secret`, `rotation_seconds`, `is_active`, `paired_at`, `last_heartbeat_at`) dan `kiosk_pairing_codes` (`code_hash`, `kiosk_device_id`, `expires_at`, `used_at`, `created_by_member_id`).
    - Model Eloquent: `KioskDevice` (`protected $table = 'kiosk_devices';`) & `KioskPairingCode` (`protected $table = 'kiosk_pairing_codes';`).
    - OOP Service: `App\Services\Kiosk\KioskPairingService` (generate 6-digit pairing code ber-TTL 10 menit, tukar kode menjadi _scoped kiosk token_ ter-hash SHA-256, middleware autentikasi `EnsureValidKioskToken` yang membatasi akses hanya ke izin `kiosk.qr.display` & `kiosk.scan`).
    - Feature test: generate kode pairing, klaim kode valid, penolakan kode kedaluwarsa/terpakai, dan pembatasan akses token kiosk.

- [ ] **Langkah 10.2: Dynamic TOTP QR Generator & Validator**
    - OOP Service: `App\Services\Kiosk\KioskQrService`:
        - Menghasilkan payload QR TOTP berbasis `totp_secret` & jendela waktu (`rotation_seconds`, default 20 detik) beserta sisa detik hitung mundur.
        - Memvalidasi token QR yang dipindai oleh pegawai saat check-in/out (toleransi ±1 window untuk _clock drift_, menolak QR lama/screenshot, dan menandai `check_in_method = 'qr_kiosk'`).
    - Integrasi validasi QR Kiosk ke `AttendanceCheckInService` & endpoint `GET /kiosk/qr-token` (khusus perangkat kiosk terotorisasi).
    - Unit & feature test: rotasi token per window, validasi token aktif, penolakan token kedaluwarsa/palsu, dan pencatatan presensi metode `qr_kiosk`.

- [ ] **Langkah 10.3: UI Mode Kiosk Fullscreen & Panel Manajemen Kiosk Admin**
    - Routes baru 1-level: `routes/tenant/kiosk.php` (panel admin `permission:kiosk.manage` & layar anjungan `kiosk.token`).
    - Frontend React Admin (`resources/js/pages/tenant/kiosk/index.tsx`): daftar perangkat kiosk, buat perangkat baru & tampilkan 6-digit pairing code, atur interval rotasi QR (15–30 detik), status heartbeat, dan tombol cabut akses (_revoke_).
    - Frontend React Anjungan (`resources/js/pages/tenant/kiosk/display.tsx` & `pair.tsx`): form input 6-digit pairing code, layar fullscreen white-label instansi menampilkan QR dinamis + progress countdown rotasi + dukungan mode pemindaian bergantian.
    - Perbarui `TenantMenuSeeder` dengan menu `Mode Kiosk` di bawah grup `Pengaturan & RBAC` atau `Presensi`.

---

## 4. Strategi Pengujian & Verifikasi Fase 2

Setiap langkah wajib lulus verifikasi sebelum dicentang `[x]` dan dicatat ke `docs/CHANGELOG.md`:

1. `php artisan test` (lulus 100%, mencakup isolasi tenant, integritas lokasi, device binding, HMAC offline, dan TOTP kiosk).
2. `npm run build` & `npx tsc --noEmit` (0 errors).
3. `vendor/bin/phpstan analyse` & `vendor/bin/pint --test` (0 errors).
