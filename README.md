# MainGa?

MainGa? adalah aplikasi mobile Android untuk mengelola koleksi dan backlog video game pribadi sekaligus memantau pergerakan harga game incaran secara multi-toko. Aplikasi ini dirancang untuk mempermudah pemain menentukan game berikutnya yang akan dimainkan dari daftar backlog serta memperoleh penawaran harga terbaik sesuai target anggaran tanpa perlu memeriksa berbagai toko digital secara manual. 

> **UAS Pemrograman Aplikasi Bergerak**  
> Program Studi S1 Sistem Informasi, Universitas Negeri Surabaya  
> Penulis: Yosua Arthur P. S  

---

## Fitur Utama

- **Autentikasi Pengguna**: Registrasi, login, dan logout dengan token terenkripsi Laravel Sanctum.
- **Jelajah & Filter Game**: Pencarian katalog game RAWG dengan filter genre, platform, serta rating minimum. Katalog utama dirotasi otomatis setiap 4 hari dengan genre sorotan bergantian.
- **Detail Game**: Tampilan informasi komprehensif mencakup sinopsis, platform rilis, pengembang, rating, dan tangkapan layar.
- **Library Koleksi & Backlog**: Manajemen status bermain (*Wishlist*, *Sedang Dimainkan*, *Tamat*, *Backlog*, *Dropped*), rating pribadi, durasi main, dan catatan.
- **Wishlist & Target Harga**: Pemantauan game incaran dengan penetapan batas harga target (USD / estimasi IDR).
- **Pelacak Harga Multi-Toko**: Integrasi CheapShark untuk membandingkan harga terkini di berbagai toko digital (Steam, Epic Games, GOG, dll.) beserta riwayat harga.
- **Notifikasi In-App**: Peringatan otomatis saat harga game pada wishlist turun mencapai atau di bawah harga target.
- **Statistik Bermain**: Ringkasan total koleksi, jam bermain, grafik game tamat per bulan, dan proporsi genre favorit.
- **Acak Game (Random Picker)**: Pemilihan acak satu game dari status *Belum Dimainkan* untuk membantu memilih game berikutnya.
- **Rekomendasi Game**: Rekomendasi game serupa pada detail game dan rekomendasi personal di beranda berdasarkan bobot genre library.

---

## Arsitektur & Teknologi

Aplikasi menggunakan arsitektur *client-server* terisolasi. Aplikasi mobile Flutter tidak pernah mengakses API pihak ketiga secara langsung; seluruh pertukaran data dikelola melalui backend Laravel REST API sebagai perantara tunggal.

```text
[Flutter Mobile Client]
         │ (REST API / Sanctum Bearer Token)
         ▼
[Laravel 11 Backend API] ── Caching Layer (File & Database)
         │
         ├───► MySQL Database (Users, Library, Wishlist, Cache, Notifikasi)
         ├───► RAWG API (Metadata Katalog, Pencarian, & Detail Game)
         └───► CheapShark API (Pengecekan Harga Multi-Toko & Riwayat)
```

- **Mobile**: Flutter 3 (Dart), State Management `ChangeNotifier` / Provider, `flutter_secure_storage`, `fl_chart`, `http`.
- **Backend**: Laravel 11, PHP 8.2+, Laravel Sanctum, Guzzle HTTP Client.
- **Database & Cache**: MySQL 8.x, Cache 2-Layer (Response Cache & Database Table Cache).
- **Layanan Eksternal**: RAWG Video Games Database API, CheapShark Price API.

---

## Struktur Direktori

```text
MainGa/
├── backend/                  # REST API Laravel 11
│   ├── app/                  # Controller, Model, Artisan Command, Service eksternal
│   ├── config/               # Konfigurasi aplikasi dan layanan pihak ketiga
│   ├── database/             # File migrasi tabel, factory, dan seeder demo
│   ├── routes/               # Rute API (api.php) dan penjadwal cron (console.php)
│   └── tests/                # Pengujian otomatis Feature & Unit (PHPUnit)
├── mobile/                   # Aplikasi klien Flutter (Android)
│   ├── lib/                  # Logika aplikasi (core, constants, theme, features)
│   ├── test/                 # Pengujian unit, widget, dan tema visual
│   └── pubspec.yaml          # Konfigurasi dependensi dan aset aplikasi
```

---

## Panduan Menjalankan Proyek

### Prasyarat
- PHP >= 8.2 & Composer 2.x
- MySQL Server (misalnya melalui XAMPP)
- Flutter SDK >= 3.x & Android Studio / VS Code
- Koneksi internet dan API Key dari [RAWG API](https://rawg.io/apidocs)

### 1. Backend (Laravel API)
```bash
cd backend
composer install
cp .env.example .env
php artisan key:generate
```
Sesuaikan konfigurasi database dan kredensial RAWG pada berkas `backend/.env`:
```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=mainga_db
DB_USERNAME=root
DB_PASSWORD=
RAWG_API_KEY=masukkan_rawg_api_key_anda
```
Jalankan migrasi database, sinkronisasi data master, dan jalankan server lokal:
```bash
php artisan migrate
php artisan rawg:sync-master
php artisan serve
```
Backend berjalan secara default pada `http://127.0.0.1:8000`.

### 2. Mobile (Flutter)
Buka berkas `mobile/lib/core/constants/api_constants.dart` dan sesuaikan `baseUrl`:
- **Android Emulator**: `http://10.0.2.2:8000/api`
- **Perangkat Fisik (Wi-Fi sama)**: `http://<IP-Lokal-PC>:8000/api` (misal: `http://192.168.1.10:8000/api`)

Jalankan aplikasi:
```bash
cd mobile
flutter pub get
flutter run
```

### 3. Pengecekan Harga & Penjadwal (Scheduler)
- **Pengecekan Harga**: `php artisan prices:check` (seluruh wishlist aktif) atau `php artisan prices:check --game={id}` (manual 1 game).
- **Rotasi Katalog**: `php artisan catalog:rotate` (menyiapkan rotasi katalog periode berjalan) atau `php artisan catalog:rotate --force` (bangun ulang paksa).
- **Menjalankan Scheduler**: `php artisan schedule:work` (pengecekan harga setiap 6 jam dan rotasi katalog harian pukul 02:30).
- **Data Demo & Simulasi**:
  - Seeder riwayat harga untuk grafik: `php artisan db:seed --class=PriceHistoryDemoSeeder`
  - Simulasi penurunan harga instan untuk menguji notifikasi: `php artisan prices:simulate {game_id} {harga_usd}`

---

## Dokumentasi API

Seluruh endpoint terproteksi memerlukan header `Authorization: Bearer <token>`.

| Metode | Endpoint | Fungsi | Autentikasi |
|---|---|---|---|
| `POST` | `/api/register` | Mendaftarkan akun pengguna baru | Publik |
| `POST` | `/api/login` | Masuk dan memperoleh token Sanctum | Publik |
| `POST` | `/api/logout` | Mencabut token sesi aktif | Sanctum |
| `GET` | `/api/me` | Mengambil data profil pengguna aktif (alias: `/api/user`) | Sanctum |
| `GET` | `/api/games` | Mencari katalog game dengan filter genre, platform, rating | Sanctum |
| `GET` | `/api/games/{id}` | Mengambil detail lengkap informasi game | Sanctum |
| `GET` | `/api/games/{id}/similar` | Mengambil daftar rekomendasi game serupa | Sanctum |
| `GET` | `/api/games/{id}/prices` | Mengambil harga terkini multi-toko dan riwayat harga | Sanctum |
| `GET` | `/api/genres` | Mengambil master daftar genre untuk filter | Sanctum |
| `GET` | `/api/platforms` | Mengambil master daftar platform untuk filter | Sanctum |
| `GET` | `/api/recommendations` | Mengambil rekomendasi game berdasarkan genre di library | Sanctum |
| `GET` | `/api/library` | Mengambil daftar koleksi dan backlog game pengguna | Sanctum |
| `POST` | `/api/library` | Menambahkan game baru ke dalam library | Sanctum |
| `GET` | `/api/library/random` | Memilih 1 game acak dari status Belum Dimainkan | Sanctum |
| `GET` | `/api/library/{id}` | Mengambil detail satu entri game di library | Sanctum |
| `PUT` | `/api/library/{id}` | Memperbarui status bermain, durasi, rating, atau catatan | Sanctum |
| `DELETE` | `/api/library/{id}` | Menghapus entri game dari library | Sanctum |
| `GET` | `/api/wishlist` | Mengambil daftar game yang sedang dipantau harganya | Sanctum |
| `POST` | `/api/wishlist` | Menambahkan game ke wishlist beserta harga target | Sanctum |
| `GET` | `/api/wishlist/{id}` | Mengambil detail satu item wishlist | Sanctum |
| `PUT` | `/api/wishlist/{id}` | Memperbarui target harga atau status keaktifan alert | Sanctum |
| `DELETE` | `/api/wishlist/{id}` | Menghapus game dari wishlist | Sanctum |
| `GET` | `/api/notifications` | Mengambil daftar notifikasi penurunan harga | Sanctum |
| `GET` | `/api/notifications/unread-count` | Mengambil jumlah notifikasi yang belum dibaca | Sanctum |
| `PUT` | `/api/notifications/{id}/read` | Menandai satu notifikasi telah dibaca | Sanctum |
| `PUT` | `/api/notifications/read-all` | Menandai seluruh notifikasi telah dibaca | Sanctum |
| `GET` | `/api/stats` | Mengambil statistik bermain dan agregasi grafik | Sanctum |

### Format Standar Respons JSON
```json
{
  "success": true,
  "message": "Pesan status deskriptif",
  "data": {}
}
```
Untuk respons dengan paginasi, data dilengkapi objek `meta` atau `links`. Bila terjadi kesalahan validasi atau sistem, respons mengembalikan `success: false` disertai rincian pada atribut `message` atau `errors`.

---

## Keputusan Teknis Penting

1. **Cache 2-Lapis RAWG**: Menggunakan respons cache Laravel selama 1 jam (Layer A) dan cache tabel database dengan kedaluwarsa 7 hari (Layer B) untuk menghemat kuota RAWG API dan menjaga waktu respons di bawah 3 detik.
2. **Penetapan Mata Uang**: Data harga disimpan dan diolah dalam satuan USD mengikuti CheapShark API, sedangkan konversi Rupiah dihitung pada sisi client menggunakan estimasi kurs tetap (Rp16.000/USD) untuk kemudahan estimasi pengguna lokal.
3. **Optimasi Scheduler 6 Jam**: Scheduler `prices:check` dijalankan setiap 6 jam dan hanya memproses ID game unik yang memiliki pemantauan aktif (`aktif = true`) pada tabel wishlist untuk menghemat panggilan API.
4. **Pencegahan Notifikasi Duplikat**: Notifikasi penurunan harga baru hanya dibuat jika harga penawaran terkini lebih rendah dari harga notifikasi sebelumnya atau belum ada notifikasi serupa yang belum dibaca.
5. **Otomatisasi Tanggal Tamat**: Backend secara otomatis mengisi field `tanggal_tamat` dengan tanggal hari ini saat status entri diubah menjadi 'Tamat', dan mengosongkannya kembali jika status dialihkan ke status lain.
6. **Pembobotan Genre Rekomendasi**: Skor rekomendasi game dihitung dari agregasi genre di library pengguna dengan bobot tambahan jika game berstatus 'Tamat' atau 'Sedang Dimainkan' (+1) serta memiliki rating pribadi >= 8 (+1).
7. **Mekanisme Fallback API**: Apabila RAWG atau CheapShark mengalami kegagalan koneksi atau timeout, backend memanfaatkan data lokal yang tersimpan di database agar aplikasi tetap dapat digunakan tanpa galat fatal.
8. **Rotasi Katalog 4 Hari**: Katalog pada layar Jelajah (tanpa pencarian/filter) dilayani dari cache database dan diacak secara deterministik memakai seed periode 4 hari, sehingga urutan stabil selama periode berjalan (pagination konsisten) tetapi berganti pada periode berikutnya. Tiap periode memilih 2 genre sorotan dan menyegarkan pool dari RAWG hanya sekali (±8 request per 4 hari) agar kuota tetap hemat. Metadata rotasi (`bucket`, `highlight_genres`, `rotate_at`) tersedia pada `data.rotation`.

---

## Pengujian Otomatis

Pengujian dijalankan secara otomatis mencakup unit test, feature test HTTP, validasi state, dan widget test:

| Modul | Perintah Pengujian | Hasil Pengujian Terkini |
|---|---|---|
| **Backend (Laravel)** | `php artisan test` | 96 passed, 688 assertions (0 failed) |
| **Mobile (Flutter)** | `flutter test` | 48 passed (0 failed) |

---

## Atribusi & Batasan Layanan

- **Sumber Data Katalog**: Data dan metadata video game bersumber dari [RAWG Video Games Database](https://rawg.io) ("Data by RAWG"). Tautan atribusi interaktif disematkan pada halaman katalog dan detail game aplikasi mobile.
- **Sumber Data Harga**: Pengecekan harga dan diskon toko digital bersumber dari [CheapShark API](https://www.cheapshark.com/).
- **Batasan Arsitektur**: Proyek ini dibangun secara mandiri tanpa menggunakan Firebase, Supabase, atau layanan Backend-as-a-Service (BaaS) pihak ketiga lainnya; seluruh autentikasi, logika bisnis, dan basis data dikelola langsung oleh Laravel dan MySQL.
- **Keamanan Kredensial**: `RAWG_API_KEY` disimpan secara eksklusif pada variabel lingkungan `.env` di backend dan tidak pernah terekspos ke kode aplikasi client maupun log sistem.
