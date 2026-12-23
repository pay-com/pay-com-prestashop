{**
 * Order confirmation: what the Pay.com payment of this order is, as the server decided it.
 *}
<section class="pay-com-payment-return">
  {if $pay_com_state == 'paid' || $pay_com_state == 'authorized'}
    <p>{l s='Your payment was received. Thank you!' mod='pay_com_payments'}</p>
  {elseif $pay_com_state == 'in_progress'}
    <p>{l s='Your payment is still being processed. You don\'t need to pay again; we\'ll confirm your order when it clears.' mod='pay_com_payments'}</p>
  {elseif $pay_com_state == 'processing'}
    <p>{l s='Your payment is being processed by your bank. We will confirm your order by email once it clears.' mod='pay_com_payments'}</p>
  {elseif $pay_com_state == 'review'}
    <p>{l s='We received your payment and are checking it. We will be in touch about your order.' mod='pay_com_payments'}</p>
  {else}
    <p>{l s='We have not received your payment yet. If you paid, your confirmation will follow by email.' mod='pay_com_payments'}</p>
  {/if}
  <p>{l s='Order reference:' mod='pay_com_payments'} <strong>{$pay_com_reference|escape:'html':'UTF-8'}</strong></p>
</section>
