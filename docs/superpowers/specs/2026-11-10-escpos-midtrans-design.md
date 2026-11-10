# Desain: Implementasi Acara 35-38 (ESC/POS + Midtrans) di pos-kelontong

**Tanggal:** 2026-11-10
**Status:** Menunggu persetujuan
**Konteks:** Tugas workshop BKPM Minggu 11, dari materi `BKPM_MINGGU_11_WPW.pdf` (Acara 35-38).

---

## 1. Intent & Why

pos-kelontong adalah aplikasi POS (Point of Sale) berbasis Laravel 12 untuk toko kelontong. Tugas workshop meminta empat materi diimplementasikan di aplikasi ini:

| Acara | Materi | Sasaran |
|-------|--------|---------|
| 35 | Laravel Print - dasar | Library Mike42 ESC/POS, controller, route, testing, custom formatting |
| 36 | Laravel Print - studi kasus | Cetak struk **otomatis** setelah transaksi, dari backend, format lengkap |
| 37 | Payment Gateway Midtrans - konfigurasi | SDK, `.env`, `config/midtrans.php`, inisialisasi `Config` |
| 38 | Payment Gateway Midtrans - studi kasus | Checkout + Snap, callback/webhook, update status, validasi signature |

Alasan memilih pos-kelontong (bukan proyek baru): basisnya sudah pas, ada `Order`/`OrderItem`, transaksi kasir dengan diskon/pajak, dan event `OrderPlaced`. Memakai proyek baru berarti membangun ulang semua itu.

**Prinsip utama:** semua pencetakan dan pembayaran terjadi di **backend PHP**, bukan lewat browser. Ini eksplisit di requirement Acara 36 ("Sistem tidak boleh mencetak melalui browser (harus dari backend PHP)").

---

## 2. Goals / Non-Goals / Anti-Goals

### Goals
- G1. Empat acara terimplementasi dan bisa didemokan end-to-end.
- G2. Kode mengikuti pola materi BKPM sedekat mungkin (nama kelas, method, route, dan file config sama dengan contoh PDF) agar mudah dicocokkan saat penilaian.
- G3. Alur kasir yang sudah ada **tidak rusak**; fitur baru menempel pada fondasi yang ada, bukan menggantikannya.
- G4. Semua logika baru punya test otomatis.
- G5. Tidak butuh printer thermal fisik untuk demo maupun penilaian.

### Non-Goals
- N1. **Laporan PDF** (Cover, Pendahuluan, Hasil Praktik, Kesimpulan, Daftar Pustaka). Diputuskan pengguna: dikerjakan sendiri, di luar scope. Code hanya menyiapkan bahan (struktur repo, bukti output).
- N2. Integrasi ke printer thermal sungguhan via USB/LAN. Di luar environment. Kode disediakan sebagai opsi lewat config, tapi jalur default adalah simulasi file.
- N3. Multi-outlet, kasir shift, retur, dan refund uang. Tidak ada di materi acara 35-38.
- N4. Reports/analytics lanjutan untuk admin. Di luar materi.

### Anti-Goals (apa yang dianggap gagal)
- A1. Mengganti tabel `orders` yang sudah ada atau menimpa perilakunya.
- A2. Mencetak lewat `window.print()` lalu menyatakan itu "fitur cetak".
- A3. Kode Midtrans yang hanya jalan kalau `env('MIDTRANS_SERVER_KEY')` terisi. Harus punya jalur fallback dan pesan error yang jelas.
- A4. Menyisakan `php artisan test` yang menghapus data development.
- A5. Membiarkan `php artisan test` merah karena masalah yang sudah ada sebelumnya.

---

## 3. Constraints

**Lingkungan (sudah diverifikasi):**
- PHP 8.5.10, Composer 2.10.2, Node 24, MySQL `db_pos_toko` (bukan SQLite, `phpunit.xml` sengaja tidak meng-override `DB_CONNECTION`).
- `mike42/escpos-php` **v5.0 sudah terpasang** di `composer.json` (butuh PHP 8.2+, ext-json, ext-intl, semuanya tersedia).
- Printer terpasang: hanya `Microsoft Print to PDF`, XPS, Fax. **Tidak ada printer thermal.**
- `midtrans/midtrans-php` **belum terpasang** (versi terbaru 2.6.2, butuh ext-curl/json/openssl, tersedia).

**Batasan connector (hasil uji langsung, bukan asumsi):**
- `WindowsPrintConnector("Microsoft Print to PDF")` **GAGAL**. Library mengirim data via `\\hostname\printer` dan printer harus di-*share*. Pesan error: `Failed to copy file to printer`.
- `WindowsPrintConnector("POS-58")` seperti contoh PDF pasti gagal, printer tersebut tidak ada.
- `FilePrintConnector` **BERHASIL**, menghasilkan byte ESC/POS asli (105 byte, mengandung `\ESC@`, `\ESCa`, `\ESCE`, `\ESCVA`).
- Midtrans: **belum punya akun Sandbox**, jadi demo payment tidak bisa memanggil API sungguhan.

**Batasan materi BKPM:**
- Package Midtrans di PDF disebut `midtrans/midtrans-php`. Itu nama yang benar di Packagist.
- Nama file laporan: `ACARA-X_GOL_NIM_NAMA.pdf` (di luar scope, lihat N1).

**Temuan dari pengujian empiris (bukan asumsi, sudah dijalankan):**
- `OrderPlaced` implements `ShouldBroadcast`. Di `Dispatcher::invokeListeners()` (vendor `Illuminate/Events/Dispatcher.php:310-339`), broadcast dipanggil **sebelum** listener. Tapi `broadcastEvent()` hanya mendaftarkan job `BroadcastEvent` ke queue, tidak menyiarkan langsung. Job itu mewarisi `afterCommit = true` dari event, jadi baru dieksekusi setelah commit.
- Konsekuensi: **broadcast tidak pernah menelan listener.** Diuji langsung dengan `BROADCAST_CONNECTION=reverb` (Reverb server mati di 127.0.0.1:8080) dan `QUEUE_CONNECTION=sync`: listener tetap dijalankan, `dispatch()` tidak melempar exception, baik di dalam maupun di luar transaksi. Job broadcast masuk tabel `jobs`, bukan dieksekusi inline. Jadi kegagalan Reverb tidak menggagalkan listener cetak, dan tidak menggagalkan transaksi.
- `Midtrans\Notification` (constructor `file_get_contents("php://input")` lalu `Transaction::status()`) **tidak bisa dipakai** untuk webhook, karena butuh body JSON mentah dan melakukan panggilan jaringan. Verifikasi signature dilakukan manual atas `$request->all()`.
- `Snap::createTransaction()` **menimpa `gross_amount`** dengan `sum(quantity x price)` dari `item_details` bila `item_details` ada. Karena total POS = subtotal - diskon + pajak + biaya lain, mengirim `item_details` asli membuat pelanggan **terbayar subtotal sebelum diskon**. Solusi ada di 5.3.
- `Midtrans\Config` v2.6.2 hanya punya `$serverKey`, `$clientKey`, `$isProduction`, `$is3ds`, `$isSanitized`, `$appendNotifUrl`, `$overrideNotifUrl`, `$paymentIdempotencyKey`, `$curlOptions`. **Tidak ada `$snapRedirect`.** Tapi ada `$overrideNotifUrl`, yang justru menyelesaikan masalah "webhook harus URL publik": Midtrans diberi tahu URL notifikasi per-transaksi.
- `midtrans-php` memakai `curl_init` mentah di `ApiRequestor::remoteCall()`, bukan HTTP client Laravel. `Http::fake()` **tidak bisa** menyayat SDK, jadi perlu seam (lihat 5.3).
- `VerifyCsrfToken::handle()` melompat saat `runningUnitTests()`, jadi **test fitur tidak bisa membuktikan** pengecualian CSRF bekerja. Butuh cara verifikasi lain.
- `config/app.php` `timezone` = `UTC`, sementara layar POS menampilkan waktu browser (WIB).

---

## 4. Approaches yang Dipertimbangkan

### A. Printer - tiga kandidat

| Opsi | Cara | Trade-off | Status |
|------|------|-----------|--------|
| A1. **FilePrintConnector** | Tulis byte ESC/POS ke file `.txt` di `storage/app/` | Terbukti jalan, nol setup, **diizinkan eksplisit oleh BKPM** ("Printer diakses menggunakan konektor USB atau FilePrintConnector, sesuai OS Anda"); tidak ada kertas keluar | **DIPILIH** (jawaban user) |
| A2. WindowsPrintConnector + printer virtual | Pasang printer "Generic / Text Only" bernama POS-58, aktifkan sharing | Paling literal ke PDF, tapi butuh hak admin plus sharing, driver PDF kemungkinan menolak data mentah, berisiko gagal di tengah | Ditolak |
| A3. Hybrid dari `.env` | File default, bisa pindah ke printer Windows asli | Siap untuk printer nyata nanti, tapi ~10 baris ekstra di kode ajar | Ditolak (user pilih A1) |

**Catatan teknis A1:** `FilePrintConnector` membuka file dengan mode `wb+` (truncate), dan isinya adalah byte ESC/POS mentah, bukan teks yang bisa langsung dibaca. Konsekuensi untuk demo: file output adalah bukti bahwa alur cetak berjalan, dan isinya bisa di-decode bila perlu.

**Alasan A1 tetap dipilih walau tidak ada kertas:** (a) diizinkan BKPM, (b) printer thermal tidak tersedia di environment penilaian, (c) A2 punya risiko setup yang bisa menggagalkan seluruh submission, (d) kode tetap memakai API Mike42 yang sama persis dengan PDF, yang diganti hanya *tujuan* output, bukan mekanismenya.

### B. Modus cetak - tiga kandidat

| Opsi | Cara | Trade-off |
|------|------|-----------|
| B1. **Service `ReceiptService` + trigger dari event** | Formatter ESC/POS dipisah ke service; pemicu cetak via listener `OrderPlaced` | Tanggung jawab tunggal, bisa dites terpisah, "otomatis" sesuai requirement |
| B2. Cetak langsung di dalam `KasirController::store()` | Sisipkan pemanggilan print di controller | Paling cepat ditulis, tapi controller jadi gemuk, sulit dites, tidak event-driven |
| B3. Frontend memanggil endpoint cetak setelah response transaksi | JS memanggil `/cetak` setelah `store` sukses | Mudah, tapi bukan "otomatis dari backend", masih bergantung browser, melanggar A2 |

**DIPILIH: B1.** Listener pada `OrderPlaced` otomatis terpicu hanya untuk transaksi berstatus `completed`, persis requirement "cetak otomatis setelah transaksi selesai". Decoupling ini yang membuat test-nya mudah ditulis.

**Tambahan dari verifikasi empiris:** `KasirController::store()` sudah memanggil `event(new OrderPlaced($order, $user))` **di luar** blok `DB::transaction`, pada baris setelah transaksi selesai. Jadi data struk yang dibaca listener sudah committed. **Tidak ada perubahan yang diperlukan di `KasirController::store()`** untuk Acara 36.

Risiko yang sempat dikhawatirkan (broadcast yang gagal menelan listener) **tidak terjadi**, sudah dibuktikan dengan eksekusi langsung. Listener tetap jalan meski Reverb mati. Test pun tidak perlu mem-fake event: listener akan berjalan sungguhan saat event dispatch, dengan `BROADCAST_CONNECTION` di-set `null` di `phpunit.xml` agar job broadcast tidak masuk tabel `jobs` sama sekali.

### C. Integrasi Midtrans - tiga kandidat

| Opsi | Cara | Trade-off |
|------|------|-----------|
| C1. **Midtrans sebagai kanal pembayaran order POS** | Order POS dibuat, lalu `POST /checkout` untuk order itu, Snap popup, notification, `payment_status` diupdate | Semua butir rubric terpenuhi (config, controller, route, Snap, notification, update status); tidak ada tabel duplikat; butuh mapping status |
| C2. Modul "produk digital" terpisah persis studi kasus PDF | Tabel `digital_products` plus checkout sendiri, harga tetap | Paling literal, tapi terpisah total dari POS, jadi fitur mati tidak nyambung ke apa pun yang sudah ada |
| C3. Demo minimal seperti contoh PDF | `MidtransController` dengan harga hardcoded Rp50.000 | Paling cepat, tapi tidak menyentuh alur POS, tidak ada nilai demonstrasi |

**DIPILIH: C1**, dengan **struktur kode tetap mengikuti PDF persis**: `config/midtrans.php`, `MidtransController` dengan method `checkout()` dan `notification()`, route `POST /checkout` dan `POST /midtrans/notification`, frontend `snap.js` plus `window.snap.pay()`, dan update status di tabel `orders`. Ini menjawab permintaan "pokoknya seperti PDF" sekaligus menjaga aplikasi tetap satu kesatuan.

**Keputusan turunan dari C1 (penting):**
- `order_number` (format `TRX-YYYYMMDD-000001`, unik, maksimal 50 char) dipakai langsung sebagai `order_id` milik Midtrans. Tidak menambah kolom baru untuk itu.
- Kolom baru **dua**: `orders.payment_status` dengan nilai `unpaid`, `pending`, `settlement`, `deny`, `expire`, `cancel`; dan `orders.snap_token` (text, nullable) untuk menyimpan token Snap agar kasir bisa membuka ulang popup pembayaran.
- `orders.status` **tidak** dipakai untuk status Midtrans; ia tetap `held`/`completed` untuk siklus hidup order POS. Dua konsep dipisah agar logika kasir tidak terganggu.
- **Guard `checkout()`** memeriksa dua hal sekaligus: `payment_method` harus `QRIS` (atau `E-Wallet`), dan `payment_status` harus `unpaid`. Tanpa guard `payment_method`, order tunai yang sudah dibayar bisa dikirim ke Midtrans. Kolom `payment_status` default `unpaid` untuk semua order, jadi order tunai juga perlu dicek lewat `payment_method`.
- **`payment_amount` untuk order QRIS.** Aturan existing di `KasirController::store()` mewajibkan `payment_amount >= total` dan `required_if:status,completed`. Untuk QRIS, pelanggan membayar tepat total tanpa kembalian, jadi nilainya harus sama dengan total.Keputusan: validasi `payment_amount` dilonggarkan untuk `QRIS` (tidak wajib diisi kasir, di-set server ke `total`), dan `change_amount` untuk QRIS selalu 0. Aturan untuk `Tunai` tetap seperti sekarang. Ini menyentuh `KasirController::store()` dan harus diuji.
- **Simplifikasi yang disengaja:** stok decremented dan order ditandai `completed` saat penjualan dicatat (offline-first), sedangkan `payment_status` melacak penyelesaian Midtrans secara terpisah. Konsekuensinya, order `settlement` bisa ditagih, order `deny`/`expire`/`cancel` tercatat untuk rekonsiliasi admin. Alasan: memindahkan decrement stok ke settlement menggandakan jalur logika stok dan berisiko bug. Ini **disengaja**, bukan kelalaian, dan dicatat di sini agar mudah direvisi bila dosen meminta sebaliknya.
- **Kapan struk QRIS dicetak.** Untuk order QRIS, struk **tidak** dicetak saat order dibuat, melainkan saat webhook melaporkan `settlement`. Alasannya: struk menandakan transaksi selesai; mencetak sebelum pembayaran terkonfirmasi menrally struk untuk transaksi yang bisa gagal. Order tunai tetap langsung dicetak. Ini berarti listener cetak punya dua pemicu: event `OrderPlaced` (hanya untuk non-QRIS) dan handler webhook (hanya untuk QRIS saat settlement).

### D. Laporan PDF
Ditolak oleh pengguna (N1). Tidak ada kode yang dibuat untuk ini.

---

## 5. Desain

### 5.1 Layering

```
app/Services/Receipt/ReceiptService.php      format & tulis struk ESC/POS (inti Acara 35-36)
app/Services/Receipt/ReceiptFormatter.php    susun baris teks struk dari Order (murni, tanpa I/O)
app/Services/Midtrans/MidtransClient.php    seam tipis atas SDK (bisa di-fake saat test)
app/Listeners/PrintOrderReceipt.php          listener OrderPlaced ke ReceiptService (otomatis)
app/Http/Controllers/ReceiptController.php   route demo /print-receipt (Acara 35) + cetak per-order
app/Http/Controllers/MidtransController.php  checkout() + notification() (Acara 37-38)
config/receipt.php                           nama toko, alamat, target printer, mode output
config/midtrans.php                          serverKey/clientKey/isProduction/isSanitized/is3ds
```

**Kenapa perlu `MidtransClient`.** SDK `midtrans-php` memanggil jaringan lewat `curl_init` mentah, sehingga `Http::fake()` tidak bisa menyayatnya. Tanpa seam, test `checkout()` akan menembak API sungguhan (atau tidak bisa diuji sama sekali). `MidtransClient` adalah pembungkus tipis dengan metode seperti `createSnapToken(array $params): string`, di-backend SDK sungguhan, dan di-backend fake saat test. Controller hanya mengenal interface-nya.

**`config/midtrans.php` dan `MIDTRANS_SNAP_REDIRECT`.** PDF menyebut `MIDTRANS_SNAP_REDIRECT=true` di `.env`, tetapi `Midtrans\Config` v2.6.2 **tidak punya** properti `$snapRedirect`. Supaya tidak mengarang knob yang tidak ada, variabel itu tetap dicantumkan di `.env` (agar `.env` tetap sama dengan materi) tetapi **tidak** dipetakan ke SDK. Yang dipakai adalah `$overrideNotifUrl` untukmwkan URL notifikasi per-transaksi, dan `getSnapToken()` untuk popup (bukan `getSnapUrl()` yang mengarahkan browser).

### 5.2 Alur cetak (Acara 35 ke 36)

**Acara 35 - route demo.**
`GET /print-receipt` (publik, sesuai contoh PDF) memanggil `ReceiptService::printSample()`, menulis struk contoh hardcoded ("TOKO CONTOH / Barang A 2 x 5.000") ke `storage/app/receipt.txt`, lalu mengembalikan JSON `{"message": "Struk berhasil dicetak"}`. Ini persis alur contoh PDF, dengan `WindowsPrintConnector` diganti `FilePrintConnector`.

**Acara 36 - otomatis setelah transaksi.**
`POST /kasir/transaksi` menyimpan order, memicu `event(new OrderPlaced(...))` (hanya saat `completed`), listener `PrintOrderReceipt` memanggil `ReceiptService::print($order)`, lalu menulis `storage/app/receipts/{order_number}.txt` berisi struk nyata.

Format struk (requirement minimum Acara 36, semuanya ada di model `Order`):

```
        TOKO RETAIL MAKMUR          <- dari config/receipt.php
      Jl. Contoh No. 123 Jember
--------------------------------
TRX-20261110-000001
10/11/2026 14:32:05  Kasir: Kasir 1
--------------------------------
Air Mineral            2 x 5.000
  2 x Rp 5.000                  10.000
Roti Tawar             1 x 12.000
--------------------------------
Subtotal                         22.000
Diskon 10%                       - 2.200
Pajak / PPN                        300
Total                            20.100
Bayar (Tunai)                    25.000
KEMBALIAN                         4.900
--------------------------------
      Terima kasih telah berbelanja.
```

Aturan teknis yang diterapkan:
- **Panjang baris 32 karakter** (lebar kertas thermal 58mm, font A).
- **ASCII-safe**: thermal printer hanya mendukung CP437/CP850. Karakter `×` (U+00D7) dan `·` (U+00B7) berisiko jadi karakter pengganti pada `Printer::text()`. Di struk ESC/POS dipakai `x` dan `-`; tampilan HTML di `receipt.blade.php` boleh tetap memakai simbol aslinya.
- Pemotongan kertas lewat `$printer->cut()` di akhir struk.
- Formatting lewat `setJustification(Printer::JUSTIFY_CENTER)` untuk header, `JUSTIFY_LEFT` untuk isi, `setEmphasis(true)` untuk nama toko dan total, sesuai materi "Custom Formatting" (bold, align).

**Kegagalan cetak tidak menggagalkan transaksi.** Pembungkus `try/catch` di listener: error dicatat ke log, order tetap `completed`. Membatalkan penjualan karena printer mati adalah keputusan bisnis yang salah untuk POS.

### 5.3 Alur Midtrans (Acara 37 ke 38)

**Acara 37 - konfigurasi.**
- `composer require midtrans/midtrans-php`.
- `.env`: `MIDTRANS_SERVER_KEY`, `MIDTRANS_CLIENT_KEY`, `MIDTRANS_IS_PRODUCTION=false`, `MIDTRANS_SNAP_REDIRECT=true`, `MIDTRANS_SANITIZE=true`, `MIDTRANS_3DS=true`. Nama variabel sama persis dengan PDF.
- `config/midtrans.php` memuat kelima nilai itu.
- Inisialisasi `Config::$serverKey`, `$isProduction`, `$isSanitized`, `$is3ds` di `AppServiceProvider::boot()`, dipakai di mana saja, bukan hanya di controller seperti contoh PDF.

**Acara 38 - checkout dan callback.**

```
Kasir pilih metode QRIS di POS
  -> order dibuat (payment_method = QRIS, payment_status = unpaid, payment_amount = total)
  -> JS POST /checkout { order_id }
      -> validasi: order milik kasir, payment_method QRIS, payment_status unpaid
      -> Snap::getSnapToken([...]) menghasilkan snap_token
      -> simpan snap_token ke order, payment_status = pending
      -> JSON { snap_token, order_id }
  -> JS window.snap.pay(token, { onSuccess, onPending, onError })
  -> Midtrans mengirim POST /midtrans/notification
      -> verifikasi signature (sha512: order_id + status_code + gross_amount + serverKey)
      -> map transaction_status ke payment_status
      -> settlement berarti payment_status = settlement lalu struk dicetak
      -> deny/expire/cancel berarti payment_status accordingly, struk tidak dicetak
```

Semua nama route, nama method controller, dan nama variabel mengikuti PDF.

**Masalah `gross_amount` dan cara menyelesaikannya.**
`Snap::createTransaction()` menimpa `gross_amount` dengan `sum(quantity x price)` dari `item_details` bila `item_details` dikirim. Total POS = `subtotal - diskon + pajak + biaya lain`, sedangkan `item_details` asli hanya berisi harga produk. Mengirim `item_details` asli akan membuat pelanggan **terbayar subtotal sebelum diskon**, dan `gross_amount` tidak akan sama dengan `orders.total`.

**Keputusan: jangan kirim `item_details`.** Kirim hanya `transaction_details.gross_amount` = `orders.total` plus `customer_details`. Popup Snap akan menampilkan satu baris pembayaran dengan nominal akhir yang benar, dan `gross_amount` selalu cocok dengan `orders.total` sehingga webhook bisa mencocokkannya. Ini pilihan yang benar untuk POS: nominal yang ditagih harus sama dengan nominal di struk.

**Error `order_id` duplikat.** Midtrans menolak `order_id` yang sama secara permanen. Karena `snap_token` disimpan di order, kasir bisa membuka ulang popup tanpa membuat transaksi Midtrans baru. Pemetaan error dibedakan:
- server key kosong atau ditolak -> HTTP 503 dengan pesan "Midtrans belum dikonfigurasi, isi MIDTRANS_SERVER_KEY di .env"
- `order_id` duplikat -> HTTP 409 dengan pesan "Order ini sudah pernah dibuat di Midtrans"
- error jaringan lain -> HTTP 502 dengan pesan generik plus detail di log

**Route webhook harus bebas CSRF.** Midtrans tidak mengirim token CSRF, jadi tanpa pengecualian akan kena error 419. Dikonfigurasi di `bootstrap/app.php` lewat `validateCsrfTokens(except: [...])`, dan route tidak boleh berada di balik middleware `auth`.

**Cara memverifikasi pengecualian CSRF.** `VerifyCsrfToken::handle()` melompat saat `runningUnitTests()`, jadi test fitur biasa **tidak bisa** membuktikan pengecualian bekerja (akan tetap hijau walau pengecualian hilang). Verifikasi dilakukan dengan dua cara:
1. Test unit yang memeriksa daftar path yang dikecualikan pada instance middleware, bukan lewat request.
2. Langkah manual di panduan: jalankan `php artisan serve`, lalu `curl -X POST http://localhost:8000/midtrans/notification` tanpa token CSRF. Hasil yang diharapkan: bukan 419, melainkan JSON dari handler (misalnya "signature tidak valid" atau 503 kalau server key kosong).

**Route webhook tidak bisa dipanggil dari localhost.** Midtrans harus menjangkau URL publik. Dua jalur disediakan:
1. **Sungguhan:** pakai `Config::$overrideNotifUrl` sehingga setiap transaksi membawa URL notifikasi milik pengguna (misalnya ngrok). Ini memakai knob resmi SDK dan lebih bersih daripada hanya pengaturan dashboard.
2. **Simulasi lokal (bawaan):** artisan command `php artisan midtrans:notify-simulate {order}` yang menyusun payload settlement sintetis lalu memanggil handler `notification()`.

**Keamanan webhook saat server key kosong.** Webhook **menolak** (HTTP 503) bila `MIDTRANS_SERVER_KEY` kosong. Payload dari luar tidak pernah dipercaya tanpa verifikasi signature, karena endpoint-nya publik. Perintah simulasi, sebagai gantinya, menyuntikkan server key sintetis khusus selama proses command sehingga signature yang dihitung tetap valid dan jalur verifikasi yang sama tetap teruji. Jadi tidak ada jalur yang melewati verifikasi.

**Belum punya akun Sandbox.** Aplikasi harus tetap bisa dijalankan dan dites tanpa key. `MidtransController::checkout()` menangkap kegagalan `Snap::getSnapToken()` dan mengembalikan JSON dengan pesan yang mengarahkan ke langkah pendaftaran sandbox, bukan stack trace. Command `midtrans:notify-simulate` tetap berfungsi tanpa key karena tidak memanggil API.

### 5.4 Perbaikan prasyarat (bukan fitur baru)

Tiga masalah yang sudah ada sebelum pekerjaan ini dimulai, dan harus dibenahi agar implementasi bisa diverifikasi:

**P1. `php artisan test` menghapus database development.**
`phpunit.xml` meng-comment-out `DB_CONNECTION=sqlite` dan `DB_DATABASE=:memory:`, sehingga `RefreshDatabase` menjalankan `migrate:fresh` terhadap MySQL `db_pos_toko` dan menghapus seluruh data. Terverifikasi: sebelum `php artisan test`, tabel `orders` belum punya kolom `subtotal`, `discount_percent`, dan friends, serta migrasi `2026_11_10_000000` berstatus *Pending*. sesudahnya migrasi *Ran* dan semua tabel kosong (0 row di `users`, `products`, `orders`, `order_items`, `categories`, `posts`).
**Perbaikan:** aktifkan `DB_CONNECTION=sqlite` dan `DB_DATABASE=:memory:` di `phpunit.xml`. Isolasi penuh, dan data development tidak lagi bisa terhapus.

**P1b. `BROADCAST_CONNECTION` di `phpunit.xml`.**
`.env` memakai `BROADCAST_CONNECTION=reverb` dengan kredensial placeholder dan tanpa Reverb server yang jalan. Job broadcast masuk tabel `jobs` lalu gagal saat worker memprosesnya (terbukti: `BroadcastException: Pusher error: cURL error 7`). Ini tidak merusak listener cetak, tapi mencemari tabel `jobs` dan menambah noise.
**Perbaikan:** set `BROADCAST_CONNECTION=null` di `phpunit.xml`. Driver `null` sudah tersedia di `config/broadcasting.php`. Test listener cetak jadi deterministik tanpa job broadcast sama sekali.

**P2. `AuthenticationTest` gagal (1 dari 35 test).**
`Users can authenticate using the login screen` mengharapkan redirect ke `/dashboard`, padahal `AuthenticatedSessionController::store()` sudah mengarahkan berdasarkan role (`admin` ke `admin.dashboard`, selain itu ke `kasir.dashboard`). Ini failing test yang **sudah ada di HEAD** sebelum pekerjaan ini, bukan regresi baru.
**Perbaikan:** perbarui ekspektasi test agar sesuai perilaku role-based yang disengaja.

**P3. Data development kosong.**
Setelah P1 selesai, data dev perlu diisi ulang: `php artisan db:seed` (1 admin, 1 kasir, 50 produk, kategori, supplier). Kredensial hasil seed: `admin@minimarket.test` dan `kasir@minimarket.test`, password `password`.

**P4. `FilePrintConnector` tidak membuat direktori.**
`FilePrintConnector` membuka file dengan `fopen($filename, "wb+")` dan gagal kalau direktorinya belum ada. Folder `storage/app/receipts/` harus dibuat sebelum pencetakan per-order pertama.
**Perbaikan:** `ReceiptService` membuat folder bila belum ada (`File::ensureDirectoryExists()`).

### 5.5 Pembersihan

- `ReceiptController` meng-`use WindowsPrintConnector` tapi tidak memakainya. Hapus import.
- `ReceiptController::print()` saat ini memakai `FilePrintConnector` dan data hardcoded. Disatukan ke `ReceiptService` supaya logika format tidak terduplikasi.
- `storage/app/receipt.txt` yang sudah ada adalah artefak uji manual. `storage/app/*` sudah ter-ignore oleh git (hanya `private/` dan `public/` yang diikutkan), sehingga file struk **tidak** akan masuk repo.

### 5.6 Waktu pada struk

`config/app.php` memakai `timezone => 'UTC'`, sedangkan layar POS menampilkan waktu browser (WIB). Struk harus memakai waktu lokal toko, karena kasir membacanya saat melayani pelanggan.
**Keputusan:** `ReceiptFormatter` memformat waktu dengan zona `Asia/Jakarta` secara eksplisit, bukan mengandalkan timezone aplikasi. Ini tidak mengubah `config/app.php` (mengubahnya akan menyentuh seluruh aplikasi) dan membuat timestamp struk deterministik untuk test.

---

## 6. Testing Strategy

Semua test memakai `RefreshDatabase` dengan SQLite in-memory, dan `BROADCAST_CONNECTION=null` (setelah P1 dan P1b).

| Test | Menassert |
|------|-----------|
| `ReceiptServiceTest` | Struk berisi nama toko, nomor order, tanggal, item+qty+harga, subtotal, diskon, total, pembayaran; lebar baris maksimal 32; tidak mengandung karakter non-ASCII di luar CP437; timestamp memakai Asia/Jakarta |
| `PrintOrderReceiptTest` | Order `completed` non-QRIS menghasilkan file struk di path yang diharapkan; order `held` **tidak** ada file, karena cetak hanya untuk transaksi selesai; order QRIS **tidak** dicetak saat order dibuat (menunggu settlement) |
| `PrintFailureTest` | Error saat menulis file membuat order tetap `completed` dan exception tidak diteruskan ke pemanggil |
| `ReceiptRouteTest` | `GET /print-receipt` memberi 200 plus JSON pesan sukses, dan file contoh terbentuk |
| `MidtransCheckoutTest` | Order milik user lain ditolak; order `payment_method` bukan QRIS ditolak; order sudah `settlement` ditolak; `checkout()` mengembalikan `snap_token` (via fake `MidtransClient`) dan `payment_status` jadi `pending`, `snap_token` tersimpan |
| `MidtransNotificationTest` | Payload `settlement` dengan signature valid mengubah `payment_status` jadi `settlement` **dan memicu cetak struk**; signature tidak valid ditolak; `deny`/`expire`/`cancel` terpetakan benar dan tidak memicu cetak; server key kosong ditolak dengan 503 |
| `MidtransConfigTest` | `config/midtrans.php` membaca `.env` dengan benar; `Config::$serverKey` ter-set saat boot |
| `CsrfExclusionTest` | Unit test yang memeriksa path `/midtrans/notification` ada di daftar pengecualian CSRF (bukan lewat request, karena `runningUnitTests()` membuat test fitur tidak bisa memverifikasi ini) |
| `AuthenticationTest` (perbaikan) | Redirect login sesuai role |

**Urutan TDD:** setiap task ditulis test-nya lebih dulu (gagal), lalu implementasi minimum sampai hijau.

---

## 7. What the Builder Must Decide

Hal-hal berikut sengaja dibiarkan ke implementasi, karena pilihan detailnya tidak mengubah bentuk akhir:

- Nama persis file struk output per order. `storage/app/receipts/{order_number}.txt` adalah titik awal, bukan syarat.
- Format presisi pemisah baris (`-` versus `=` versus `*`) dan jumlah spasi kolom.
- Berapa banyak baris konteks struk yang ditampilkan sebelum `cut()`.
- Apakah `ReceiptFormatter` mengembalikan array baris atau satu string panjang. Pilih yang paling mudah dites.
- Nama artisan command simulasi. `midtrans:notify-simulate` adalah titik awal.
- Nama interface `MidtransClient` dan bentuk method-nya. `createSnapToken(array $params): string` adalah titik awal.
- Copy Bahasa Indonesia pada pesan error UI.
- Format persis pesan error per kategori (key kosong, order duplikat, error jaringan).

**Satu hal yang sudah diputuskan dan tidak boleh diubah diam-diam:** struk HTML di `resources/views/kasir/receipt.blade.php` yang memanggil `window.print()` **tetap ada**. Itu fitur "tampilkan struk ke kasir", bukan fitur cetak thermal. Feature print yang dinilai adalah `ReceiptService` yang menulis byte ESC/POS ke file. Keduanyachannels berbeda dan keduanya berguna; menyatukan atau menghapus salah satunya di luar scope.

---

## 8. Urutan Kerja yang Disarankan

1. **P1 sampai P4** - perbaikan prasyarat (isolasi test, matikan broadcast di test, hapus failing test, seed data, buat folder struk). Tanpa ini, verifikasi tidak bisa dipercaya.
2. **Acara 35** - `config/receipt.php`, `ReceiptService` plus `ReceiptFormatter`, `ReceiptController::print()`, route `/print-receipt`, test, demo.
3. **Acara 36** - listener `PrintOrderReceipt`, hookup ke `OrderPlaced` (tidak perlu ubah `KasirController::store()`), test, demo struk otomatis.
4. **Acara 37** - `composer require midtrans/midtrans-php`, `.env`, `config/midtrans.php`, inisialisasi `AppServiceProvider`, test, panduan daftar sandbox.
5. **Acara 38** - `MidtransClient`, `MidtransController` (`checkout()` dan `notification()`), route plus pengecualian CSRF, migration kolom `payment_status` dan `snap_token`, integrasi ke POS (`payment_method = QRIS`), frontend Snap, `midtrans:notify-simulate`, test, demo.

Setiap tahap didahului commit yang bersih, sehingga tiap acara bisa dipresentasikan terpisah.
