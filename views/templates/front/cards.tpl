{**
 * My account > Saved cards: the customer's Pay.com cards (brand, last four, expiry; never their
 * Pay.com id), Delete, and Add a card (views/js/cards.js mounts Pay.com's form on a setup session).
 *}
{extends file='customer/page.tpl'}

{block name='page_title'}
  {l s='Saved cards' mod='pay_com_payments'}
{/block}

{block name='page_content'}
  <section class="pay-com-cards" id="pay-com-cards">
    {if $pay_com_cards}
      <ul class="list-unstyled">
        {foreach from=$pay_com_cards item=card}
          <li class="pay-com-card-row" data-card="{$card.public_id|escape:'html':'UTF-8'}">
            <strong>{$card.brand|escape:'html':'UTF-8'} •••• {$card.last4|escape:'html':'UTF-8'}</strong>
            <span class="text-muted">{l s='expires' mod='pay_com_payments'} {$card.exp|escape:'html':'UTF-8'}</span>
            <button type="button" class="btn btn-link pay-com-delete" data-card="{$card.public_id|escape:'html':'UTF-8'}">{l s='Delete' mod='pay_com_payments'}</button>
          </li>
        {/foreach}
      </ul>
    {else}
      <p>
        {l s='You have no saved cards yet.' mod='pay_com_payments'}
        {if $pay_com_can_add && $pay_com_save_when_paying}
          {l s='Choose to save your card when you pay, or add one below.' mod='pay_com_payments'}
        {elseif $pay_com_can_add}
          {l s='Add one below to pay with it on your next orders.' mod='pay_com_payments'}
        {/if}
      </p>
    {/if}
    {if $pay_com_can_add}
      <h2 class="h4 mt-3">{l s='Add a card' mod='pay_com_payments'}</h2>
      <p class="text-muted">{l s='Nothing is charged: the card is saved for your next orders.' mod='pay_com_payments'}</p>
      <div id="pay-com-add-card"></div>
      <div class="pay-com-error alert alert-danger" role="alert" hidden></div>
      <button type="button" class="btn btn-primary" id="pay-com-save-card" disabled>{l s='Save card' mod='pay_com_payments'}</button>
    {/if}
  </section>
{/block}
