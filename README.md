# CoolPay untuk Laravel

Paket Laravel resmi untuk menerima pembayaran CoolPay (QRIS dan Virtual Account) di aplikasi Laravel Anda. Paket ini membungkus [cool-payment/coolpay-php](https://github.com/cool-payment/coolpay-php) dan menambahkan:

- `CoolPay\Client` di container (singleton) dan facade `CoolPay`.
- Rute callback siap pakai. Rute ini memeriksa tanda tangan, lalu memicu event `PaymentSucceeded`, `PaymentFailed`, dan `PaymentExpired`.
- Middleware `coolpay.signature` untuk rute callback buatan Anda sendiri.
- Direktif Blade `@coolpayScripts` dan komponen `<x-coolpay::pay-button>` untuk membuka popup pembayaran.
- Perintah `php artisan coolpay:check` untuk memeriksa kunci dan koneksi.

## Kebutuhan

- PHP 8.2 atau lebih baru (Laravel 13 butuh PHP 8.3)
- Laravel 12 atau 13
- Akun merchant CoolPay. Kunci rahasia dan callback secret ada di Dashboard CoolPay, menu **Integrasi**.

Jika aplikasi Anda memakai Laravel versi lama (10 atau 11, yang sudah tidak mendapat perbaikan keamanan), pakai [cool-payment/coolpay-php](https://github.com/cool-payment/coolpay-php) langsung. Library itu jalan di PHP 7.4 ke atas dan tidak butuh Laravel.

## Instalasi

```bash
composer require cool-payment/coolpay-laravel
```

Paket terdaftar otomatis (package auto-discovery). Tambahkan kunci ke `.env`:

```dotenv
COOLPAY_SECRET_KEY=cp_test_sk_...
# Callback secret untuk mode yang sama dengan kunci di atas
COOLPAY_CALLBACK_SECRET=cp_test_whsec_...
# Disarankan: callback secret untuk mode lainnya (di sini live)
COOLPAY_CALLBACK_SECRET_OTHER_MODE=cp_live_whsec_...
# Opsional, hanya informasi: kode merchant Anda (ditampilkan oleh coolpay:check)
COOLPAY_MERCHANT_CODE=MRC-...
```

Kunci `cp_test_sk_...` adalah kunci sandbox, `cp_live_sk_...` kunci live. Simpan semuanya hanya di `.env`, jangan di kode atau di repositori.

Sandbox dan live memakai **satu** URL callback dan **satu** antrean pengiriman berurutan per merchant. Karena itu:

- Callback yang dibalas selain 2xx dikirim ulang sampai sekitar satu jam. Selama itu, semua callback sesudahnya ikut tertahan, termasuk callback live.
- Dengan `COOLPAY_CALLBACK_SECRET_OTHER_MODE`, callback dari mode yang tidak sedang dipakai tetap diperiksa tanda tangannya, lalu dibalas 200 dan diabaikan, bukan ditolak dengan 401.
- Saat pindah ke live, tukar isinya: kunci dan `COOLPAY_CALLBACK_SECRET` menjadi milik live, dan `COOLPAY_CALLBACK_SECRET_OTHER_MODE` menjadi callback secret sandbox.

Untuk mengubah konfigurasi lain, publish berkas konfigurasinya:

```bash
php artisan vendor:publish --tag=coolpay-config
```

Lalu periksa koneksi:

```bash
php artisan coolpay:check
```

```text
Mode      : sandbox
API       : https://api.coolpay.id
Popup JS  : https://coolpay.id
Callback  : secret is set (sandbox)
Other mode: secret is set (live)
Route     : POST https://toko-anda.test/coolpay/callback
Methods   : 7 (7 available: va_bca, va_mandiri, va_bni, va_bri, va_permata, va_cimb, qris)

   INFO  CoolPay is reachable and the key works.
```

Perintah ini tidak pernah menampilkan kunci Anda, dan memberi peringatan jika:

- `COOLPAY_CALLBACK_SECRET` bukan untuk mode yang sama dengan kunci,
- `COOLPAY_CALLBACK_SECRET_OTHER_MODE` kosong atau bermode sama,
- sebuah secret tidak diawali `cp_test_whsec_` atau `cp_live_whsec_`, atau berisi spasi di tengahnya,
- `COOLPAY_JS_BASE` bukan alamat `https://` yang sah.

## Konfigurasi

| Variabel `.env` | Bawaan | Keterangan |
|---|---|---|
| `COOLPAY_SECRET_KEY` | (wajib) | Kunci rahasia API, `cp_test_sk_...` atau `cp_live_sk_...` |
| `COOLPAY_CALLBACK_SECRET` | (wajib untuk callback) | Callback secret untuk mode yang sama dengan kunci, `cp_test_whsec_...` atau `cp_live_whsec_...` |
| `COOLPAY_CALLBACK_SECRET_OTHER_MODE` | kosong (disarankan diisi) | Callback secret untuk mode lainnya. Callback dari mode itu dibalas 200 dan diabaikan, bukan 401. Jika formatnya salah, nilai ini dicatat sebagai error dan tidak dipakai. Callback mode aktif tetap diterima |
| `COOLPAY_MERCHANT_CODE` | kosong | Hanya informasi, ditampilkan oleh `coolpay:check`. Callback dengan `merchant_code` lain dicatat sebagai peringatan di log, tetapi tetap diproses. Tanda tangan yang sah sudah membuktikan callback itu untuk akun Anda, dan salah ketik di sini tidak boleh membuat pembayaran hilang |
| `COOLPAY_API_BASE` | `https://api.coolpay.id` | Alamat Merchant API |
| `COOLPAY_JS_BASE` | `https://coolpay.id` | Asal skrip popup `/v1/coolpay.js`. Harus `https://` (`http://` hanya untuk localhost, 127.0.0.1, dan ::1). Jika nilainya tidak sah, nilai itu dicatat sebagai error dan diganti `https://coolpay.id`, sehingga halaman tetap jalan |
| `COOLPAY_TIMEOUT` | `30` | Timeout permintaan, dalam detik |
| `COOLPAY_CONNECT_TIMEOUT` | `10` | Timeout koneksi, dalam detik |
| `COOLPAY_MAX_RETRIES` | `2` | Jumlah percobaan ulang otomatis (0 sampai 10) |
| `COOLPAY_CALLBACK_ENABLED` | `true` | Matikan jika Anda memakai rute callback sendiri |
| `COOLPAY_CALLBACK_PATH` | `/coolpay/callback` | Alamat rute callback |
| `COOLPAY_CALLBACK_DEDUPE_TTL` | `604800` | Lama pasangan (reference, status) diingat, dalam detik. Bawaan 7 hari |
| `COOLPAY_CACHE_STORE` | store bawaan | Store cache untuk penanda callback ganda |

Isi URL callback di Dashboard CoolPay, menu **Integrasi**, dengan alamat lengkap rute ini, misalnya `https://toko-anda.com/coolpay/callback`.

## Membuat sesi checkout

Buat sesi di server, lalu kirim `token`-nya ke halaman. Simpan sesi itu bersama pesanan, dan pakai lagi selama masih bisa dibayar. Alasannya, CoolPay menyimpan balasan sebuah idempotency key selama 24 jam. Jika kuncinya hanya berisi pesanan dan nominal, CoolPay mengembalikan sesi lama yang sudah kedaluwarsa.

`CoolPay\Laravel\CheckoutSessions` mengurus ini:

- Sesi tersimpan dipakai lagi selama nominal dan mode kuncinya sama, dan sisa waktunya minimal 20 menit (QRIS butuh 15 menit).
- Jika tidak, dibuat sesi baru dengan idempotency key `order-<pesanan>-<nominal>-<percobaan>`. Nomor percobaannya satu lebih tinggi dari yang tersimpan.

```php
use App\Models\Order;
use CoolPay\Laravel\CheckoutSessions;
use CoolPay\Util\CheckoutItems;
use Illuminate\Support\Facades\DB;

class CheckoutController extends Controller
{
    public function show(Order $order, CheckoutSessions $sessions)
    {
        // coolpay_session: kolom json dengan cast 'array' di model Order
        $session = $sessions->forOrder($order->number, [
            'merchant_ref' => $order->number,           // nomor pesanan Anda
            'amount' => $order->total,                   // rupiah bulat, misalnya 75000
            'items' => CheckoutItems::build(
                $order->lines->map(fn ($line) => [
                    'name' => $line->name,
                    'qty' => $line->qty,
                    'price' => $line->price,
                ])->all(),
                $order->total,
                0,
                'Pesanan ' . $order->number
            ),
            'expires_in' => 3600,
        ], $order->coolpay_session); // panggilan HTTP ke CoolPay, di luar lock dan transaksi

        // Simpan di bawah lock pesanan: baca ulang pesanan, gabungkan daftar sesinya, lalu periksa
        // apakah pesanan masih menunggu pembayaran. (Permintaan lain mungkin menyimpan sesi lain sementara itu.)
        $fresh = DB::transaction(function () use ($order, $session) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $known = [];
            foreach (array_merge($locked->coolpay_session['sessions'] ?? [], $session['sessions']) as $item) {
                $known[$item['id']] = $item;
            }
            $locked->update(['coolpay_session' => ['sessions' => array_values($known)] + $session]);

            return $locked;
        });

        if ($fresh->status !== 'pending') {
            // Pesanan sudah dibayar atau dibatalkan. Sesi tetap tersimpan, tetapi jangan berikan token.
            return redirect()->route('orders.show', $fresh);
        }

        return view('checkout', ['order' => $fresh, 'token' => $session['token']]);
    }
}
```

Simpan hasil `forOrder()` di dalam transaksi database atau lock yang sama dengan pemeriksaan ulang bahwa pesanan masih menunggu pembayaran, seperti contoh di atas. Jangan panggil CoolPay di dalam lock itu.

`forOrder()` mengembalikan array berisi `id`, `token`, `amount`, `mode`, `expires_at`, `attempt`, `reused`, dan `sessions`.

- Simpan array itu, lalu berikan lagi sebagai argumen ketiga pada panggilan berikutnya.
- `amount` dan `attempt` boleh kembali sebagai teks angka (misalnya dari tabel key-value atau Redis).
- Argumen keempat mengganti awalan kunci (bawaan `order`), misalnya jika satu akun CoolPay dipakai beberapa aplikasi.

Nomor percobaan tersimpan tetap dipakai walaupun bagian lain data sesi rusak. `forOrder()` juga menaikkan nomor percobaan sendiri, paling banyak lima kunci per panggilan, jika:

- CoolPay menolak kunci karena sudah dipakai dengan isi lain (`ValidationException::isIdempotencyKeyReused()`). Misalnya sesi sebelumnya dibuat tetapi tidak sempat disimpan, lalu isi pesanan berubah.
- CoolPay mengembalikan sesi lama yang sudah kedaluwarsa.

Sesi yang diganti masih berlaku. Tagihannya tetap bisa dibayar sampai `expires_at` sesi itu, dan pembayaran yang masuk belakangan tetap melunasi pesanan. Karena itu `sessions` menyimpan semua sesi pesanan (`id`, `mode`, `expires_at`, paling banyak 20 yang terbaru).

Aturannya:

- Callback `PaymentSucceeded` untuk sesi mana pun dari pesanan itu harus tetap dicatat. Callback membawa `merchant_ref` dan `amount`, bukan id sesi.
- `$sessions->allEnded($order->coolpay_session)` bernilai `true` hanya jika semua sesi yang tercatat sudah melewati `expires_at`-nya.
- Batalkan pesanan hanya jika `allEnded()` bernilai `true` **dan** tidak ada sesi yang diketahui sudah dibayar. Contohnya `retrieve()` mengembalikan status `completed`, atau ada `PaymentSucceeded` yang diterima tetapi belum dicatat (nominal berbeda, pesanan terkunci).
- Sebelum membatalkan, sebaiknya baca setiap sesi dengan `$coolpay->checkoutSessions->retrieve($id)` dari tugas terjadwal, bukan dari callback.

Pesanan live tidak pernah dibatalkan hanya berdasarkan tebakan. Kunci sandbox tidak bisa membaca sesi live. Jadi selama aplikasi Anda berjalan dengan kunci sandbox (`cp_test_sk_`), pesanan yang punya sesi live tidak dianggap berakhir (`allEnded()` bernilai `false`) dan tidak dibatalkan. Status pesanan itu baru diputuskan setelah aplikasi kembali memakai kunci live dan sesinya bisa dibaca. Sesi sandbox saat aplikasi memakai kunci live tetap berakhir menurut waktunya.

Jika `retrieve()` mengembalikan status `expired`, tunggu sampai `expires_at` sesi itu ditambah sekitar dua menit sebelum bertindak. Alasannya, CoolPay mengubah sesi yang kedaluwarsa menjadi `completed` jika pembayaran masuk terlambat. Sebelum itu, anggap hasilnya belum pasti dan periksa lagi nanti.

Jika Anda memanggil `$coolpay->checkoutSessions->create()` sendiri (atau lewat facade `CoolPay::checkoutSessions()`), ikuti aturan yang sama: simpan sesinya, pakai lagi selama sisa waktunya minimal 20 menit, dan jika tidak, buat kunci baru dengan nomor percobaan.

Catatan:

- Jika nominal pesanan berubah, `forOrder()` membuat sesi baru dengan kunci baru. Kunci yang sama dengan isi berbeda ditolak (`ValidationException`). `forOrder()` lalu mencoba nomor percobaan berikutnya.
- `expires_in` minimal 600 detik. Namun saat pelanggan memilih metode, sisa waktu sesi harus minimal 10 menit untuk virtual account dan 15 menit untuk QRIS. Pakai nilai yang longgar, misalnya 3600.
- Jika muncul `CoolPay\Exception\ConflictException`, permintaan pertama dengan kunci yang sama masih diproses. Coba lagi beberapa detik kemudian dengan idempotency key yang **sama**.
- Daftar error lengkap, utilitas `Money`, `Phone`, dan `CheckoutItems`, serta rute API lain ada di README coolpay-php.

## Tombol bayar

Pasang `@coolpayScripts` sekali di layout (biasanya di `<head>`), lalu komponen tombol di halaman pesanan:

```blade
<head>
    ...
    @coolpayScripts
</head>
```

```blade
<x-coolpay::pay-button :token="$token" :success-url="route('orders.show', $order)" />

{{-- Teks dan atribut sendiri --}}
<x-coolpay::pay-button :token="$token" :success-url="route('orders.show', $order)" class="btn btn-primary">
    Bayar sekarang
</x-coolpay::pay-button>
```

Tombol membuka popup CoolPay. Setelah pembayaran berhasil, tombol membuka `success-url` begitu pelanggan menutup popup, atau paling lambat setelah `redirect-delay` milidetik (bawaan 10000). Tanpa `success-url`, halaman dimuat ulang.

**`onSuccess` di browser bukan bukti pembayaran.** Siapa pun bisa memanggil JavaScript di halamannya sendiri. Halaman `success-url` harus menampilkan status pesanan dari database Anda. Status itu hanya boleh diubah oleh callback yang tanda tangannya valid (lihat bagian berikut). Jika callback belum tiba, tampilkan "Menunggu konfirmasi" dan muat ulang status beberapa detik sekali.

Tombol juga memicu event DOM yang bisa Anda dengarkan: `coolpay:success`, `coolpay:error`, dan `coolpay:close` (isi event ada di `event.detail`).

```js
document.addEventListener('coolpay:error', (event) => console.log(event.detail.code));
```

Untuk mengubah tampilan tombol, publish view-nya: `php artisan vendor:publish --tag=coolpay-views`.

## Menerima callback

Paket mendaftarkan `POST /coolpay/callback` (nama rute `coolpay.callback`) di luar grup middleware `web`, jadi rute ini tidak butuh token CSRF. Untuk setiap callback, paket melakukan ini:

1. Memeriksa tanda tangan `X-CoolPay-Signature` atas body mentah permintaan, dengan `COOLPAY_CALLBACK_SECRET` dan `COOLPAY_CALLBACK_SECRET_OTHER_MODE`. Jika tidak ada yang cocok, paket membalas 401. Jika body rusak, paket membalas 400.
2. Mengabaikan callback yang sah tetapi tidak boleh menyentuh pesanan. Paket mencatatnya di log dan membalas 200 dengan `{"received":true,"ignored":...}`, tanpa memicu event. Yang diabaikan:
   - callback dari mode yang tidak sedang dipakai (`other_mode`),
   - callback yang field `sandbox`-nya tidak sesuai dengan secret yang menandatanganinya (`mode_mismatch`).

   Pembayaran live yang diabaikan karena aplikasi memakai kunci sandbox dicatat sebagai peringatan yang menyebut `reference`-nya, supaya bisa Anda periksa.
3. Memicu event sesuai `event`: `payment.succeeded` menjadi `PaymentSucceeded`, `payment.failed` menjadi `PaymentFailed`, `payment.expired` menjadi `PaymentExpired`.
4. Membalas 200. Event yang tidak dikenal juga dibalas 200 tanpa memicu apa pun.

Mode aplikasi mengikuti `COOLPAY_SECRET_KEY` (`cp_test_sk_` sandbox, `cp_live_sk_` live). Balasan 500 hanya muncul jika:

- `COOLPAY_CALLBACK_SECRET` belum diisi, tidak diawali `cp_test_whsec_`/`cp_live_whsec_`, atau berisi spasi di tengahnya, atau
- listener Anda melempar exception.

Untuk dua kasus ini, CoolPay memang perlu mengirim ulang callback setelah masalahnya diperbaiki. Spasi atau baris baru di awal dan akhir secret diabaikan.

Ketiga event itu turunan `CoolPay\Laravel\Events\CallbackReceived`. Isi callback ada di `$event->payload`, dengan method bantu `reference()`, `status()`, `merchantRef()`, `amount()`, dan `isSandbox()`.

**Satu URL callback untuk semua pembayaran akun.** Selain pembayaran sesi checkout, URL callback akun Anda juga menerima:

- pembayaran lewat link pembayaran (ada `payment_link_id` dan `payment_link_code`),
- pembayaran ke kode bayar terbuka (`payment_type` bernilai `open`, dengan `parent_reference`),
- transaksi langsung lewat API.

Paket memicu event untuk semuanya. Jika aplikasi Anda hanya membuat sesi checkout, abaikan dua jenis pertama (cukup `return` dari listener). Cocokkan pembayaran dengan `merchant_ref`, `amount`, dan sesi yang Anda simpan untuk pesanan itu, seperti contoh di bawah.

`PaymentFailed` dan `PaymentExpired` berlaku untuk satu **tagihan** (`reference`), bukan untuk seluruh pesanan. Dalam sesi yang sama pelanggan bisa memilih metode lain dan membayar tagihan baru. Tagihan sesi lama pun tetap bisa dibayar sampai `expires_at` sesi itu. Karena itu:

- Anggap pesanan masih menunggu pembayaran sampai semua sesinya berakhir.
- Jangan membatalkan pesanan atau mengembalikan stok hanya karena satu tagihan gagal atau kedaluwarsa. Batalkan hanya jika `CheckoutSessions::allEnded()` bernilai `true` dan tidak ada sesi yang diketahui sudah dibayar (lihat [Membuat sesi checkout](#membuat-sesi-checkout)).
- Tetap terima `PaymentSucceeded` yang datang terlambat.

**Batas waktu callback.** CoolPay menunggu balasan paling lama 10 detik. Lewat dari itu, pengiriman dianggap gagal, dikirim ulang, dan menahan callback lain di antrean akun Anda. Jadi listener harus cepat:

- Taruh pekerjaan yang lambat (email, PDF, panggilan ke layanan lain) di listener yang memakai `ShouldQueue`. Listener itu berjalan di antrean setelah CoolPay menerima balasan 200.
- Jangan memanggil API CoolPay di dalam rute callback atau listener yang berjalan langsung. Putuskan dari isi callback dan data yang sudah Anda simpan.
- Jika listener memakai lock database atau cache, jangan menunggunya lebih dari beberapa detik.

Rute bawaan paket tidak memanggil API apa pun dan tidak memakai lock. Rute ini hanya memeriksa tanda tangan, membaca dan menulis penanda di cache, lalu memicu event.

```php
namespace App\Listeners;

use App\Models\Order;
use CoolPay\Laravel\Events\PaymentSucceeded;

class MarkOrderPaid
{
    public function handle(PaymentSucceeded $event): void
    {
        // Pembayaran dari link pembayaran dan kode bayar terbuka di akun yang sama bukan pesanan checkout ini.
        if (isset($event->payload['payment_link_id']) || ($event->payload['payment_type'] ?? null) === 'open') {
            return;
        }

        $order = Order::where('number', $event->merchantRef())->first();
        $stored = $order?->coolpay_session;
        $mode = $event->isSandbox() ? 'sandbox' : 'live';
        if ($order === null || $stored === null || ($stored['mode'] ?? null) !== $mode) {
            return; // pesanan tidak dikenal atau tidak punya sesi CoolPay di mode ini
        }
        if ($event->amount() !== $order->total) {
            // Nominal berbeda: jangan tandai lunas, tetapi beri tahu staf (sekali per reference).
            $order->notes()->firstOrCreate(['text' => 'Pembayaran CoolPay ' . $event->reference() . ' Rp ' . $event->amount() . ' tidak cocok, periksa manual']);

            return;
        }

        // Ubah hanya jika belum lunas, dalam satu query, supaya aman jika callback datang dua kali.
        // Pesanan yang sudah dibatalkan pun tetap dicatat karena uangnya sudah masuk.
        Order::whereKey($order->id)
            ->where('status', '!=', 'paid')
            ->update(['status' => 'paid', 'coolpay_reference' => $event->reference()]);
    }
}
```

Contoh listener untuk tagihan gagal atau kedaluwarsa. Listener ini hanya mencatat, tidak membatalkan pesanan:

```php
namespace App\Listeners;

use App\Models\Order;
use CoolPay\Laravel\CheckoutSessions;
use CoolPay\Laravel\Events\PaymentExpired;
use CoolPay\Laravel\Events\PaymentFailed;

class NoteBillEnded
{
    public function __construct(private CheckoutSessions $sessions)
    {
    }

    public function handle(PaymentFailed|PaymentExpired $event): void
    {
        $order = Order::where('number', $event->merchantRef())->first();
        if ($order === null || $order->status === 'paid') {
            return;
        }

        // Satu tagihan berakhir. Pelanggan masih bisa membayar dengan metode lain atau sesi lain.
        $order->notes()->create(['text' => 'Tagihan ' . $event->reference() . ' ' . $event->status()]);

        // Jangan batalkan pesanan atau kembalikan stok di sini. Pembatalan dilakukan oleh tugas terjadwal Anda,
        // hanya jika $this->sessions->allEnded($order->coolpay_session) bernilai true dan tidak ada sesi yang sudah dibayar.
    }
}
```

Laravel menemukan listener di `app/Listeners` secara otomatis. Jika penemuan otomatis dimatikan, daftarkan dengan `Event::listen(PaymentSucceeded::class, MarkOrderPaid::class)` di `AppServiceProvider::boot()`.

### Callback ganda

CoolPay mengirim ulang callback jika server Anda tidak membalas 2xx. Anda juga bisa mengirim ulang dari Dashboard. Paket mengingat pasangan (reference, status) di cache selama `COOLPAY_CALLBACK_DEDUPE_TTL`, jadi callback yang sama tidak memicu listener dua kali. Balasannya tetap 200 dengan `{"received":true,"duplicate":true}`.

Cara kerjanya:

- Pasangan itu baru dicatat sudah ditangani **setelah** semua listener selesai tanpa error.
- Selama listener berjalan, pengiriman kedua untuk callback yang sama dibalas 503 (`{"error":"busy"}`, paling lama 60 detik), supaya CoolPay mencobanya lagi nanti.
- Jika listener melempar exception, balasannya 500, dan percobaan ulang dari CoolPay memicu listener lagi.
- Jika proses mati di tengah listener (fatal error, timeout, `exit`), percobaan ulang setelah 60 detik juga memicu listener lagi.

Dengan begitu, pembayaran yang belum tercatat di aplikasi Anda tidak pernah dianggap callback ganda. Akibatnya, listener bisa dipanggil lebih dari sekali untuk pembayaran yang sama.

Penanda ini hanya lapisan pertama. Listener **tetap harus idempoten**, yaitu aman jika dijalankan ulang, misalnya dengan `update ... where status != 'paid'` seperti contoh di atas, atau kolom `coolpay_reference` yang unik. Alasannya:

- cache bisa dikosongkan,
- store `array` tidak menyimpan apa pun antar permintaan,
- satu pesanan bisa punya beberapa tagihan (`reference`) jika pelanggan berganti metode.

Pakai store cache yang tahan lama (`file`, `database`, atau `redis`), dan ubah status pesanan dengan syarat seperti contoh di atas.

Paket tidak memicu `PaymentFailed` atau `PaymentExpired` untuk `reference` yang sudah tercatat `PAID` di cache (selama `COOLPAY_CALLBACK_DEDUPE_TTL`). Balasannya `{"received":true,"ignored":"already_paid"}`. Kedua event itu tetap bisa datang untuk tagihan **lain** dari pesanan yang sama (pelanggan berganti metode), atau setelah cache dikosongkan. Jadi listener Anda tetap harus mengabaikan keduanya jika pesanan sudah lunas.

Listener yang memakai `ShouldQueue` berjalan setelah CoolPay menerima balasan 200. Jika gagal, antrean Laravel yang mengulangnya, bukan CoolPay.

### Rute callback sendiri

Matikan rute bawaan dengan `COOLPAY_CALLBACK_ENABLED=false`, lalu pakai middleware `coolpay.signature`. Isi callback yang sudah diperiksa ada di atribut permintaan `coolpay_callback`:

```php
use Illuminate\Http\Request;

Route::post('/webhooks/coolpay', function (Request $request) {
    $payload = $request->attributes->get('coolpay_callback');
    // ... proses $payload, lalu balas 200
    return response()->json(['received' => true]);
})->middleware('coolpay.signature');
```

Middleware ini memeriksa tanda tangan dan mode seperti rute bawaan:

- Callback mode lain dibalas 200 dan tidak sampai ke rute Anda.
- `merchant_code` yang berbeda hanya dicatat.
- Mode callback ada di atribut `coolpay_callback_mode`.

Middleware ini tidak mencegah callback ganda dan tidak menyaring `FAILED`/`EXPIRED` setelah `PAID`. Itu tugas Anda. Jika rute ada di `routes/web.php`, kecualikan dari CSRF di `bootstrap/app.php`:

```php
->withMiddleware(function (Middleware $middleware) {
    $middleware->validateCsrfTokens(except: ['webhooks/coolpay']);
})
```

## Pengujian dengan kunci sandbox

1. Isi `.env` dengan kunci sandbox (`cp_test_sk_...` dan `cp_test_whsec_...`), lalu pastikan `php artisan coolpay:check` berhasil.
2. Server Anda harus bisa dijangkau dari internet agar callback sampai. Untuk tes lokal, pakai tunnel (misalnya `cloudflared` atau `ngrok`) dan isi URL tunnel itu sebagai URL callback di Dashboard.
3. Buat pesanan, klik tombol bayar, lalu pilih QRIS atau Virtual Account. Popup menampilkan "Pembayaran uji".
4. Bayar di Dashboard CoolPay, menu **Integrasi**, tab **Sandbox**, kotak **Simulator pembayaran**. Tempel nomor VA atau isi QR (tombol **Salin isi QR** di popup), klik **Cari**, lalu **Bayar**.
5. Popup berubah menjadi "Lunas". CoolPay mengirim callback, dan listener Anda menandai pesanan lunas.

Di tes aplikasi Anda, kirim callback yang ditandatangani dengan callback secret sandbox:

```php
use CoolPay\Laravel\Events\PaymentSucceeded;
use CoolPay\Webhook;
use Illuminate\Support\Facades\Event;

public function test_paid_callback_marks_the_order_paid(): void
{
    config(['coolpay.callback_secret' => 'cp_test_whsec_uji']);
    $body = json_encode([
        'event' => 'payment.succeeded', 'reference' => 'TEST-0001', 'merchant_ref' => 'ORDER-1',
        'amount' => 75000, 'status' => 'PAID', 'method' => 'QRIS', 'sandbox' => true,
    ]);

    $this->call('POST', '/coolpay/callback', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_COOLPAY_SIGNATURE' => Webhook::computeSignature($body, 'cp_test_whsec_uji'),
    ], $body)->assertOk();

    // atau Event::fake([PaymentSucceeded::class]) lalu Event::assertDispatched(...)
}
```

Untuk tes tanpa jaringan, daftarkan transport palsu (fake) yang mengimplementasikan `CoolPay\Http\TransportInterface` di container. Lakukan ini sebelum `Client` pertama dibuat: `$this->app->instance(TransportInterface::class, $fake)`.

## Pakai AI?

Coding dengan asisten AI seperti Claude Code, Codex, Cursor, Gemini CLI, atau GitHub Copilot? Pasang skill CoolPay di folder proyek Anda. Skill ini menuntun AI memasang paket ini dengan benar: API key tetap di server, callback diperiksa, dan hasilnya diuji di sandbox.

```bash
npx skills add cool-payment/skills
```

Panduan lengkap: [coolpay.id/docs/ai-coding](https://coolpay.id/docs/ai-coding).

## Pengembangan

```bash
composer install
vendor/bin/phpunit
```

Tes end-to-end (Playwright) ada di `e2e/`. Tes ini membayar pesanan toko demo lewat popup asli dan simulator Dashboard. Karena itu butuh toko Laravel yang berjalan dan stack CoolPay sandbox atau lokal:

```bash
cd e2e
npm install
COOLPAY_ENV_FILE=/path/ke/merchant.env SHOP_URL=http://localhost:8084 npx playwright test
```

## Lisensi

MIT. Lihat [LICENSE](LICENSE).
