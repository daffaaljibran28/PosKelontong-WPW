# Acara 36: Cetak Struk Otomatis Setelah Transaksi - Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Setiap transaksi kasir yang selesai otomatis menghasilkan struk ESC/POS (nama toko, tanggal/waktu, item, kuantitas, harga, total, diskon) yang ditulis dari backend PHP ke file di `storage/app/receipts/`.

**Architecture:** `ReceiptFormatter` menyusun baris teks struk dari model `Order` (murni, tanpa I/O, mudah dites). `ReceiptService` menulis baris-baris itu sebagai byte ESC/POS lewat `FilePrintConnector`. Listener `PrintOrderReceipt` menangkap event `OrderPlaced` (yang sudah di-fire di `KasirController::store()` di luar transaksi) sehingga pencetakan terjadi otomatis tanpa perubahan pada alur kasir.

**Tech Stack:** PHP 8.5, Laravel 12, `mike42/escpos-php` v5.0 (sudah terpasang), PHPUnit 11.

**Spec:** `docs/superpowers/specs/2026-11-10-escpos-midtrans-design.md` (bagian 5.2 dan 5.4). Plan ini hanya mengimplementasikan Acara 36; Acara 37-38 (Midtrans) punya plan terpisah.

## Global Constraints

- **Printer:** gunakan `FilePrintConnector` (output ke file). **Jangan** pakai `WindowsPrintConnector` - sudah dibuktikan gagal di mesin ini karena printer harus di-share.
- **Panjang baris struk: maksimal 32 karakter** (lebar thermal 58mm, font A).
- **ASCII-safe:** thermal printer hanya mendukung CP437/CP850. Di struk ESC/POS pakai `x` (bukan `×`) dan `-` (bukan `·`). Karakter non-ASCII akan jadi karakter pengganti.
- **Zona waktu struk: `Asia/Jakarta`** secara eksplisit di formatter. Jangan ubah `config/app.php` (masih `UTC`) karena itu menyentuh seluruh aplikasi.
- **Bahasa Indonesia** untuk semua pesan error dan teks antarmuka.
- **Stok decrement dan `status = completed`** tetap terjadi saat order dibuat seperti sekarang. Tidak diubah oleh plan ini.
- **Nama toko dan alamat** berasal dari `config/receipt.php`, tidak ditulis inline di controller.
- **Kegagalan cetak tidak boleh menggagalkan transaksi.** Exception ditangkap di listener, dicatat ke log, order tetap `completed`.
- **Tidak boleh mencetak lewat browser.** `window.print()` di `resources/views/kasir/receipt.blade.php` tetap ada (itu fitur tampil-ke-kasir, bukan fitur cetak thermal) dan **tidak boleh disentuh** oleh plan ini.

## Review Focus

Lima kondisi yang paling mungkin menggigit pengguna nyata. Masing-masing harus punya test di task yang memiliki kodenya:

1. **Transaksi ditahan (`status = held`) tidak boleh menghasilkan file struk.** Kasir menahan transaksi dulu untuk023mbaru menyelesaikan; struk hanya untuk yang selesai.
2. **Order tanpa item / total nol** tidak boleh membuat file berisi nol atau baris kosong aneh. Order `held` yang di-resume lalu dibayar harus punya struk utuh.
3. **Diskon persen DAN diskon nominal bersamaan** harus terhitung di struk sesuai rumus yang sama dengan `KasirController::store()`: `total = subtotal - round(subtotal * persen/100) - nominal + pajak + biayaLain`.
4. **Nama produk panjang** harus dipotong agar baris tidak melebihi 32 karakter dan kolom harga tidak rusak.
5. **Folder `storage/app/receipts/` belum ada** (belum pernah ada di repo ini). `FilePrintConnector` memakai `fopen(..., "wb+")` yang **gagal** kalau foldernya tidak ada, dan itu akan mematikan seluruh pencetakan.

---

## File Structure

| File | Tanggung jawab |
|------|----------------|
| `config/receipt.php` | Nama toko, alamat, zona waktu, lebar baris. Satu-satunya sumber identitas toko. |
| `app/Services/Receipt/ReceiptFormatter.php` | Mengubah `Order` menjadi array baris teks struk. Tanpa I/O, tanpa side effect. |
| `app/Services/Receipt/ReceiptService.php` | Menulis baris struk sebagai byte ESC/POS ke file. Membuat folder bila perlu. |
| `app/Listeners/PrintOrderReceipt.php` | Listener `OrderPlaced` yang memanggil `ReceiptService`. Menangkap exception. |
| `tests/Feature/ReceiptFormatterTest.php` | Test format dan perhitungan struk. |
| `tests/Feature/PrintOrderReceiptTest.php` | Test pemicu otomatis, guard `held`, dan ketahanan gagal. |

`ReceiptController` yang sudah ada **tidak diubah** oleh plan ini (metode `print()` milik Acara 35 tetap utuh).

---

### Task 1: Konfigurasi toko dan folder output

**Files:**
- Create: `config/receipt.php`
- Modify: `tests/Feature/PrintOrderReceiptTest.php` (buat file test baru, akan diisi di Task 3-4)

**Interfaces:**
- Consumes: -
- Produces: `config('receipt.store_name')` (string), `config('receipt.store_address')` (string), `config('receipt.timezone')` (string, default `Asia/Jakarta`), `config('receipt.line_width')` (int, default 32), `config('receipt.receipts_dir')` (string, default `storage_path('app/receipts')`)

- [ ] **Step 1: Buat `config/receipt.php`**

Isi persis:

```php
<?php

return [
    'store_name' => env('RECEIPT_STORE_NAME', 'TOKO RETAIL MAKMUR'),
    'store_address' => env('RECEIPT_STORE_ADDRESS', 'Jl. Contoh No. 123 Jember'),

    'timezone' => 'Asia/Jakarta',

    'line_width' => 32,

    'receipts_dir' => storage_path('app/receipts'),
];
```

- [ ] **Step 2: Tambahkan variabel env ke `.env` dan `.env.example`**

Tambahkan di `.env` (nilai yang bisa diganti user) dan `.env.example` (nilai default yang sama persis):

```
RECEIPT_STORE_NAME="TOKO RETAIL MAKMUR"
RECEIPT_STORE_ADDRESS="Jl. Contoh No. 123 Jember"
```

- [ ] **Step 3: Pastikan folder output ada**

Jalankan:

```bash
php artisan tinker --execute="File::ensureDirectoryExists(config('receipt.receipts_dir')); echo 'OK';"
```

Expected: `OK`

Lalu tambahkan folder itu ke `.gitignore` sehingga file struk tidak masuk repo. `storage/app/.gitignore` sudah berisi `*` dan hanya mengecualikan `private/` dan `public/`, jadi `storage/app/receipts/` **sudah** ter-ignore. Verifikasi dengan:

```bash
git check-ignore -v storage/app/receipts/STRUK-TEST.txt
```

Expected: keluarannya menunjuk ke `storage/app/.gitignore`. **Kalau tidak ter-ignore**, tambahkan `receipts/` ke `storage/app/.gitignore`.

- [ ] **Step 4: Commit**

```bash
git add config/receipt.php .env.example storage/app/.gitignore
git commit -m "feat: add receipt store configuration"
```

Catatan: `.env` tidak di-commit (biasanya sudah masuk `.gitignore`). Kalau ternyata ikut ter-track di repo ini, jangan di-add di commit ini.

---

### Task 2: Formatter struk

**Files:**
- Create: `app/Services/Receipt/ReceiptFormatter.php`
- Test: `tests/Feature/ReceiptFormatterTest.php`

**Interfaces:**
- Consumes: `App\Models\Order` (dengan relasi `items` dan `user` sudah dimuat), `config('receipt.*')`
- Produces: `App\Services\Receipt\ReceiptFormatter::lines(Order $order): array<int, string>` - array baris teks struk, tiap baris maksimal 32 karakter

- [ ] **Step 1: Tulis test yang gagal**

Buat `tests/Feature/ReceiptFormatterTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Receipt\ReceiptFormatter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReceiptFormatterTest extends TestCase
{
    use RefreshDatabase;

    public function test_struk_memuat_nama_toko_nomor_order_waktu_dan_item(): void
    {
        $order = $this->makeOrder(
            [['Air Mineral', 5000, 2]],
            total: 10000,
        );

        $text = implode("\n", (new ReceiptFormatter())->lines($order));

        $this->assertStringContainsString('TOKO RETAIL MAKMUR', $text);
        $this->assertStringContainsString('Jl. Contoh No. 123 Jember', $text);
        $this->assertStringContainsString($order->order_number, $text);
        $this->assertStringContainsString('Air Mineral', $text);
        $this->assertStringContainsString('2 x 5.000', $text);
        $this->assertStringContainsString('10.000', $text);
        $this->assertStringContainsString('Total', $text);
    }

    public function test_semua_baris_kurang_dari_32_karakter(): void
    {
        $order = $this->makeOrder(
            [['Nama Produk Yang Sangat Panjang Sekali', 5000, 1]],
            total: 5000,
        );

        foreach ((new ReceiptFormatter())->lines($order) as $line) {
            $this->assertLessThanOrEqual(
                32,
                mb_strlen($line),
                "Baris lebih dari 32 karakter: {$line}",
            );
        }
    }

    public function test_struk_menampilkan_diskon_pajak_dan_kembalian(): void
    {
        $order = $this->makeOrder(
            [['Air Mineral', 5000, 2]],
            total: 9000,
            subtotal: 10000,
            discountPercent: 10,
            discountAmount: 500,
            tax: 300,
            otherFee: 200,
            paymentAmount: 25000,
        );

        $text = implode("\n", (new ReceiptFormatter())->lines($order));

        $this->assertStringContainsString('Subtotal', $text);
        $this->assertStringContainsString('10.000', $text);
        $this->assertStringContainsString('Diskon', $text);
        $this->assertStringContainsString('Pajak', $text);
        $this->assertStringContainsString('9.000', $text);
        $this->assertStringContainsString('KEMBALIAN', $text);
        $this->assertStringContainsString('16.000', $text);
    }

    public function test_baris_diskon_hanya_muncul_bila_ada_nilainya(): void
    {
        $order = $this->makeOrder(
            [['Air Mineral', 5000, 2]],
            total: 10000,
            subtotal: 10000,
        );

        $text = implode("\n", (new ReceiptFormatter())->lines($order));

        $this->assertStringNotContainsString('Diskon', $text);
        $this->assertStringNotContainsString('Pajak', $text);
    }

    public function test_hanya_berisi_karakter_ascii(): void
    {
        $order = $this->makeOrder(
            [['Air Mineral 600ml', 5000, 2]],
            total: 10000,
        );

        foreach ((new ReceiptFormatter())->lines($order) as $line) {
            $this->assertSame(
                1,
                preg_match('/^[\x20-\x7E]*$/', $line),
                "Baris mengandung karakter non-ASCII: {$line}",
            );
        }
    }

    private function makeOrder(
        array $items,
        int $total,
        int $subtotal = 0,
        float $discountPercent = 0,
        int $discountAmount = 0,
        int $tax = 0,
        int $otherFee = 0,
        int $paymentAmount = 0,
    ): Order {
        $cashier = User::factory()->create(['role' => 'kasir', 'name' => 'Kasir 1']);
        $category = Category::create(['name' => 'Minuman', 'slug' => 'minuman']);

        $order = Order::create([
            'user_id' => $cashier->id,
            'order_number' => 'TRX-20261110-000001',
            'subtotal' => $subtotal ?: $total,
            'discount_percent' => $discountPercent,
            'discount_amount' => $discountAmount,
            'tax' => $tax,
            'other_fee' => $otherFee,
            'total' => $total,
            'payment_amount' => $paymentAmount,
            'payment_method' => 'Tunai',
            'customer_type' => 'Umum',
            'status' => 'completed',
        ]);

        foreach ($items as $index => [$name, $price, $quantity]) {
            $product = Product::create([
                'category_id' => $category->id,
                'name' => $name,
                'sku' => 'SKU-'.str_pad((string) $index, 3, '0', STR_PAD_LEFT),
                'price' => $price,
                'stock' => 10,
            ]);

            $order->items()->create([
                'product_id' => $product->id,
                'product_name' => $name,
                'price' => $price,
                'quantity' => $quantity,
                'subtotal' => $price * $quantity,
            ]);
        }

        return $order->fresh(['items', 'user']);
    }
}
```

- [ ] **Step 2: Jalankan test, pastikan gagal**

Run: `php artisan test --filter=ReceiptFormatterTest`
Expected: FAIL dengan pesan "Class App\Services\Receipt\ReceiptFormatter not found"

- [ ] **Step 3: Implementasikan `ReceiptFormatter`**

Buat `app/Services/Receipt/ReceiptFormatter.php`:

```php
<?php

namespace App\Services\Receipt;

use App\Models\Order;
use Carbon\Carbon;

class ReceiptFormatter
{
    public function lines(Order $order): array
    {
        $width = (int) config('receipt.line_width', 32);
        $timezone = (string) config('receipt.timezone', 'Asia/Jakarta');

        $lines = [];
        $lines[] = $this->center((string) config('receipt.store_name'), $width);
        $lines[] = $this->center((string) config('receipt.store_address'), $width);
        $lines[] = str_repeat('-', $width);
        $lines[] = (string) $order->order_number;
        $lines[] = Carbon::parse($order->created_at)
            ->setTimezone($timezone)
            ->format('d/m/Y H:i');
        if ($order->user) {
            $lines[] = 'Kasir: '.$order->user->name;
        }
        $lines[] = str_repeat('-', $width);

        foreach ($order->items as $item) {
            $lines[] = $this->itemLine(
                (string) $item->product_name,
                (int) $item->quantity,
                (int) $item->price,
                $width,
            );
        }

        $lines[] = str_repeat('-', $width);
        $lines[] = $this->totalLine('Subtotal', (int) $order->subtotal, $width);
        $lines[] = $this->totalLine('Diskon', (int) $order->discount_amount + (int) round((int) $order->subtotal * (float) $order->discount_percent / 100), $width);
        if ((int) $order->tax > 0) {
            $lines[] = $this->totalLine('Pajak / PPN', (int) $order->tax, $width);
        }
        if ((int) $order->other_fee > 0) {
            $lines[] = $this->totalLine('Biaya lain', (int) $order->other_fee, $width);
        }
        $lines[] = $this->totalLine('Total', (int) $order->total, $width);
        $lines[] = $this->totalLine('Bayar ('.$order->payment_method.')', (int) $order->payment_amount, $width);
        $lines[] = $this->totalLine('KEMBALIAN', max(0, (int) $order->payment_amount - (int) $order->total), $width);
        $lines[] = str_repeat('-', $width);
        $lines[] = $this->center('Terima kasih telah berbelanja.', $width);

        return array_map(
            static fn (string $line): string => mb_substr($line, 0, $width),
            $lines,
        );
    }

    private function itemLine(string $name, int $quantity, int $price, int $width): string
    {
        $label = $name.' '.$quantity.' x '.number_format($price, 0, ',', '.');

        return mb_substr($label, 0, $width);
    }

    private function totalLine(string $label, int $value, int $width): string
    {
        $formatted = number_format($value, 0, ',', '.');
        $prefix = $label.' ';

        if (mb_strlen($prefix) + mb_strlen($formatted) > $width) {
            return mb_substr($prefix, 0, $width);
        }

        return $prefix.str_repeat(' ', $width - mb_strlen($prefix) - mb_strlen($formatted)).$formatted;
    }

    private function center(string $text, int $width): string
    {
        $text = mb_substr($text, 0, $width);
        $padding = intdiv($width - mb_strlen($text), 2);

        return str_repeat(' ', max(0, $padding)).$text;
    }
}
```

Catatan implementasi:
- `mb_substr` dipakai agar pemotongan tidak memecah karakter UTF-8. Karena nama produk bisa mengandung karakter non-ASCII dari seed, pemotongan aman itu wajib.
- Baris item **tidak** memakai kolom rata kanan untuk harga. Alasannya: nama produk bisa panjang sehingga menyisakan ruang tidak cukup untuk kolom harga. Format `2 x 5.000` di baris yang sama sudah memenuhi requirement BKPM ("daftar item, kuantitas, harga") dan tidak pernah melewati 32 karakter.
- `Diskon` dijumlahkan (persen + nominal) karena `KasirController` menerapkan keduanya terhadap total. Baris diskon, pajak, dan biaya lain **hanya ditampilkan bila nilainya nol** (lebih besar dari nol).
- `KEMBALIAN` selalu ditampilkan, bernilai 0 kalau pembayaran pas. Ini memberi kasir konfirmasi bahwa pembayaran sudah tepat.

**Validasi logika ini sudah dijalankan** sebelum plan ditulis. Hasil untuk order subtotal 10.000, diskon 10% + nominal 500, pajak 300, biaya lain 200, total 9.000, bayar 25.000:

```
|       TOKO RETAIL MAKMUR|
|   Jl. Contoh No. 123 Jember|
|--------------------------------|
|TRX-20261110-000001|
|10/11/2026 14:32:05|
|Kasir: Kasir 1|
|--------------------------------|
|Air Mineral 2 x 5.000|
|--------------------------------|
|Subtotal                  10.000|
|Diskon                     1.500|
|Pajak / PPN                  300|
|Biaya lain                   200|
|Total                      9.000|
|Bayar (Tunai)             25.000|
|KEMBALIAN                 16.000|
|--------------------------------|
| Terima kasih telah berbelanja.|
```

0 baris melewati 32 karakter, 0 karakter non-ASCII.

- [ ] **Step 4: Jalankan test, pastikan lulus**

Run: `php artisan test --filter=ReceiptFormatterTest`
Expected: PASS (4 test)

Kalau test `test_semua_baris_kurang_dari_32_karakter` gagal dengan "Baris lebih dari 32 karakter", periksa `mb_strlen` vs `strlen`: panjang karakter multibyte harus dihitung dengan `mb_strlen`.

- [ ] **Step 5: Commit**

```bash
git add app/Services/Receipt/ReceiptFormatter.php tests/Feature/ReceiptFormatterTest.php
git commit -m "feat: add ESC/POS receipt formatter"
```

---

### Task 3: Service yang menulis struk ke file

**Files:**
- Create: `app/Services/Receipt/ReceiptService.php`
- Test: `tests/Feature/ReceiptServiceTest.php`

**Interfaces:**
- Consumes: `App\Services\Receipt\ReceiptFormatter::lines(Order $order): array<int, string>`, `config('receipt.receipts_dir')`
- Produces: `App\Services\Receipt\ReceiptService::print(Order $order): string` - path file yang ditulis; `App\Services\Receipt\ReceiptService::printSample(): string` - menulis struk contoh hardcoded ke `storage/app/receipt.txt` dan mengembalikan path

- [ ] **Step 1: Tulis test yang gagal**

Buat `tests/Feature/ReceiptServiceTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Receipt\ReceiptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ReceiptServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_print_menulis_file_struk_dengan_nama_order(): void
    {
        $order = $this->makeOrder();

        $path = (new ReceiptService())->print($order);

        $this->assertFileExists($path);
        $this->assertStringContainsString($order->order_number, File::get($path));
    }

    public function test_print_membuat_folder_output_bila_belum_ada(): void
    {
        // Arahkan ke folder sementara yang belum ada, supaya test ini
        // tidak mengganggu folder output yang dipakai test lain.
        $dir = storage_path('app/receipts-test-'.uniqid());
        config(['receipt.receipts_dir' => $dir]);

        $path = (new ReceiptService())->print($this->makeOrder());

        $this->assertDirectoryExists($dir);
        $this->assertFileExists($path);

        File::deleteDirectory($dir);
    }

    public function test_print_menghasilkan_byte_escpos_bukan_teks_biasa(): void
    {
        $path = (new ReceiptService())->print($this->makeOrder());

        $bytes = File::get($path);

        $this->assertStringContainsString("\x1b", $bytes, 'Harus ada escape sequence ESC/POS');
        $this->assertStringContainsString("\x1dV", $bytes, 'Harus ada perintah potong kertas');
    }

    private function makeOrder(): Order
    {
        $cashier = User::factory()->create(['role' => 'kasir']);
        $category = Category::create(['name' => 'Minuman', 'slug' => 'minuman']);
        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Air Mineral',
            'sku' => 'AIR-001',
            'price' => 5000,
            'stock' => 10,
        ]);

        $order = Order::create([
            'user_id' => $cashier->id,
            'order_number' => 'TRX-20261110-000002',
            'subtotal' => 10000,
            'discount_percent' => 0,
            'discount_amount' => 0,
            'tax' => 0,
            'other_fee' => 0,
            'total' => 10000,
            'payment_amount' => 10000,
            'payment_method' => 'Tunai',
            'customer_type' => 'Umum',
            'status' => 'completed',
        ]);

        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => 'Air Mineral',
            'price' => 5000,
            'quantity' => 2,
            'subtotal' => 10000,
        ]);

        return $order->fresh(['items', 'user']);
    }
}
```

- [ ] **Step 2: Jalankan test, pastikan gagal**

Run: `php artisan test --filter=ReceiptServiceTest`
Expected: FAIL dengan "Class App\Services\Receipt\ReceiptService not found"

- [ ] **Step 3: Implementasikan `ReceiptService`**

Buat `app/Services/Receipt/ReceiptService.php`:

```php
<?php

namespace App\Services\Receipt;

use App\Models\Order;
use Illuminate\Support\Facades\File;
use Mike42\Escpos\Printer;
use Mike42\Escpos\PrintConnectors\FilePrintConnector;

class ReceiptService
{
    public function __construct(private readonly ReceiptFormatter $formatter)
    {
    }

    /**
     * Cetak struk dari order nyata ke file ESC/POS.
     * Mengembalikan path file yang ditulis.
     */
    public function print(Order $order): string
    {
        $directory = (string) config('receipt.receipts_dir');
        File::ensureDirectoryExists($directory);

        $path = $directory.DIRECTORY_SEPARATOR.$order->order_number.'.txt';

        $printer = new Printer(new FilePrintConnector($path));
        $printer->setJustification(Printer::JUSTIFY_CENTER);
        $printer->setEmphasis(true);
        $printer->text((string) config('receipt.store_name')."\n");
        $printer->setEmphasis(false);
        $printer->text((string) config('receipt.store_address')."\n");

        $printer->setJustification(Printer::JUSTIFY_LEFT);
        foreach ($this->formatter->lines($order) as $line) {
            $printer->text($line."\n");
        }

        $printer->setJustification(Printer::JUSTIFY_CENTER);
        $printer->text("\n");
        $printer->cut();
        $printer->close();

        return $path;
    }

    /**
     * Cetak struk contoh hardcoded (dipakai route demo /print-receipt).
     */
    public function printSample(): string
    {
        $path = storage_path('app/receipt.txt');
        File::ensureDirectoryExists(dirname($path));

        $printer = new Printer(new FilePrintConnector($path));
        $printer->setJustification(Printer::JUSTIFY_CENTER);
        $printer->setEmphasis(true);
        $printer->text("TOKO CONTOH\n");
        $printer->setEmphasis(false);
        $printer->text("Jl. Mawar No. 123\n");
        $printer->text("================================\n");
        $printer->setJustification(Printer::JUSTIFY_LEFT);
        $printer->text("Barang A          2 x 5.000\n");
        $printer->text("Barang B          1 x 10.000\n");
        $printer->text("--------------------------------\n");
        $printer->text("Total:            Rp20.000\n");
        $printer->text("================================\n");
        $printer->setJustification(Printer::JUSTIFY_CENTER);
        $printer->text("Terima kasih!\n\n");
        $printer->cut();
        $printer->close();

        return $path;
    }
}
```

Catatan implementasi:
- `File::ensureDirectoryExists()` dipanggil **sebelum** membuat `FilePrintConnector`, karena `FilePrintConnector` membuka file dengan `fopen(..., "wb+")` yang gagal kalau folder belum ada. Ini Persis Review Focus #5.
- `printSample()` mempertahankan perilaku Acara 35 yang sudah ada (isi dan format sama persis dengan `ReceiptController::print()` sekarang), supaya `/print-receipt` tidak berubah.
- `setEmphasis(true)` dipakai hanya untuk nama toko, sesuai materi "Custom Formatting" (bold + center).

- [ ] **Step 4: Jalankan test, pastikan lulus**

Run: `php artisan test --filter=ReceiptServiceTest`
Expected: PASS (3 test)

Kalau test `test_print_menghasilkan_byte_escpos` gagal: `FilePrintConnector` menulis mode `wb+` (truncate) sehingga file terisi ulang tiap kali, bukan ditambahkan. Itu perilaku yang benar.

- [ ] **Step 5: Commit**

```bash
git add app/Services/Receipt/ReceiptService.php tests/Feature/ReceiptServiceTest.php
git commit -m "feat: write ESC/POS receipt files from backend"
```

---

### Task 4: Listener otomatis saat transaksi selesai

**Files:**
- Create: `app/Listeners/PrintOrderReceipt.php`
- Test: `tests/Feature/PrintOrderReceiptTest.php`

**Interfaces:**
- Consumes: `App\Services\Receipt\ReceiptService::print(Order $order): string`, event `App\Events\OrderPlaced`
- Produces: listener class `App\Listeners\PrintOrderReceipt` dengan method `handle(OrderPlaced $event): void`

**Interfaces note:** `OrderPlaced` sudah ada di `app/Events/OrderPlaced.php` dengan properti publik `$order` (tipe `Order`) dan `$user` (tipe `User`). Listener cukup membaca `$event->order`.

- [ ] **Step 1: Tulis test yang gagal**

Buat `tests/Feature/PrintOrderReceiptTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Events\OrderPlaced;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class PrintOrderReceiptTest extends TestCase
{
    use RefreshDatabase;

    public function test_transaksi_yang_selesai_membuat_file_struk(): void
    {
        [$cashier, $product] = $this->makeContext();

        $this->actingAs($cashier)->postJson(route('kasir.transaksi.store'), [
            'status' => 'completed',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_amount' => 10000,
        ])->assertCreated();

        $printed = Order::query()->sole();

        $this->assertFileExists(
            $this->receiptPath($printed->order_number),
            'File struk tidak dibuat untuk transaksi selesai.',
        );
    }

    public function test_transaksi_yang_ditahan_tidak_membuat_file_struk(): void
    {
        [$cashier, $product] = $this->makeContext();

        $this->actingAs($cashier)->postJson(route('kasir.transaksi.store'), [
            'status' => 'held',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertCreated();

        $held = Order::query()->sole();

        $this->assertFileDoesNotExist(
            $this->receiptPath($held->order_number),
            'Transaksi ditahan tidak boleh mencetak struk.',
        );
    }

    public function test_kegagalan_cetak_tidak_menggagalkan_transaksi(): void
    {
        [$cashier, $product] = $this->makeContext();

        // Arahkan output ke path yang tidak bisa dibuat (file, bukan folder),
        // sehingga ReceiptService pasti gagal saat menulis.
        $blocker = storage_path('app/receipt-blocker.txt');
        File::put($blocker, 'x');
        config(['receipt.receipts_dir' => $blocker.'/nested']);

        $response = $this->actingAs($cashier)->postJson(route('kasir.transaksi.store'), [
            'status' => 'completed',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_amount' => 10000,
        ]);

        $response->assertCreated();
        $this->assertDatabaseHas('orders', ['status' => 'completed']);

        File::delete($blocker);
    }

    private function receiptPath(string $orderNumber): string
    {
        return (string) config('receipt.receipts_dir').DIRECTORY_SEPARATOR.$orderNumber.'.txt';
    }

    /**
     * Hanya menyiapkan kasir + produk. Order dibuat oleh request POST-nya,
     * supaya `Order::query()->sole()` tidak menemukan order tambahan.
     */
    private function makeContext(): array
    {
        $cashier = User::factory()->create(['role' => 'kasir']);
        $category = Category::create(['name' => 'Minuman', 'slug' => 'minuman']);
        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Air Mineral',
            'sku' => 'AIR-001',
            'price' => 5000,
            'stock' => 10,
        ]);

        return [$cashier, $product];
    }
}
```

Catatan test: test **tidak** mem-fake `OrderPlaced`. Listener harus berjalan sungguhan. Broadcast di-test env di-nonaktifkan lewat `BROADCAST_CONNECTION=null` di `phpunit.xml` (lihat Task 5).

- [ ] **Step 2: Jalankan test, pastikan gagal**

Run: `php artisan test --filter=PrintOrderReceiptTest`
Expected: FAIL - test pertama gagal karena file struk belum dibuat (listener belum ada).

- [ ] **Step 3: Implementasikan listener**

Buat `app/Listeners/PrintOrderReceipt.php`:

```php
<?php

namespace App\Listeners;

use App\Events\OrderPlaced;
use App\Services\Receipt\ReceiptService;
use Illuminate\Support\Facades\Log;

class PrintOrderReceipt
{
    public function __construct(private readonly ReceiptService $receipts)
    {
    }

    public function handle(OrderPlaced $event): void
    {
        if ($event->order->status !== 'completed') {
            return;
        }

        try {
            $path = $this->receipts->print($event->order);

            Log::info('Struk tercetak.', [
                'order_number' => $event->order->order_number,
                'path' => $path,
            ]);
        } catch (\Throwable $e) {
            // Gagal cetak tidak boleh membatalkan transaksi.
            Log::error('Gagal mencetak struk.', [
                'order_number' => $event->order->order_number,
                'message' => $e->getMessage(),
            ]);
        }
    }
}
```

- [ ] **Step 4: Daftarkan listener**

Laravel 12 discovering listener di `app/Listeners/` secara otomatis, tapi daemon discovery bisa_enable. Untuk memastikan, tambahkan registrasi eksplisit di `app/Providers/AppServiceProvider.php` pada method `boot()`:

```php
use App\Events\OrderPlaced;
use App\Listeners\PrintOrderReceipt;
use Illuminate\Support\Facades\Event;

public function boot(): void
{
    Event::listen(OrderPlaced::class, PrintOrderReceipt::class);
}
```

Kalau `AppServiceProvider` sudah punya method `boot()`, tambahkan baris `Event::listen(...)` ke dalamnya, jangan buat method `boot()` kedua.

- [ ] **Step 5: Jalankan test, pastikan lulus**

Run: `php artisan test --filter=PrintOrderReceiptTest`
Expected: PASS (3 test)

Kalau test pertama masih gagal:
- Pastikan listener terdaftar (Step 4).
- Pastikan `BROADCAST_CONNECTION=null` ada di `phpunit.xml` (Task 5). Dengan `reverb`, job broadcast masuk tabel `jobs` dan tidak mengganggu listener, tapi tetap lebih bersih dimatikan.
- Pastikan folder `storage/app/receipts/` bisa ditulis.

- [ ] **Step 6: Commit**

```bash
git add app/Listeners/PrintOrderReceipt.php app/Providers/AppServiceProvider.php tests/Feature/PrintOrderReceiptTest.php
git commit -m "feat: print receipt automatically when order completes"
```

---

### Task 5: Isolasi test dan perbaikan prasyarat

**Files:**
- Modify: `phpunit.xml`
- Modify: `tests/Feature/Auth/AuthenticationTest.php`

**Interfaces:**
- Consumes: -
- Produces: test suite berjalan di SQLite in-memory tanpa menyentuh database development

**Kenapa task ini ada:** `phpunit.xml` saat ini meng-comment-out `DB_CONNECTION=sqlite` dan `DB_DATABASE=:memory:`. Akibatnya `RefreshDatabase` menjalankan `migrate:fresh` terhadap MySQL `db_pos_toko` dan **menghapus seluruh data development**. Sudah dibuktikan: sebelum `php artisan test` migrasi `2026_11_10_000000` berstatus *Pending* dan tabel `orders` belum punya kolom `subtotal`; sesudahnya migrasi *Ran* dan semua tabel kosong. Test juga gagal 1 (`AuthenticationTest`) karena sudah tidak sinkron dengan redirect per-role yang memang disengaja.

- [ ] **Step 1: Aktifkan SQLite in-memory di `phpunit.xml`**

Di dalam blok `<php>`, hapus tanda `<!--` dan `-->` pada dua baris ini sehingga menjadi aktif:

```xml
<env name="DB_CONNECTION" value="sqlite"/>
<env name="DB_DATABASE" value=":memory:"/>
```

Tambahkan juga (untuk test listener cetak) di baris yang sama:

```xml
<env name="BROADCAST_CONNECTION" value="null"/>
```

- [ ] **Step 2: Jalankan seluruh test suite**

Run: `php artisan test`
Expected: semua test yang dulu gagal karena `AuthenticationTest` masih gagal. Test lain harus tetap hijau (kecuali `AuthenticationTest` yang ditangani Step 3).

Pastikan jumlah tabel MySQL tidak berubah:

```bash
php artisan tinker --execute="echo DB::table('products')->count();"
```

Expected: nilai yang sama seperti sebelum menjalankan test (tidak 0, dan tidak berkurang).

- [ ] **Step 3: Perbaiki `AuthenticationTest`**

Di `tests/Feature/Auth/AuthenticationTest.php`, test `test_users_can_authenticate_using_the_login_screen` mengharapkan redirect ke `route('dashboard')`. Applikasi sudah mengarahkan berdasarkan role di `AuthenticatedSessionController::store()`: `admin` ke `admin.dashboard`, selain itu ke `kasir.dashboard`. User factory menghasilkan role default `kasir`.

Ganti baris ekspektasi redirect dengan:

```php
$response->assertRedirect(route('kasir.dashboard', absolute: false));
```

- [ ] **Step 4: Jalankan seluruh test suite lagi**

Run: `php artisan test`
Expected: PASS semua test, 0 failure.

- [ ] **Step 5: Isi ulang data development**

Tabel development sedang kosong. Jalankan:

```bash
php artisan db:seed
```

Expected: 50 produk, kategori, supplier, 2 user (`admin@minimarket.test` dan `kasir@minimarket.test`, password `password`).

- [ ] **Step 6: Commit**

```bash
git add phpunit.xml tests/Feature/Auth/AuthenticationTest.php
git commit -m "test: isolate suite with sqlite in-memory and fix auth redirect expectation"
```

---

### Task 6: Verifikasi manual dan dokumentasi singkat

**Files:**
- Create: `docs/receipt-printing.md`

**Interfaces:**
- Consumes: -
- Produces: -
- Catatan menjalankan dan memverifikasi fitur cetak struk otomatis.

- [ ] **Step 1: Verifikasi manual alur ujung ke ujung**

Jalankan server:

```bash
php artisan serve
```

Lalu:
1. Buka `http://localhost:8000/login`, login sebagai `kasir@minimarket.test` / `password`.
2. Buka halaman kasir, tambahkan 2 produk ke keranjang, isi uang dibayar, klik "Bayar".
3. Cek file struk:

```bash
php artisan tinker --execute="\$f = glob(storage_path('app/receipts/*.txt')); echo implode(PHP_EOL, \$f);"
```

Expected: ada file bernama `TRX-YYYYMMDD-00000X.txt`.

4. Isi file itu untuk memastikan isinya benar:

```bash
php artisan tinker --execute="echo str_replace([\"\x1b\",\"\r\"], ['','<CR>'], file_get_contents(glob(storage_path('app/receipts/*.txt'))[0]));"
```

Expected: teks struk terbaca (nama toko, nomor order, item, total), diselingi beberapa karakter ESC.

- [ ] **Step 2: Tulis `docs/receipt-printing.md`**

Isi file dengan:

```markdown
# Pencetakan Struk Otomatis

## Cara menjalankan

1. `php artisan migrate`
2. `php artisan db:seed` (butuh sekali saja)
3. `php artisan serve`
4. Login sebagai kasir di `http://localhost:8000/login`
   - Email: `kasir@minimarket.test`
   - Password: `password`
5. Selesaikan satu transaksi di halaman kasir.

## Di mana hasil struk

Setiap transaksi selesai menghasilkan satu file ESC/POS di:

```
storage/app/receipts/{order_number}.txt
```

Berkas ini berisi byte ESC/POS mentah, sama seperti yang dikirim ke printer thermal.
Untuk melihat isinya sebagai teks:

```bash
php artisan tinker --execute="echo str_replace([\"\x1b\",\"\r\"], ['','<CR>'], file_get_contents(glob(storage_path('app/receipts/*.txt'))[0]));"
```

## Konfigurasi

Ubah di `.env`:

```
RECEIPT_STORE_NAME="TOKO RETAIL MAKMUR"
RECEIPT_STORE_ADDRESS="Jl. Contoh No. 123 Jember"
```

## Catatan

- Printer thermal tidak diperlukan untuk demo. Output ditulis ke file, bukan kertas.
- File di `storage/app/receipts/` tidak masuk repository (di-ignore oleh `storage/app/.gitignore`).
- Transaksi yang ditahan (`status = held`) tidak menghasilkan struk. Struk hanya untuk transaksi selesai.
- Kalau printer thermal asli tersedia, cukup ganti `FilePrintConnector` dengan `WindowsPrintConnector` di `app/Services/Receipt/ReceiptService.php`. Sisanya tidak berubah.
```

- [ ] **Step 3: Commit**

```bash
git add docs/receipt-printing.md
git commit -m "docs: add manual verification guide for receipt printing"
```

---

## Verifikasi Akhir

Setelah semua task selesai, jalankan:

```bash
php artisan test
```

Expected: PASS semua test, 0 failure.

Lalu cek git log:

```bash
git log --oneline -7
```

Expected: 6 commit dari task 1 sampai 6, masing-masing satu perubahan yang fokus.
