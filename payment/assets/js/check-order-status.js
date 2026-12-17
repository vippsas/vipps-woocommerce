/*

This file is part of the plugin Pay with Vipps and MobilePay for WooCommerce
Copyright (c) 2019 WP-Hosting AS

MIT License

Copyright (c) 2019 WP-Hosting AS

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
*/

jQuery(document).ready(function () {
 const start = Date.now();
 const data = jQuery("#vippsdata").serialize();

 // The return poll normally resolves payment. If Woo is still waiting, space
 // checks further apart and only schedule another after a response. CDX 2026-12-17
 function scheduleCheck() {
   const elapsed = Date.now() - start;
   const delay = elapsed < 15000 ? 3000 : elapsed < 60000 ? 5000 : 10000;
   setTimeout(checkStatus, delay);
 }

 function checkStatus()  {
   jQuery.ajax(VippsConfig['vippsajaxurl'], {
    "method": "POST",
    "data":data,
    "cache":false,
    "dataType": "json",
    "error": function (xhr, statustext, error) {
       console.log("Error checking order status " + statustext + " " + error);
       var errorhandler = function (statustext, error) { 
                           jQuery("#waiting").hide();
                           jQuery("#success").hide();
                           jQuery("#failure").hide();
                           jQuery("#error").show();
                          };

       if (typeof wp !== 'undefined' && typeof wp.hooks !== 'undefined') {
         errorhandler = wp.hooks.applyFilters('vippsStatusCheckErrorHandler', errorhandler);
       }
       return errorhandler(statustext, error); 
      },

    "success": function (result, statustext, xhr) {
     if (result["status"] == "waiting") {
       scheduleCheck();
     } else if (result["status"] == "ok") {
       console.log("Success result");
       setTimeout(function () {
         var next = jQuery("#continueToThankYou").attr("href");
         console.log("Redirecting to  " +next );
         window.location.href = next;
       }, 500);
      jQuery("#waiting").hide();
       jQuery("#success").show(); 
       jQuery("#failure").hide();
       jQuery("#error").hide();
     } else if (result["status"]=="failed") {
       console.log("Failure result");

       const orderStatus = result['order_status'] ?? '';

       // If provided, continue to custom 'order failed' page IOK 2018-12-04
       var next = jQuery("#continueToOrderFailed").attr("href");
       if (next != '') {
          setTimeout(function () {
             window.location.href = next;
          }, 500);
       }

       // Fallback redirect on failed status, unless already redirected above.
       // added gw return url as a fallback here so we can separate redirect on status
       // 'failed' vs 'cancelled', but still prioritize #continueToOrderFailed because it comes from a filter. LP 2026-03-27
       if ('failed' === orderStatus) {
         const fallbackRedirect = jQuery("#continueToOrderFailedFallback").attr("href");
         if (fallbackRedirect != '') {
            setTimeout(function () {
               console.log("Redirecting to", fallbackRedirect);
               window.location.href = fallbackRedirect;
            }, 500);
         }
       }

      jQuery("#waiting").hide();
       jQuery("#success").hide(); 
       jQuery("#failure").show();
       jQuery("#error").hide();
     } else {
       console.log("Error result %j",result);
       var errorhandler = function (statustext, error) { 
                           jQuery("#waiting").hide();
                           jQuery("#success").hide();
                           jQuery("#failure").hide();
                           jQuery("#error").show();
                          };

       if (typeof wp !== 'undefined' && typeof wp.hooks !== 'undefined') {
         errorhandler = wp.hooks.applyFilters('vippsStatusCheckErrorHandler', errorhandler);
       }
       return errorhandler("Unknown result from WooCommerce", result);
     }
    },
    "timeout": 0
   });
 }

 scheduleCheck();
});
