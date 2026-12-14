# Remove direct jQuery dependencies from checkout scripts

Follow up after the classic checkout and pay-for-order refactor has passed browser testing.

## Goal

Implement checkout behavior with native DOM, event, and request APIs. Keep compatibility with WooCommerce's classic jQuery hooks and with integrations that use our published jQuery events. Load the jQuery compatibility code where those contracts are needed.

## Plan

1. Inventory the direct jQuery calls and WordPress script dependencies in the Payment checkout entry, the shared classic controller, and the related Express event code. Identify which events and request behaviors come from WooCommerce or are used by integrations.
2. Convert code we own, such as button switching, notice rendering, and form interactions, to native DOM APIs. Convert the two `$.ajax()` paths separately. Preserve form serialization for classic checkout and the existing JSON, headers, and error handling for the pay-for-order Store API request. A failed or ambiguous response must still prevent an automatic second submission.
3. Adapt WooCommerce's classic events at the boundary. Keep the synchronous handling of `checkout_place_order_*`, the refresh handling around `updated_checkout`, and the behavior of checkout error notifications. Keep the existing jQuery event names and payloads for Express integrations where applicable. Verify that native and jQuery listeners together cannot trigger duplicate work.
4. Remove `jquery` from the dependencies of scripts that have been converted. Declare it on any compatibility entry that needs it and verify that a page using that entry still gets the required load order. Preserve existing script handles and `filemtime()` sources unless a change is discussed and agreed.

## Verify

- Exercise native checkout code with jQuery absent. Confirm that the classic compatibility entry still works on supported WooCommerce versions.
- Test classic checkout with wallet and another payment method, including a checkout fragment refresh. Verify one order submission, normal validation, and recovery from errors and ambiguous responses.
- Test wallet pay-for-order on a shop whose main checkout uses Blocks. Verify the existing-order Store API request, guest access, and Recurring's subscription payment-method change.
- Test existing Express listeners with jQuery present and native listeners with jQuery absent. Check event names, payloads, and single delivery to each integration.
