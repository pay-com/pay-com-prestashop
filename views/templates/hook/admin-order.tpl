{**
 * The Pay.com block on the order page: the payment as the module last saw it, and what the merchant
 * can do with it. Every button posts to the module's back office route with this order's token.
 *}
<div class="card mt-2" id="pay-com-order">
  <div class="card-header"><h3 class="card-header-title">Pay.com</h3></div>
  <div class="card-body">
    <p><strong>{$pay_com.state_label|escape:'html':'UTF-8'}</strong></p>
    {foreach from=$pay_com.refunds item=refund}
      <div class="alert alert-danger">
        {if $refund.failed}
          {l s='The refund of %s failed: the customer did not get the money. Refund it in the Pay.com dashboard.' sprintf=[$refund.amount] mod='pay_com_payments'}
        {else}
          {l s='Pay.com could not confirm the refund of %s. Check the payment in the Pay.com dashboard, and refund it there if it is not refunded.' sprintf=[$refund.amount] mod='pay_com_payments'}
        {/if}
      </div>
    {/foreach}
    <dl class="mb-2">
      <dt>Reference</dt><dd>{$pay_com.reference|escape:'html':'UTF-8'}</dd>
      {if $pay_com.payment}<dt>Payment</dt><dd><code>{$pay_com.payment|escape:'html':'UTF-8'}</code></dd>{/if}
      {if $pay_com.capture}<dt>Captured as</dt><dd><code>{$pay_com.capture|escape:'html':'UTF-8'}</code></dd>{/if}
      <dt>Session</dt><dd><code>{$pay_com.session|escape:'html':'UTF-8'}</code> ({$pay_com.environment|escape:'html':'UTF-8'})</dd>
    </dl>
    {foreach from=$pay_com.actions key=action item=label}
      <form method="post" action="{$pay_com.urls[$action]|escape:'html':'UTF-8'}" class="d-inline-block mb-1">
        <input type="hidden" name="pay_com_token" value="{$pay_com.token|escape:'html':'UTF-8'}">
        <button type="submit" class="btn btn-sm {if $action == 'deny' || $action == 'void'}btn-outline-danger{else}btn-outline-primary{/if}">{$label|escape:'html':'UTF-8'}</button>
      </form>
    {/foreach}
    <p class="text-muted small mt-2">Refunds: create a credit slip (partial or standard refund); its amount is refunded at Pay.com.</p>
  </div>
</div>
