/**
 * My account > Saved cards: Delete, and Add a card. Add a card mounts Pay.com's drop-in on the
 * customer's setup session (commerce-checkout mountUniversalForm); Save card has the drop-in save it
 * (nothing is charged), then the module keeps it, reading the setup session from Pay.com.
 */
(function () {
  'use strict';

  var config = window.payComCards;
  var lib = window.PayComCommerceCheckout;
  if (!config || !lib) {
    return;
  }

  function post(action, data) {
    var body = new URLSearchParams(data || {});
    body.set('action', action);

    return fetch(config.url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'X-Pay-Com-Token': config.token, 'X-Requested-With': 'XMLHttpRequest' },
      body: body
    }).then(function (response) {
      return response.json().catch(function () {
        return {};
      }).then(function (answer) {
        if (!response.ok) {
          throw new Error(answer.error || config.i18n.failed);
        }

        return answer;
      });
    });
  }

  document.addEventListener('click', function (event) {
    var button = event.target && event.target.closest ? event.target.closest('.pay-com-delete') : null;
    if (!button || !window.confirm(config.i18n.confirmDelete)) {
      return;
    }
    button.disabled = true;
    post('delete', { card: button.getAttribute('data-card') }).then(function () {
      var row = button.closest('.pay-com-card-row');
      if (row) {
        row.remove();
      }
    }).catch(function () {
      button.disabled = false;
    });
  });

  var container = document.getElementById('pay-com-add-card');
  var save = document.getElementById('pay-com-save-card');
  var notice = document.querySelector('#pay-com-cards .pay-com-error');
  if (!container || !save) {
    return;
  }
  var form = null;
  var sessionId = null;
  var saving = false;

  function showError(message) {
    notice.textContent = message || config.i18n.failed;
    notice.hidden = false;
  }

  Promise.all([post('setup'), lib.loadPayComSdk(config.sdkUrl)]).then(function (results) {
    sessionId = results[0].sessionId;
    form = lib.mountUniversalForm(results[1], {
      sessionId: results[0].sessionId,
      clientSecret: results[0].clientSecret,
      container: '#pay-com-add-card',
      locale: config.locale,
      // A setup session saves the card: no "save card" checkbox.
      saveCard: 'off'
    });
    save.disabled = false;
  }).catch(function (error) {
    showError(error.message || config.i18n.unavailable);
  });

  save.addEventListener('click', function () {
    if (!form || saving) {
      return;
    }
    saving = true;
    save.disabled = true;
    notice.hidden = true;
    form.submit().then(function (outcome) {
      if (outcome.status === 'failed') {
        throw new Error(outcome.message);
      }

      return post('save', { session_id: sessionId });
    }).then(function () {
      window.location.reload();
    }).catch(function (error) {
      saving = false;
      save.disabled = false;
      showError(error.message);
    });
  });
}());
