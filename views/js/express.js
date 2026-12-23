/**
 * Express checkout buttons (Apple Pay, Google Pay) on the product page, the cart page, the
 * add-to-cart modal and the top of the checkout page, through commerce-checkout's mountExpressButtons()
 * (no payment logic here). The server (module/pay_com_payments/express) gives the session and prices
 * the sheet; on approval it makes the order first, then the SDK pays. Containers added later (the
 * modal) are mounted as they appear.
 *
 * The checkout page's buttons (placement "checkout", above the shopper's details) pay the cart's
 * session, as the payment form further down does: commerce-checkout puts both on one Pay.com checkout
 * and hands each payment to the side whose button started it. Their order comes from the sheet,
 * never from the checkout's form. The form's script (window.payComCheckoutSession) asks for the
 * cart's session first when it is already asking, so two first requests never make two sessions.
 */
(function () {
  'use strict';

  var config = window.payComExpress;
  var lib = window.PayComCommerceCheckout;
  if (!config || !lib) {
    return;
  }
  var sdk = null;

  function post(action, body) {
    return fetch(config.url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-Pay-Com-Token': config.token },
      body: JSON.stringify(Object.assign({ action: action }, body))
    }).then(function (response) {
      return response.json().catch(function () { return {}; }).then(function (data) {
        if (!response.ok) {
          var error = new Error(data.error || config.i18n.failed);
          error.restart = !!data.restart;
          throw error;
        }
        return data;
      });
    });
  }

  /** The product form's choice: product, quantity and the attribute of each group. */
  function productInput(container) {
    var form = document.getElementById('add-to-cart-or-refresh');
    var input = { id_product: container.getAttribute('data-product'), qty: 1, group: {} };
    if (!form) {
      return input;
    }
    new FormData(form).forEach(function (value, key) {
      var group = /^group\[(\d+)\]$/.exec(key);
      if (key === 'id_product') {
        input.id_product = value;
      } else if (key === 'qty') {
        input.qty = parseInt(value, 10) || 1;
      } else if (group) {
        input.group[group[1]] = value;
      }
    });
    return input;
  }

  function mount(container) {
    container.setAttribute('data-pay-com-mounted', '1');
    var block = container.closest('[data-pay-com-express-block]') || container.parentNode;
    var error = block.querySelector('.pay-com-express-error');
    var terms = block.querySelector('[data-pay-com-express-terms]');
    var placement = container.getAttribute('data-placement');
    var buttons = null;
    var starting = null;
    if (!container.id) {
      container.id = 'pay-com-express-' + Math.random().toString(36).slice(2);
    }

    function show(message) {
      if (error) {
        error.textContent = message || '';
        error.hidden = !message;
      }
    }

    // On the checkout page: the payment form's session request, when one is going.
    function formSession() {
      var get = placement === 'checkout' ? window.payComCheckoutSession : null;
      return Promise.resolve(typeof get === 'function' ? get() : null).catch(function () {
        return null;
      });
    }

    function start() {
      if (!document.body.contains(container)) {
        // Re-rendered (the cart page's refresh): the new container mounts itself.
        if (buttons) {
          buttons.destroy();
          buttons = null;
        }
        return null;
      }
      show('');
      var product = placement === 'product' ? productInput(container) : {};
      starting = formSession()
        .then(function () {
          return Promise.all([post('start', { placement: placement, product: product }), sdk || (sdk = lib.loadPayComSdk(config.sdkUrl))]);
        })
        .then(function (results) {
          var started = results[0];
          if (buttons) {
            buttons.destroy();
          }
          buttons = lib.mountExpressButtons(results[1], {
            sessionId: started.sessionId,
            clientSecret: started.clientSecret,
            container: '#' + container.id,
            locale: config.locale,
            request: started.request,
            quote: started.quote,
            i18n: { noShipping: config.i18n.noShipping, failed: config.i18n.failed, orderFailed: config.i18n.orderFailed },
            shop: {
              quote: function (input) {
                return post('quote', { placement: placement, address: input.address || null, shippingOptionId: input.shippingOptionId || '' });
              },
              placeOrder: function (payer) {
                return post('order', { placement: placement, session_id: started.sessionId, payer: payer, shippingOptionId: (payer.shippingOption && payer.shippingOption.id) || '' })
                  .catch(function (failure) {
                    if (failure.restart) {
                      window.setTimeout(start, 0);
                    }
                    throw failure;
                  });
              }
            },
            blockedReason: function () {
              return terms && !terms.checked ? config.i18n.acceptTerms : null;
            },
            onError: show
          });
          return buttons.ready.then(function (wallets) {
            var label = terms ? terms.closest('label') : null;
            if (label) {
              label.hidden = !wallets.length;
            }
            var or = block.querySelector('.pay-com-express-or');
            if (or) {
              or.hidden = !wallets.length;
            }
          });
        })
        .catch(function () {
          // No buttons (nothing to pay, Pay.com unavailable): the page stays as it is.
          if (buttons) {
            buttons.destroy();
            buttons = null;
          }
        });
      return starting;
    }

    start();
    if (window.prestashop && typeof window.prestashop.on === 'function') {
      if (placement === 'product') {
        window.prestashop.on('updatedProduct', start);
      } else if (placement === 'cart' || placement === 'checkout') {
        window.prestashop.on('updatedCart', start);
      }
    }
    if (placement === 'product') {
      var quantity = document.getElementById('quantity_wanted');
      if (quantity) {
        quantity.addEventListener('change', start);
      }
    }
  }

  function scan() {
    document.querySelectorAll('[data-pay-com-express]:not([data-pay-com-mounted])').forEach(mount);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', scan);
  } else {
    scan();
  }
  // The add-to-cart modal (and a refreshed cart) come later.
  new MutationObserver(function () { scan(); }).observe(document.body, { childList: true, subtree: true });
})();
