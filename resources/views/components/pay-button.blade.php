{{--
    <x-coolpay::pay-button :token="$token" success-url="{{ route('orders.show', $order) }}" />

    Opens the CoolPay popup with a checkout session token. Needs @coolpayScripts on the page.
    After a payment the button goes to success-url (or reloads the page) once the buyer closes the
    popup, or after redirect-delay milliseconds. A browser event is not proof of payment: the
    success page must show the status your server got from the signed callback.

    The button also fires DOM events on itself: coolpay:success, coolpay:error, coolpay:close
    (event.detail holds the popup's event).
--}}
@props([
    'token',
    'successUrl' => null,
    'redirectDelay' => 10000,
])
<button type="button" {{ $attributes->merge(['class' => 'coolpay-pay-button']) }} data-coolpay-token="{{ $token }}" @if ($successUrl !== null && $successUrl !== '') data-coolpay-success-url="{{ $successUrl }}" @endif data-coolpay-redirect-delay="{{ (int) $redirectDelay }}">{{ $slot->isEmpty() ? 'Bayar dengan CoolPay' : $slot }}</button>
@once
<script>
(function () {
  'use strict';
  if (window.__coolpayLaravelButton) return;
  window.__coolpayLaravelButton = true;

  function popupOpen() {
    return document.querySelector('iframe[title="Pembayaran CoolPay"]') !== null;
  }

  function safeUrl(value) {
    if (!value) return null;
    try {
      var url = new URL(value, window.location.href);
      return url.protocol === 'http:' || url.protocol === 'https:' ? url.href : null;
    } catch (e) {
      return null;
    }
  }

  function fire(button, name, detail) {
    button.dispatchEvent(new CustomEvent('coolpay:' + name, { bubbles: true, detail: detail || null }));
  }

  function leave(button) {
    if (button.__coolpayLeaving) return;
    button.__coolpayLeaving = true;
    var target = safeUrl(button.getAttribute('data-coolpay-success-url'));
    var limit = parseInt(button.getAttribute('data-coolpay-redirect-delay'), 10);
    if (!(limit >= 0)) limit = 10000;
    var waited = 0;
    var timer = window.setInterval(function () {
      waited += 250;
      if (!popupOpen() || waited >= limit) {
        window.clearInterval(timer);
        if (target) window.location.assign(target);
        else window.location.reload();
      }
    }, 250);
  }

  document.addEventListener('click', function (event) {
    var button = event.target && event.target.closest ? event.target.closest('[data-coolpay-token]') : null;
    if (!button || button.__coolpayLeaving) return;
    event.preventDefault();
    if (!window.CoolPay || typeof window.CoolPay.pay !== 'function') {
      console.error('CoolPay: add @@coolpayScripts to the page before the pay button.');
      fire(button, 'error', { code: 'script_missing', message: 'Pembayaran tidak bisa dibuka. Muat ulang halaman.' });
      return;
    }
    window.CoolPay.pay(button.getAttribute('data-coolpay-token'), {
      onSuccess: function (detail) {
        fire(button, 'success', detail);
        leave(button);
      },
      onError: function (detail) {
        fire(button, 'error', detail);
        if (detail && detail.code === 'checkout_session_closed' && detail.status === 'completed') leave(button);
      },
      onClose: function () {
        fire(button, 'close', null);
      }
    });
  });
})();
</script>
@endonce
