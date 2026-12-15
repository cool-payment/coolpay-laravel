<?php

declare(strict_types=1);

namespace CoolPay\Laravel\Http;

use CoolPay\Exception\SignatureVerificationException;
use CoolPay\Exception\UnexpectedValueException;
use CoolPay\Webhook;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;

/**
 * Verifies a callback request: the signature on the raw body, the body shape, and optionally the
 * merchant code. Used by the package route and by the coolpay.signature middleware.
 */
final class CallbackVerifier
{
    /** Request attribute that holds the verified payload. */
    public const ATTRIBUTE = 'coolpay_callback';

    public function __construct(private readonly Config $config, private readonly LoggerInterface $logger)
    {
    }

    /**
     * @return array<string, mixed> the decoded callback
     *
     * @throws HttpResponseException 500 without a callback secret, 401 for a bad signature, 400 for a malformed body
     */
    public function verify(Request $request): array
    {
        $existing = $request->attributes->get(self::ATTRIBUTE);
        if (is_array($existing)) {
            return $existing;
        }

        $secret = $this->config->get('coolpay.callback_secret');
        if (!is_string($secret) || $secret === '') {
            $this->logger->error('CoolPay callback refused: COOLPAY_CALLBACK_SECRET is not set.');
            throw new HttpResponseException(new JsonResponse(['error' => 'not_configured'], 500));
        }

        try {
            $payload = Webhook::constructEvent($request->getContent(), $request->headers->get(Webhook::SIGNATURE_HEADER), $secret);
        } catch (SignatureVerificationException $e) {
            $this->logger->warning('CoolPay callback refused: ' . $e->getMessage());
            throw new HttpResponseException(new JsonResponse(['error' => 'invalid_signature'], 401));
        } catch (UnexpectedValueException $e) {
            $this->logger->warning('CoolPay callback refused: ' . $e->getMessage());
            throw new HttpResponseException(new JsonResponse(['error' => 'malformed'], 400));
        }

        $merchantCode = $this->config->get('coolpay.merchant_code');
        if (is_string($merchantCode) && $merchantCode !== '' && ($payload['merchant_code'] ?? null) !== $merchantCode) {
            $this->logger->warning('CoolPay callback refused: merchant_code does not match COOLPAY_MERCHANT_CODE.', [
                'reference' => $payload['reference'],
            ]);
            throw new HttpResponseException(new JsonResponse(['error' => 'merchant_mismatch'], 400));
        }

        $request->attributes->set(self::ATTRIBUTE, $payload);

        return $payload;
    }
}
