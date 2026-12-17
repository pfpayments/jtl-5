{* Shown on the plugin's own pages when there is a payment to explain but no order
   confirmation page left to show it on. Rendered in place of a redirect, so the
   message is the first thing on the page instead of an alert below the fold.
   The plugin block in layout/index.tpl brings no container of its own, unlike the
   other link types, so the page has to center itself - the heading included, which
   the layout has already written above this template. *}
<style>
    #content .index-heading-wrapper h1 {
        text-align: center;
    }
</style>

<div class="container postfinancecheckout-payment-status">
    <div class="row justify-content-center">
        <div class="col-12 col-md-10 col-lg-8 text-center my-4">
            <div class="alert alert-info" role="alert">
                <i class="fas fa-info-circle"></i>
                {$postfinancecheckoutPaymentStatusMessage}
            </div>

            <a class="btn btn-primary" href="{$postfinancecheckoutPaymentStatusUrl}">
                {lang key='continueShopping' section='checkout'}
            </a>
        </div>
    </div>
</div>
