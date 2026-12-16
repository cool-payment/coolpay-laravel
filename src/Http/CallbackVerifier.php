<?php

declare(strict_types=1);

namespace CoolPay\Laravel\Http;

use CoolPay\Client;
use CoolPay\Exception\SignatureVerificationException;
use CoolPay\Exception\UnexpectedValueException;
use CoolPay\Webhook;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;

/**
 * Verifies a callback request: the signature on the raw body (against the callback secret and, when set, the
 * other mode's callback secret), the body shape, and the mode. A merchant_code that differs from the configured
 * COOLPAY_MERCHANT_CODE is only logged: the verified signature already proves the callback is for this merchant's
 * secret, so a typo in the setting never drops a payment. Used by the package route and by the coolpay.signature
 * middleware.
 *
 * Answers, by throwing an HttpResponseException:
 * - 500 when COOLPAY_CALLBACK_SECRET is missing or malformed (CoolPay retries). A malformed optional
 *   COOLPAY_CALLBACK_SECRET_OTHER_MODE is logged and left out, so payments of the active mode still verify;
 * - 401 when no configured secret verifies, 400 for a malformed body;
 * - 200 `{"received":true,"ignored":...}` for a verified callback that must not touch an order: one of the mode
 *   the app is not using (`other_mode`), or one whose `sandbox` flag disagrees with the secret that signed it
 *   (`mode_mismatch`). Sandbox and live share one callback URL and one ordered queue, so refusing these would hold
 *   every later callback for about an hour.
 */
final class CallbackVerifier
{
    /** Request attribute that holds the verified payload. */
    public const ATTRIBUTE = 'coolpay_callback';

    /** Request attribute that holds the mode of the verified callback (`sandbox` or `live`). */
    public const MODE_ATTRIBUTE = 'coolpay_callback_mode';

    public function __construct(private readonly Config $config, private readonly LoggerInterface $logger)
    {
    }

    /**
     * @return array<string, mixed> the decoded callback
     *
     * @throws HttpResponseException see the class description
     */
    public function verify(Request $request): array
    {
        $existing = $request->attributes->get(self::ATTRIBUTE);
        if (is_array($existing)) {
            return $existing;
        }

        $secrets = $this->secrets();
        $activeMode = $this->activeMode($secrets[0]);

        $rawBody = $request->getContent();
        $signature = $request->headers->get(Webhook::SIGNATURE_HEADER);
        try {
            $payload = Webhook::constructEvent($rawBody, $signature, $secrets);
        } catch (SignatureVerificationException $e) {
            $this->logger->warning('CoolPay callback refused: ' . $e->getMessage());
            throw new HttpResponseException(new JsonResponse(['error' => 'invalid_signature'], 401));
        } catch (UnexpectedValueException $e) {
            $this->logger->warning('CoolPay callback refused: ' . $e->getMessage());
            throw new HttpResponseException(new JsonResponse(['error' => 'malformed'], 400));
        }

        $mode = (string) Webhook::verify($rawBody, $signature, $secrets);
        $context = ['reference' => $payload['reference'], 'event' => $payload['event'], 'mode' => $mode];
        if ($mode !== $activeMode) {
            if ($mode === Client::MODE_LIVE && $payload['event'] === Webhook::EVENT_PAYMENT_SUCCEEDED) {
                // Real money while the app runs sandbox: make it stand out, so the payment is found and handled.
                $this->logger->warning('CoolPay live payment ' . $payload['reference'] . ' ignored: this app uses the sandbox key. Check it and record it by hand if needed.', $context);
            } else {
                $this->logger->info('CoolPay callback ignored: it belongs to the ' . $mode . ' mode and this app uses the ' . $activeMode . ' key.', $context);
            }
            throw self::ignored('other_mode');
        }
        if (Webhook::eventMode($payload) !== $mode) {
            $this->logger->warning('CoolPay callback ignored: its sandbox flag does not match the ' . $mode . ' callback secret that signed it.', $context);
            throw self::ignored('mode_mismatch');
        }

        $merchantCode = $this->config->get('coolpay.merchant_code');
        if (is_string($merchantCode) && trim($merchantCode) !== '' && ($payload['merchant_code'] ?? null) !== trim($merchantCode)) {
            // Informational only: never drop a verified payment because of this setting.
            $this->logger->warning('CoolPay callback merchant_code does not match COOLPAY_MERCHANT_CODE; the callback is applied anyway. Check the setting.', $context + [
                'merchant_code' => is_scalar($payload['merchant_code'] ?? null) ? (string) $payload['merchant_code'] : null,
            ]);
        }

        $request->attributes->set(self::ATTRIBUTE, $payload);
        $request->attributes->set(self::MODE_ATTRIBUTE, $mode);

        return $payload;
    }

    /**
     * The usable callback secrets, the active mode's first.
     *
     * @return non-empty-list<string>
     */
    private function secrets(): array
    {
        $primary = $this->config->get('coolpay.callback_secret');
        if (!is_string($primary) || trim($primary) === '') {
            $this->logger->error('CoolPay callback refused: COOLPAY_CALLBACK_SECRET is not set.');
            throw self::notConfigured();
        }
        // secretMode() is null for a secret without a mode prefix or with whitespace inside: neither can verify.
        if (Webhook::secretMode($primary) === null) {
            $this->logger->error('CoolPay callback refused: COOLPAY_CALLBACK_SECRET does not start with cp_test_whsec_ or cp_live_whsec_, or has whitespace inside.');
            throw self::notConfigured();
        }
        $secrets = [Webhook::normalizeSecret($primary)];

        $other = $this->config->get('coolpay.callback_secret_other_mode');
        if (is_string($other) && trim($other) !== '') {
            if (Webhook::secretMode($other) === null) {
                // Optional: a broken value must not stop the payments of the active mode. Logged on every callback
                // until fixed; coolpay:check warns too.
                $this->logger->error('CoolPay: COOLPAY_CALLBACK_SECRET_OTHER_MODE does not start with cp_test_whsec_ or cp_live_whsec_, '
                    . 'or has whitespace inside. It is not used: callbacks of the other mode are answered 401 until it is fixed.');
            } else {
                $secrets[] = Webhook::normalizeSecret($other);
            }
        }

        return $secrets;
    }

    /**
     * The mode this app runs in: the mode of COOLPAY_SECRET_KEY, or of COOLPAY_CALLBACK_SECRET when no key is set.
     */
    private function activeMode(string $primarySecret): string
    {
        $key = $this->config->get('coolpay.secret_key');
        if (is_string($key)) {
            $key = trim($key);
            if (str_starts_with($key, 'cp_live_sk_')) {
                return Client::MODE_LIVE;
            }
            if (str_starts_with($key, 'cp_test_sk_')) {
                return Client::MODE_SANDBOX;
            }
        }

        return (string) Webhook::secretMode($primarySecret);
    }

    private static function ignored(string $reason): HttpResponseException
    {
        return new HttpResponseException(new JsonResponse(['received' => true, 'ignored' => $reason]));
    }

    private static function notConfigured(): HttpResponseException
    {
        return new HttpResponseException(new JsonResponse(['error' => 'not_configured'], 500));
    }
}
