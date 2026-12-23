{**
 * Express checkout buttons (Apple Pay, Google Pay) on the product page, the cart, the add-to-cart
 * modal and the top of the checkout page (above the shopper's details: the wallet's sheet collects
 * them); views/js/express.js mounts them through commerce-checkout. Nothing shows until a wallet is
 * available.
 *}
<div class="pay-com-express-block" data-pay-com-express-block>
  <div class="pay-com-express" data-pay-com-express data-placement="{$pay_com_express_placement|escape:'html':'UTF-8'}"{if $pay_com_express_product} data-product="{$pay_com_express_product|intval}"{/if}></div>
  {if $pay_com_express_terms}
    <label class="pay-com-express-terms" hidden>
      <input type="checkbox" data-pay-com-express-terms>
      {l s='I agree to the [1]terms of service[/1].' tags=["<a href=\"{$pay_com_express_terms|escape:'html':'UTF-8'}\" target=\"_blank\" rel=\"noopener\">"] mod='pay_com_payments'}
    </label>
  {/if}
  <div class="pay-com-express-error alert alert-danger" role="alert" hidden></div>
  {if $pay_com_express_placement == 'checkout'}
    <p class="pay-com-express-or" hidden>{l s='Or fill in your details below.' mod='pay_com_payments'}</p>
  {/if}
</div>
