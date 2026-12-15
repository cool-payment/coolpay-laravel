# CoolPay untuk Laravel

Paket Laravel resmi untuk menerima pembayaran CoolPay (QRIS dan Virtual Account) di aplikasi Laravel Anda. Paket ini membungkus [coolpay-id/coolpay-php](https://github.com/coolpay-id/coolpay-php) dan menambahkan:

- `CoolPay\Client` di container (singleton) dan facade `CoolPay`.
- Rute callback siap pakai yang memeriksa tanda tangan, lalu memicu event `PaymentSucceeded`, `PaymentFailed`, dan `PaymentExpired`.
- Middleware `coolpay.signature` bila Anda ingin rute callback sendiri.
- Direktif Blade `@coolpayScripts` dan komponen `<x-coolpay::pay-button>` untuk membuka popup pembayaran.
- Perintah `php artisan coolpay:check` untuk memeriksa kunci dan koneksi.

## Kebutuhan

- PHP 8.1 atau lebih baru
- Laravel 10, 11, atau 12
- Akun merchant CoolPay. Kunci API dan rahasia callback ada di Dashboard CoolPay, menu Integrasi.

Laravel 10 dan 11 sudah tidak mendapat perbaikan keamanan dari Laravel, dan Composer versi baru menolak memasang rilis yang punya catatan keamanan terbuka. Untuk aplikasi baru, pakai Laravel 12.

## Instalasi

```bash
composer require coolpay-id/coolpay-laravel
```

Paket terdaftar otomatis (package auto-discovery). Tambahkan kunci ke `.env`:

```dotenv
COOLPAY_SECRET_KEY=cp_test_sk_...
COOLPAY_CALLBACK_SECRET=cp_test_whsec_...
# Opsional: tolak callback yang merchant_code-nya bukan milik Anda
COOLPAY_MERCHANT_CODE=MRC-...
```

Kunci `cp_test_sk_...` adalah kunci sandbox, `cp_live_sk_...` kunci live. Simpan keduanya hanya di `.env`, jangan di kode atau di repositori.

Bila ingin mengubah konfigurasi lain, terbitkan berkasnya:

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
Callback  : secret is set
Route     : POST https://toko-anda.test/coolpay/callback
Methods   : 7 (7 available: va_bca, va_mandiri, va_bni, va_bri, va_permata, va_cimb, qris)

   INFO  CoolPay is reachable and the key works.
```

Perintah ini tidak pernah menampilkan kunci Anda.

## Konfigurasi

| Variabel `.env` | Bawaan | Keterangan |
|---|---|---|
| `COOLPAY_SECRET_KEY` | (wajib) | Kunci rahasia API, `cp_test_sk_...` atau `cp_live_sk_...` |
| `COOLPAY_CALLBACK_SECRET` | (wajib untuk callback) | Rahasia callback, `cp_test_whsec_...` atau `cp_live_whsec_...` |
| `COOLPAY_MERCHANT_CODE` | kosong | Bila diisi, callback dengan `merchant_code` lain ditolak |
| `COOLPAY_API_BASE` | `https://api.coolpay.id` | Alamat Merchant API |
| `COOLPAY_JS_BASE` | `https://coolpay.id` | Asal skrip popup `/v1/coolpay.js` |
| `COOLPAY_TIMEOUT` | `30` | Batas waktu permintaan, detik |
| `COOLPAY_CONNECT_TIMEOUT` | `10` | Batas waktu koneksi, detik |
| `COOLPAY_MAX_RETRIES` | `2` | Percobaan ulang otomatis (0 sampai 10) |
| `COOLPAY_CALLBACK_ENABLED` | `true` | Matikan bila Anda memakai rute callback sendiri |
| `COOLPAY_CALLBACK_PATH` | `/coolpay/callback` | Alamat rute callback |
| `COOLPAY_CALLBACK_DEDUPE_TTL` | `604800` | Berapa detik pasangan (reference, status) diingat, bawaan 7 hari |
| `COOLPAY_CACHE_STORE` | store bawaan | Store cache untuk penanda callback ganda |

Isi URL callback di Dashboard CoolPay, menu Integrasi, dengan alamat lengkap rute ini, misalnya `https://toko-anda.com/coolpay/callback`.

## Membuat sesi checkout

Buat sesi di server, lalu kirim `token`-nya ke halaman. Pakai idempotency key yang stabil untuk pesanan dan nominal yang sama: bila permintaan diulang (muat ulang halaman, jaringan putus, klik ganda), CoolPay mengembalikan sesi yang sama, bukan sesi kedua.

```php
use App\Models\Order;
use CoolPay\Client;
use CoolPay\Util\CheckoutItems;

class CheckoutController extends Controller
{
    public function show(Order $order, Client $coolpay)
    {
        $session = $coolpay->checkoutSessions->create([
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
        ], [
            'idempotency_key' => 'order-' . $order->number . '-' . $order->total,
        ]);

        $order->update(['coolpay_session_id' => $session['id']]);

        return view('checkout', ['order' => $order, 'token' => $session['token']]);
    }
}
```

Lewat facade hasilnya sama: `CoolPay::checkoutSessions()->create([...], [...])`.

Catatan:

- Bila nominal pesanan berubah, pakai idempotency key baru. Kunci yang sama dengan isi berbeda ditolak (`ValidationException`).
- `expires_in` minimal 600 detik, tetapi virtual account butuh sisa waktu sesi minimal 10 menit dan QRIS 15 menit saat pelanggan memilih metode. Pakai nilai yang longgar, misalnya 3600.
- Bila muncul `CoolPay\Exception\ConflictException`, permintaan pertama dengan kunci yang sama masih diproses. Coba lagi beberapa detik kemudian dengan idempotency key yang **sama**.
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

**`onSuccess` di browser bukan bukti pembayaran.** Siapa pun bisa memanggil JavaScript di halamannya sendiri. Halaman `success-url` harus menampilkan status pesanan dari database Anda, yang hanya diubah oleh callback bertanda tangan (lihat bagian berikut). Bila callback belum tiba, tampilkan "Menunggu konfirmasi" dan muat ulang status beberapa detik sekali.

Tombol juga memicu event DOM yang bisa Anda dengarkan: `coolpay:success`, `coolpay:error`, dan `coolpay:close` (isi event ada di `event.detail`).

```js
document.addEventListener('coolpay:error', (event) => console.log(event.detail.code));
```

Untuk mengubah tampilan tombol, terbitkan view-nya: `php artisan vendor:publish --tag=coolpay-views`.

## Menerima callback

Paket mendaftarkan `POST /coolpay/callback` (nama rute `coolpay.callback`) di luar grup middleware `web`, jadi rute ini tidak butuh token CSRF. Untuk setiap callback, paket:

1. memeriksa tanda tangan `X-CoolPay-Signature` atas isi mentah permintaan, lalu menjawab 401 bila tidak cocok;
2. menjawab 400 bila isinya rusak, atau bila `merchant_code` tidak sama dengan `COOLPAY_MERCHANT_CODE` (bila diisi);
3. memicu event sesuai `event`: `payment.succeeded` menjadi `PaymentSucceeded`, `payment.failed` menjadi `PaymentFailed`, `payment.expired` menjadi `PaymentExpired`;
4. menjawab 200. Event yang tidak dikenal juga dijawab 200 tanpa memicu apa pun.

Ketiga event turunan dari `CoolPay\Laravel\Events\CallbackReceived` dan membawa isi callback di `$event->payload`, ditambah pembantu `reference()`, `status()`, `merchantRef()`, `amount()`, dan `isSandbox()`.

```php
namespace App\Listeners;

use App\Models\Order;
use CoolPay\Laravel\Events\PaymentSucceeded;

class MarkOrderPaid
{
    public function handle(PaymentSucceeded $event): void
    {
        $order = Order::where('number', $event->merchantRef())->first();
        if ($order === null || $event->amount() !== $order->total) {
            return; // pesanan tidak dikenal atau nominal berbeda: jangan tandai lunas
        }

        // Ubah hanya bila belum lunas, dalam satu query, supaya aman bila callback datang dua kali.
        Order::whereKey($order->id)
            ->where('status', '!=', 'paid')
            ->update(['status' => 'paid', 'coolpay_reference' => $event->reference()]);
    }
}
```

Laravel 11 dan 12 menemukan listener di `app/Listeners` secara otomatis. Di Laravel 10, daftarkan di `EventServiceProvider`:

```php
protected $listen = [
    \CoolPay\Laravel\Events\PaymentSucceeded::class => [\App\Listeners\MarkOrderPaid::class],
];
```

### Callback ganda

CoolPay mengirim ulang callback bila server Anda tidak menjawab 2xx, dan Anda juga bisa mengirim ulang dari Dashboard. Paket mengingat pasangan (reference, status) di cache selama `COOLPAY_CALLBACK_DEDUPE_TTL`, jadi callback yang sama tidak memicu listener dua kali; jawabannya tetap 200 dengan `{"received":true,"duplicate":true}`. Bila listener melempar exception, jawabannya 500, penanda dilepas, dan percobaan ulang dari CoolPay memicu listener lagi.

Penanda ini hanya lapisan pertama. Listener Anda **tetap harus idempoten** dan tidak boleh menandai pesanan lunas dua kali: cache bisa dikosongkan, store `array` tidak menyimpan apa pun antar permintaan, dan satu pesanan bisa punya beberapa tagihan (`reference`) bila pelanggan berganti metode. Pakai store cache yang tahan lama (`file`, `database`, atau `redis`), dan ubah status pesanan dengan syarat seperti contoh di atas.

`PaymentFailed` atau `PaymentExpired` bisa datang untuk tagihan lama setelah pesanan dibayar dengan tagihan lain. Abaikan keduanya bila pesanan sudah lunas.

Listener yang memakai `ShouldQueue` berjalan setelah CoolPay menerima jawaban 200. Kegagalannya diulang oleh antrean Laravel, bukan oleh CoolPay.

### Rute callback sendiri

Matikan rute bawaan dengan `COOLPAY_CALLBACK_ENABLED=false`, lalu pakai middleware `coolpay.signature`. Isi callback yang sudah diperiksa ada di atribut permintaan `coolpay_callback`:

```php
use Illuminate\Http\Request;

Route::post('/webhooks/coolpay', function (Request $request) {
    $payload = $request->attributes->get('coolpay_callback');
    // ... proses $payload, lalu jawab 200
    return response()->json(['received' => true]);
})->middleware('coolpay.signature');
```

Middleware ini tidak mencegah callback ganda; itu tugas Anda. Bila rute ada di `routes/web.php`, kecualikan dari CSRF. Laravel 11 dan 12, di `bootstrap/app.php`:

```php
->withMiddleware(function (Middleware $middleware) {
    $middleware->validateCsrfTokens(except: ['webhooks/coolpay']);
})
```

Laravel 10: tambahkan `'webhooks/coolpay'` ke `$except` di `app/Http/Middleware/VerifyCsrfToken.php`.

## Pengujian dengan kunci sandbox

1. Isi `.env` dengan kunci sandbox (`cp_test_sk_...` dan `cp_test_whsec_...`) dan pastikan `php artisan coolpay:check` berhasil.
2. Server Anda harus bisa dijangkau dari internet agar callback sampai. Untuk uji lokal, pakai tunnel (misalnya `cloudflared` atau `ngrok`) dan isi URL tunnel itu sebagai URL callback di Dashboard.
3. Buat pesanan, klik tombol bayar, dan pilih QRIS atau Virtual Account. Popup menampilkan "Pembayaran uji".
4. Bayar di Dashboard CoolPay, menu Integrasi, tab Sandbox, kotak "Simulator pembayaran": tempel nomor VA atau isi QR (tombol "Salin isi QR" di popup), klik "Cari", lalu "Bayar".
5. Popup berubah menjadi "Lunas", CoolPay mengirim callback, dan listener Anda menandai pesanan lunas.

Di tes aplikasi Anda, kirim callback bertanda tangan dengan rahasia uji:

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

Untuk tes tanpa jaringan, ikat transport palsu yang mengimplementasikan `CoolPay\Http\TransportInterface` di container: `$this->app->instance(TransportInterface::class, $fake)` sebelum `Client` pertama kali dibuat.

## Pengembangan

```bash
composer install
vendor/bin/phpunit
```

Tes end-to-end (Playwright) ada di `e2e/`. Tes ini membayar pesanan toko demo lewat popup asli dan simulator Dashboard, jadi butuh toko Laravel yang berjalan dan stack CoolPay sandbox atau lokal:

```bash
cd e2e
npm install
COOLPAY_ENV_FILE=/path/ke/merchant.env SHOP_URL=http://localhost:8084 npx playwright test
```

## Lisensi

MIT. Lihat [LICENSE](LICENSE).
