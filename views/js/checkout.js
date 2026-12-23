/**
 * Pay.com on PrestaShop's payment step, order first:
 *
 * 1. Once the payment step is open (or a Pay.com option is picked), the page asks
 *    module/pay_com_payments/session for the cart's session and mounts Pay.com on it: secure card
 *    fields with the shop's own list of the session's methods (commerce-checkout mountPaymentFields, the
 *    default "Payment form"), or the Universal drop-in (without its own button) on SDKs without
 *    card fields or with the drop-in setting.
 * 2. PrestaShop's own "Place order" button (terms accepted, cart still orderable) submits the
 *    picked option's form. This script takes the submit: module/pay_com_payments/place runs
 *    PrestaShop's validateOrder() (the order is created in "Awaiting Pay.com payment", nothing is
 *    charged) and ties the session to the order's exact total.
 * 3. Only then does the browser pay (commerce-checkout payForOrder), and it goes to the return URL, where
 *    the server reads the payment from Pay.com and decides. A method that leaves for the provider's
 *    site takes the whole page; the provider sends the shopper back to the return URL.
 *
 * Each method as a payment option of its own ("Payment methods at checkout", the default with card
 * fields): the module gives PrestaShop the card's option, one per method of the Pay.com account
 * and "Other payment methods". They all pay the same session on one Pay.com checkout, whose
 * containers are spread over the options' forms (commerce-checkout `separate`): picking an option picks
 * its method (form.select()). An option shows only when the session offers its method
 * (availablePaymentMethods() and offeredOptions()); a wallet's, only when its button renders in
 * this browser. When the picked option's method isn't offered, the card's option is picked.
 *
 * Apple Pay and Google Pay ("Offer Apple Pay and Google Pay as payment methods"): options of their
 * own, or rows of the list in the one-option layout. While one is picked, its own button pays
 * instead of Place order (a wallet's sheet opens only inside the tap on its button), which hides;
 * it places the order from the checkout's details first, through the SDK's beforePay, after the
 * terms check. The server refuses a wallet's order from Place order.
 *
 * A method's own inputs (a BLIK code, a bank, from the SDK's definitions): commerce-checkout draws them
 * in the method's option (#pay-com-method-fields-<type>), or under the list for the methods of
 * "Other payment methods" and of the one-option layout. Place order checks them (form.validate(),
 * which payForOrder() asks before placeOrder), so an empty or wrong code stops before
 * module/pay_com_payments/place makes an order. Their values go to the SDK only: the inputs have
 * no name and no form owner, so neither PrestaShop's submit nor this script's posts carry them.
 *
 * A declined payment keeps the order: pressing Place order again pays the same order. Express
 * buttons at the top of the checkout page (express.js) pay the same session; their order comes
 * from the wallet's sheet. Card data never reaches this page.
 */
(function () {
  'use strict';

  var config = window.payComCheckout;
  var lib = window.PayComCommerceCheckout;
  if (!config || !lib) {
    return;
  }

  var CARD = 'card';
  // The one option that holds the whole form.
  var ALL = 'all';
  var OTHER = lib.OTHER_METHODS || 'other';
  var WALLETS = ['applepay', 'googlepay'];
  var WALLET_NAMES = { applepay: 'Apple Pay', googlepay: 'Google Pay' };
  var useFields = config.form === 'fields';
  var separate = useFields && config.layout === 'separate';
  // Switched off by the merchant: never shown, not even under "Other payment methods".
  var off = Array.isArray(config.methodsOff) ? config.methodsOff : [];

  var state = {
    mounting: null,
    form: null,
    pay: null,
    sessionId: null,
    // The cart's session request: express buttons on this page wait for it (window.payComCheckoutSession).
    sessionRequest: null,
    // The order placed from this page: paid again after a declined attempt.
    placed: null,
    placing: null,
    source: null,
    buttonOrder: null,
    // The method picked in the card fields' list, and the one to pick again after a re-render.
    method: { type: '', name: '', wallet: false },
    lastMethod: '',
    // What the session offers, for the options to show; per session.
    availability: { sessionId: null, request: null }
  };

  function forms() {
    return Array.prototype.slice.call(document.querySelectorAll('form.pay-com-payment'));
  }

  function mainForm() {
    return document.getElementById('pay-com-payment-form');
  }

  // "card", "paypal", "applepay", OTHER, or ALL.
  function typeOf(form) {
    return form.getAttribute('data-pay-com-method') || ALL;
  }

  function formOf(type) {
    return forms().filter(function (form) {
      return typeOf(form) === type;
    })[0] || null;
  }

  // The radio of the payment option a form belongs to (PrestaShop's "payment-option-N").
  function radioOf(form) {
    var holder = form.closest('.js-payment-option-form, [id^="pay-with-"]');
    var id = holder && holder.id ? holder.id.replace(/^pay-with-/, '').replace(/-form$/, '') : '';

    return id ? document.getElementById(id) : null;
  }

  // The option's row in the list of payment options (Classic and Hummingbird: "<radio id>-container").
  function rowOf(form) {
    var radio = radioOf(form);

    return radio ? document.getElementById(radio.id + '-container') : null;
  }

  function selectedForm() {
    return forms().filter(function (form) {
      var radio = radioOf(form);

      return Boolean(radio && radio.checked);
    })[0] || null;
  }

  function selected() {
    return selectedForm() !== null;
  }

  // The method the picked option pays; '' when it is another module's.
  function selectedType() {
    var form = selectedForm();

    return form ? typeOf(form) : '';
  }

  // The methods with an option of their own, and those switched off (which show nowhere).
  function ownTypes() {
    return forms().map(typeOf).filter(function (type) {
      return type !== OTHER && type !== ALL;
    }).concat(off.filter(function (type) {
      return type !== OTHER;
    }));
  }

  function paymentStepOpen() {
    var step = document.getElementById('checkout-payment-step');

    return Boolean(step && step.classList.contains('js-current-step'));
  }

  function savedCard() {
    var type = selectedType();
    if (type !== CARD && type !== ALL) {
      // Saved cards are the card option's.
      return '';
    }
    var picked = document.querySelector('#pay-com-payment-form input[name="pay_com_saved_card"]:checked');

    return picked ? picked.value : '';
  }

  // The method the form pays: the picked option's, or the list's pick; '' for the drop-in (its own list).
  function payingMethod() {
    return state.form && state.form.kind === 'fields' && typeof state.form.method === 'function' ? state.form.method() : '';
  }

  function post(url, data) {
    return fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-Pay-Com-Token': config.token, 'X-Requested-With': 'XMLHttpRequest' },
      body: JSON.stringify(data || {})
    }).then(function (response) {
      return response.json().catch(function () {
        return {};
      }).then(function (body) {
        if (!response.ok) {
          throw new Error(body.error || config.i18n.failed);
        }

        return body;
      });
    });
  }

  function errorBoxes() {
    return Array.prototype.slice.call(document.querySelectorAll('form.pay-com-payment .pay-com-error'));
  }

  function showError(message) {
    clearError();
    var form = selectedForm() || mainForm();
    var box = form ? form.querySelector('.pay-com-error') : null;
    if (box) {
      box.textContent = message || config.i18n.failed;
      box.hidden = false;
      box.scrollIntoView({ block: 'center', behavior: 'smooth' });
    }
  }

  function clearError() {
    errorBoxes().forEach(function (box) {
      box.hidden = true;
      box.textContent = '';
    });
  }

  function loaded() {
    document.querySelectorAll('form.pay-com-payment .pay-com-loading').forEach(function (loading) {
      loading.hidden = true;
    });
  }

  function enableConfirm() {
    document.querySelectorAll('#payment-confirmation button, .js-payment-confirmation button').forEach(function (button) {
      button.classList.remove('disabled');
      button.removeAttribute('disabled');
    });
  }

  function termsAccepted() {
    var boxes = document.querySelectorAll('#conditions-to-approve input[type="checkbox"], .js-conditions-to-approve input[type="checkbox"]');

    return Array.prototype.every.call(boxes, function (box) {
      return box.checked;
    });
  }

  // While a wallet is picked (its option, or its row of the list), its button pays: Place order hides.
  function walletPicked() {
    if (separate) {
      return WALLETS.indexOf(selectedType()) !== -1;
    }

    return useFields && selectedType() === ALL && state.method.wallet;
  }

  function walletMessage() {
    var name = state.method.wallet ? state.method.name : (WALLET_NAMES[selectedType()] || '');

    return config.i18n.walletButton.replace('{name}', name);
  }

  function showWalletPicked() {
    document.body.classList.toggle('pay-com-wallet-picked', walletPicked());
  }

  // The form pays what the picked option pays.
  function selectPicked() {
    var type = selectedType();
    if (separate && state.form && typeof state.form.select === 'function' && type !== '' && type !== ALL) {
      state.form.select(type);
    }
    showWalletPicked();
  }

  // Until the session says what it offers, only the card's option shows.
  function hideOptionsUntilKnown() {
    if (!separate || state.availability.sessionId !== null) {
      return;
    }
    forms().forEach(function (form) {
      var row = rowOf(form);
      if (row && typeOf(form) !== CARD) {
        row.classList.add('pay-com-unavailable');
      }
    });
  }

  function available(pay, session) {
    if (state.availability.sessionId !== session.sessionId) {
      var request = lib.availablePaymentMethods(pay, {
        sessionId: session.sessionId,
        clientSecret: session.clientSecret,
        locale: config.locale,
        logos: config.logos,
        wallets: config.walletsInList && session.total ? { total: String(session.total), label: config.label || undefined } : undefined
      }).catch(function () {
        return null;
      });
      state.availability = { sessionId: session.sessionId, request: request };
    }

    return state.availability.request;
  }

  // Show the options whose method the session offers and hide the rest (commerce-checkout
  // offeredOptions()). null: only the drop-in can pay, and the card's option holds it all.
  function showOptions(methods) {
    var offered = lib.offeredOptions(methods, ownTypes());
    forms().forEach(function (form) {
      var type = typeOf(form);
      if (type === CARD || type === ALL) {
        return;
      }
      var row = rowOf(form);
      if (row) {
        row.classList.toggle('pay-com-unavailable', !offered.types.has(type));
      }
      var method = offered.methods.get(type);
      var notice = form.querySelector('[data-pay-com-notice]');
      if (notice) {
        var leaves = Boolean(method && method.leaves);
        notice.textContent = leaves ? config.i18n.redirectNotice.replace('{name}', method.name) : '';
        notice.hidden = !leaves;
      }
    });
    // The picked option's method isn't offered: the card's option is picked instead.
    var picked = selectedForm();
    if (picked && typeOf(picked) !== CARD && typeOf(picked) !== ALL && !offered.types.has(typeOf(picked))) {
      var card = formOf(CARD);
      var radio = card ? radioOf(card) : null;
      if (radio) {
        radio.click();
      }
    }
    selectPicked();
  }

  function fetchSession() {
    state.sessionRequest = post(config.sessionUrl);

    return state.sessionRequest;
  }

  // The express buttons at the top of the page wait for this script's session request, if any.
  window.payComCheckoutSession = function () {
    return state.sessionRequest;
  };

  function mount() {
    if (state.mounting || !forms().length) {
      return state.mounting;
    }
    state.mounting = Promise.all([fetchSession(), lib.loadPayComSdk(config.sdkUrl)]).then(function (results) {
      state.pay = results[1];

      return show(results[1], results[0]);
    }).catch(function (error) {
      state.mounting = null;
      loaded();
      showError(error && error.message ? error.message : config.i18n.unavailable);
    });

    return state.mounting;
  }

  function clear() {
    ['pay-com-dropin', 'pay-com-wallets', 'pay-com-methods', 'pay-com-card-number', 'pay-com-card-expiry', 'pay-com-card-cvv'].forEach(function (id) {
      var element = document.getElementById(id);
      if (element) {
        element.innerHTML = '';
      }
    });
    document.querySelectorAll('.pay-com-wallet-option, .pay-com-method-fields-box').forEach(function (element) {
      element.innerHTML = '';
    });
  }

  /**
   * The theme's own text input, for the card inputs to look the same (commerce-checkout copies its text
   * style into the frames and its border, corners, background and height onto their boxes). The
   * checkout's other inputs are in steps hidden on the payment step, so a sample of the theme's
   * input class (.form-control, Classic's and Hummingbird's) sits out of sight in the payment step.
   */
  function styleSample() {
    if (!document.getElementById('pay-com-style-sample')) {
      var sample = document.createElement('input');
      sample.type = 'text';
      sample.id = 'pay-com-style-sample';
      sample.className = 'form-control';
      sample.tabIndex = -1;
      sample.setAttribute('aria-hidden', 'true');
      sample.style.cssText = 'position:absolute;left:-10000px;top:0;width:12rem;visibility:hidden;pointer-events:none;';
      (document.getElementById('checkout-payment-step') || document.body).appendChild(sample);
    }

    return '#pay-com-style-sample';
  }

  function fieldOptions(session) {
    var fields = {
      inputs: { number: '#pay-com-card-number', expiry: '#pay-com-card-expiry', cvv: '#pay-com-card-cvv' },
      card: '#pay-com-card',
      methods: '#pay-com-methods',
      dropIn: '#pay-com-dropin',
      inheritStyleFrom: styleSample(),
      // The rows of the list show their method's logo.
      logos: config.logos,
      // The picked option's method, or the shopper's pick before the form rendered again.
      initialMethod: (separate ? selectedType() : '') || state.lastMethod || undefined,
      onMethodChange: function (method) {
        state.method = method;
        state.lastMethod = method.type;
        showWalletPicked();
      },
      cardholderName: function () {
        return config.cardholder || '';
      },
      messages: {
        card: config.i18n.card,
        redirectNotice: config.i18n.redirectNotice,
        number: config.i18n.cardNumber,
        expiry: config.i18n.cardExpiry,
        cvv: config.i18n.cardCvc,
        walletButton: config.i18n.walletButton,
        fieldRequired: config.i18n.fieldRequired,
        fieldInvalid: config.i18n.fieldInvalid,
        fieldTooShort: config.i18n.fieldTooShort,
        fieldTooLong: config.i18n.fieldTooLong,
        fieldTooSmall: config.i18n.fieldTooSmall,
        fieldTooLarge: config.i18n.fieldTooLarge,
        fieldChoose: config.i18n.fieldChoose,
        checkFields: config.i18n.checkFields
      },
      // A method's own inputs (a BLIK code, a bank): in its own option's form, or under the list.
      // Classic's and Hummingbird's input classes (each theme ignores the other's).
      methodFieldsFor: function (type) {
        return '#pay-com-method-fields-' + type;
      },
      methodFieldClasses: { input: 'form-control', select: 'form-control form-control-select form-select' },
      prefill: function () {
        return config.prefill || {};
      }
    };
    if (separate) {
      fields.separate = ownTypes();
    }
    if (config.walletsInList && session.total) {
      // The session charges this total: the sheet shows it, and the payment must match.
      fields.wallets = { container: '#pay-com-wallets', total: String(session.total), label: config.label || undefined, inList: true };
      if (separate) {
        // Each wallet's button in its own option.
        fields.wallets.containerFor = function (type) {
          return '#pay-com-wallet-' + type;
        };
      }
    }

    return fields;
  }

  function show(pay, session) {
    var options = {
      sessionId: session.sessionId,
      clientSecret: session.clientSecret,
      container: '#pay-com-dropin',
      locale: config.locale,
      saveCard: session.saveCard || 'off',
      // Wallet and APM buttons (inside the drop-in, or the wallets' own) place and tie the order first.
      beforePay: lib.createBeforePay(function () {
        return placeForButton();
      }, function (message) {
        showError(message);
      }),
      onButtonOutcome: function (outcome) {
        if (outcome.status !== 'failed' && state.buttonOrder) {
          window.location.assign(state.buttonOrder.returnUrl);
        } else if (outcome.status === 'failed') {
          showError(outcome.message);
          enableConfirm();
        }
      }
    };

    clear();
    clearError();
    state.sessionId = session.sessionId;
    state.method = { type: '', name: '', wallet: false };
    if (!useFields) {
      state.form = lib.mountUniversalForm(pay, options);
      loaded();
      showWalletPicked();

      return Promise.resolve(state.form);
    }
    var fields = fieldOptions(session);
    Object.keys(fields).forEach(function (key) {
      options[key] = fields[key];
    });

    return lib.mountPaymentFields(pay, options).then(function (form) {
      if (state.sessionId !== session.sessionId) {
        // A newer session was shown meanwhile: that one wins.
        return form;
      }
      state.form = form;
      loaded();
      if (separate) {
        var asked = form.kind === 'fields' ? available(pay, session) : Promise.resolve(null);
        asked.then(function (methods) {
          if (state.form === form) {
            showOptions(methods);
          }
        });
      }
      selectPicked();

      return form;
    });
  }

  /** The order, placed once from this page, tied to the shown session. */
  function placeAndAttach(fromButton) {
    if (state.placing) {
      return state.placing;
    }
    var placing = post(config.placeUrl, {
      session_id: state.sessionId || '',
      saved_card: savedCard(),
      order_id: state.placed ? state.placed.orderId : '',
      // What the order's payment names; a wallet's order comes only from its own button.
      method: payingMethod(),
      button: fromButton ? '1' : ''
    }).then(function (answer) {
      if (answer.paid) {
        // An earlier attempt of this cart was paid after all.
        window.location.assign(answer.redirect);

        return new Promise(function () {});
      }
      if (answer.remount) {
        state.placed = { orderId: answer.orderId };
        show(state.pay, { sessionId: answer.sessionId, clientSecret: answer.clientSecret, saveCard: answer.saveCard, total: answer.total });
        throw new Error(answer.message);
      }
      state.placed = { orderId: answer.orderId, returnUrl: answer.returnUrl };
      state.source = answer.source || null;

      return { orderId: answer.orderId, returnUrl: answer.returnUrl, source: answer.source };
    });
    state.placing = placing;
    placing.then(function () {
      state.placing = null;
    }, function () {
      state.placing = null;
    });

    return placing;
  }

  function placeForButton() {
    if (!termsAccepted()) {
      return Promise.reject(new Error(config.i18n.acceptTerms));
    }

    return placeAndAttach(true).then(function (order) {
      state.buttonOrder = order;

      return order;
    });
  }

  /** Place order: PrestaShop places the order, the server ties the session, then the browser pays. */
  function pay() {
    if (!state.form) {
      showError(config.i18n.unavailable);
      enableConfirm();

      return;
    }
    clearError();
    selectPicked();
    if (walletPicked()) {
      // Place order was hidden: the wallet's own button pays.
      showError(walletMessage());
      enableConfirm();

      return;
    }
    var form = state.form;
    lib.payForOrder({
      // A saved card pays on the order's session; anything else is what the form shows.
      form: {
        submit: function () {
          return state.source && form.withSource ? form.withSource(state.source).submit() : form.submit();
        },
        // Asked before placeOrder: a method's own inputs left empty or wrong (a BLIK code) stop
        // here, with their errors shown, before PrestaShop has an order. A saved card needs none.
        validate: function () {
          return savedCard() === '' && typeof form.validate === 'function' ? form.validate() : { valid: true };
        }
      },
      placeOrder: function () {
        return placeAndAttach(false);
      }
    }).then(function (result) {
      if (result.status !== 'redirected') {
        showError(result.message);
        enableConfirm();
      }
    });
  }

  function onSubmit(event) {
    if (event.target && event.target.classList && event.target.classList.contains('pay-com-payment')) {
      event.preventDefault();
      pay();
    }
  }

  // PrestaShop submits the picked option's form with jQuery once its own checks passed.
  if (window.jQuery) {
    window.jQuery(document).on('submit', 'form.pay-com-payment', function (event) {
      event.preventDefault();
      pay();
    });
  } else {
    document.addEventListener('submit', onSubmit, true);
  }

  // Once this page placed an order, Place order pays it again directly: PrestaShop's own check
  // would see the ordered cart and send the shopper to an empty cart.
  document.addEventListener('click', function (event) {
    var button = event.target && event.target.closest ? event.target.closest('#payment-confirmation button, .js-payment-confirmation button') : null;
    if (!button || !state.placed || !selected()) {
      return;
    }
    event.preventDefault();
    event.stopImmediatePropagation();
    if (!termsAccepted()) {
      showError(config.i18n.acceptTerms);

      return;
    }
    pay();
  }, true);

  function maybeMount() {
    if (selected() || paymentStepOpen()) {
      mount();
    }
  }

  document.addEventListener('change', function (event) {
    if (event.target && event.target.name === 'payment-option') {
      maybeMount();
      selectPicked();
    }
    if (event.target && event.target.name === 'pay_com_saved_card') {
      var newCard = document.querySelector('#pay-com-payment-form .pay-com-new');
      if (newCard) {
        newCard.hidden = event.target.value !== '';
      }
    }
  });

  function start() {
    hideOptionsUntilKnown();
    showWalletPicked();
    maybeMount();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
}());
