{**
 * A Pay.com payment option on PrestaShop's payment step. PrestaShop's own "Place order" button
 * submits the picked option's form; views/js/checkout.js takes the submit: PrestaShop places the
 * order first, then the browser pays. The SDK draws Pay.com's form in the containers below.
 *
 * $pay_com_option: "all" (one option with the whole form), "card" (the card's option: saved cards,
 * the card fields, the drop-in on an SDK without them), "other" (the list of the session's methods
 * without an option of their own), or a method of the account ("paypal", "applepay", ...). All of
 * them pay the cart's one session, on one Pay.com checkout: the containers are shared across the
 * options' forms, and picking an option picks its method. A method's own inputs (a BLIK code) have
 * no name and no form owner: neither this form nor PrestaShop ever posts them.
 *}
<form id="{if $pay_com_main}pay-com-payment-form{else}pay-com-payment-form-{$pay_com_option|escape:'html':'UTF-8'}{/if}" class="pay-com-payment" method="post" action="{$pay_com_action|escape:'html':'UTF-8'}" data-form="{$pay_com_form|escape:'html':'UTF-8'}" data-pay-com-method="{$pay_com_option|escape:'html':'UTF-8'}">
  {if $pay_com_main}
    {if $pay_com_cards}
      <fieldset class="pay-com-saved-cards">
        <legend>{l s='Your saved cards' mod='pay_com_payments'}</legend>
        {foreach from=$pay_com_cards item=card}
          <label class="pay-com-saved-card">
            <input type="radio" name="pay_com_saved_card" value="{$card.public_id|escape:'html':'UTF-8'}">
            <span>{$card.brand|escape:'html':'UTF-8'} •••• {$card.last4|escape:'html':'UTF-8'}</span>
            <small>{l s='expires' mod='pay_com_payments'} {$card.exp|escape:'html':'UTF-8'}</small>
          </label>
        {/foreach}
        <label class="pay-com-saved-card">
          <input type="radio" name="pay_com_saved_card" value="" checked>
          <span>{if $pay_com_option == 'card'}{l s='Another card' mod='pay_com_payments'}{else}{l s='Another card or payment method' mod='pay_com_payments'}{/if}</span>
        </label>
      </fieldset>
    {/if}
    <div class="pay-com-new">
      {if $pay_com_option == 'all'}
        <div id="pay-com-methods" class="pay-com-methods"></div>
      {/if}
      {* Each box takes the border, corners, background and height of the theme's own inputs. *}
      <div id="pay-com-card" class="pay-com-card" hidden>
        <label class="pay-com-field"><span>{l s='Card number' mod='pay_com_payments'}</span><div id="pay-com-card-number" class="pay-com-frame"></div><small class="pay-com-field-error" data-pay-com-field-error="number" aria-live="polite"></small></label>
        <div class="pay-com-row">
          <label class="pay-com-field"><span>{l s='Expiry date' mod='pay_com_payments'}</span><div id="pay-com-card-expiry" class="pay-com-frame"></div><small class="pay-com-field-error" data-pay-com-field-error="expiry" aria-live="polite"></small></label>
          <label class="pay-com-field"><span>{l s='Security code' mod='pay_com_payments'}</span><div id="pay-com-card-cvv" class="pay-com-frame"></div><small class="pay-com-field-error" data-pay-com-field-error="cvv" aria-live="polite"></small></label>
        </div>
      </div>
      {if $pay_com_option == 'all'}
        {* The picked wallet's button: it pays instead of Place order. *}
        <div id="pay-com-wallets" class="pay-com-wallets" hidden></div>
      {/if}
      <div id="pay-com-dropin" class="pay-com-dropin"></div>
    </div>
    <p class="pay-com-loading">{l s='Loading the secure payment form…' mod='pay_com_payments'}</p>
  {elseif $pay_com_wallet}
    {* The wallet's button: it pays instead of Place order, with the details entered at checkout. *}
    <div id="pay-com-wallet-{$pay_com_option|escape:'html':'UTF-8'}" class="pay-com-wallet-option"></div>
  {elseif $pay_com_option == 'other'}
    <div id="pay-com-methods" class="pay-com-methods" hidden></div>
  {else}
    <p class="pay-com-method-notice" data-pay-com-notice="{$pay_com_option|escape:'html':'UTF-8'}" hidden></p>
    {* The method's own inputs (a BLIK code, a bank), when it needs any: the script draws them, for the SDK only. *}
    <div id="pay-com-method-fields-{$pay_com_option|escape:'html':'UTF-8'}" class="pay-com-method-fields-box"></div>
  {/if}
  <div class="pay-com-error alert alert-danger" role="alert" hidden></div>
  <noscript><p class="alert alert-warning">{l s='Paying with Pay.com needs JavaScript.' mod='pay_com_payments'}</p></noscript>
</form>
