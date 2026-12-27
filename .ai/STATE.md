# STATE - Kampung Paru / Sukawarga
Updated: 2026-12-27 by claude-opus-5-6 (Claude Code)

## What this is
Portal informasi, administrasi, dan penagihan iuran warga berbasis Laravel 12,
Blade, dan CSS biasa. DUA instalasi dari repo yang sama di akun cPanel
`jabnet@103.194.47.165`, keduanya mengikuti branch `production`:
- Produksi `https://desa.jabnet.id` (`~/repositories/desa-manage`), data warga nyata.
- Demo `https://demo-sukawarga.jabnet.id` (`~/repositories/demo-sukawarga`), data
  fiktif, `DEMO_MODE=true` (WA mati, pita "Situs demo"). Rincian: DEPLOY.md.
Repo GitHub `kanggalon710/sukawarga10` bersifat publik.

## Run and verify
```bash
composer install
cp .env.example .env && php artisan key:generate
ADMIN_USERNAME=namaanda composer setup   # seeder WAJIB ADMIN_USERNAME
composer test                            # 562 lulus (dengan .env)
php artisan serve
```
Demo lokal: `DEMO_MODE=true DEMO_HOST=demo.localhost APP_URL=http://demo.localhost`
lalu `db:seed --class=DemoSeeder` pada DB kosong; buka `http://demo.localhost:8000`.

## Works
- Produksi `desa.jabnet.id` dan `demo-sukawarga.jabnet.id` ter-deploy di `29b8c10` (2026-12-27), Laravel 12.78.
- PIN selalu di-hash, nomor surat unik per organisasi (index database), Broadcast dan Test Koneksi WA hanya
  dari pengirim terdaftar (`services.mpwa.senders`), log audit tanpa username yang diketik.
- Phase 1 P0 keamanan (lihat PROGRESS 2026-09-30) aktif di produksi.
- Merek per tenant dari Pengaturan > Tampilan (`MerekAplikasi`): logo, ikon/favicon,
  warna utama (hex + kontras 4,5:1), manifest per tenant. Tanpa setting = tampilan lama.
- Iuran: halaman bayar kini memakai `keluargas.id` numerik (dulu 404 setiap kali;
  produksi belum pernah mencatat iuran). Dashboard & Laporan ikut membaca id numerik.
- Browser: produksi 360/768/1280 bersih; demo live 50/50 cek; lokal 93/93 + bayar lewat UI.

## In progress
Tidak ada pekerjaan setengah jadi. Berikutnya: Phase 2 dari
`.ai/AUDIT-REMEDIATION-AND-NEW-APP-PLAN.md` (CI, APP_KEY tes, upgrade Laravel >= 12.69
+ Flysystem, Larastan, rapikan baseline Pint).

## Blocked, needs a human
- Aset merek demo asli (logo, ikon, warna, nama): unggah via Pengaturan > Tampilan demo.
- Kunci MPWA produksi belum ada (WA produksi tidak terkirim sampai diisi).
- Rotasi PIN akun lama di repo publik (`admin`, `jabnet`, akun `auth.js` lama).
- Keputusan pembersihan riwayat git publik; kebijakan SEO halaman publik desa.

## Traps
- `ResolveTenant` membatasi host platform/desa ke beberapa jalur (`app/Http/Middleware/ResolveTenant.php`);
  rute publik baru yang dirujuk semua halaman wajib ditambahkan di sana.
- `iuran_*.keluarga_id` & `transaksis.refKeluargaId` = `keluargas.id` NUMERIK, bukan `kk_...`
  (lihat `ScopedKeOrganisasiViaKeluarga`). `anggotas.keluarga_id` justru ID bisnis.
- Rahasia MPWA hanya lewat `AppSetting::simpanRahasia()/rahasia()`; `simpan()` menolaknya.
- `DemoSeeder` menghapus SEMUA domain di DB-nya; pengamannya APP_URL==DEMO_HOST + DB kosong.
- Tes yang memakai `Http::fake` dua kali: stub pertama menang; pakai closure bersaklar.
- `.env.example` kini `SESSION_SECURE_COOKIE=true`: dev lokal lewat http:// wajib menimpanya ke false.
- DUA repo GitHub: `origin` di sini = `JABNET-ID/sukawarga-stai-demo` (dipakai `sukawarga-demo.staisgarut.ac.id`,
  masih di `2d7aced`); server desa/demo menarik `kanggalon710/sukawarga10` branch `production`. Push ke keduanya.
- Deploy lewat SSH, bukan tombol Pembaruan: bila `migrate` gagal di sana, klik berikutnya bilang "sudah terbaru".

## Recently touched
claude-opus-5-6 (Claude Code), 2026-12-27: lihat PROGRESS 2026-12-27. Cadangan database sebelum deploy:
`~/backups/desa/` di server. Berkas `stai-garut-r-7095b88a.webp` milik pengguna, tidak disentuh.

## Security audit 2026-12-04
Live super admin rows were reset to the owner's password (hashed, verified with Hash::check); old hashes are backed up owner-only under ~/backups/security-audit-2026-12/ on the server account.
Full findings and the credential rotation list: SECURITY-AUDIT-2026-12.md (in the Website workspace folder, outside any repo)
