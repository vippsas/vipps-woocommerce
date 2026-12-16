# Persistent notices for failed captures and refunds

Possible feature for later discussion, outside the [operations refactor](payment-operations.md). CDX 2026-12-16

## Why a merchant might miss a failure

A failed capture can move a Completed order to On hold. A failed [refund](../../payment/operations/refunds.md) can leave an order Refunded or Cancelled while the customer is still owed money. Neither status tells the merchant exactly what happened. A temporary admin notice may never reach anyone if an integration changed the status.

## Proposed behaviour

Keep a prominent notice on the order details screen while the issue is unresolved. Identify the operation, amount and currency where known. Distinguish a confirmed rejection from an uncertain outcome after a timeout. In the latter case, ask the merchant to check the payment before retrying.

Consider a small indicator in the orders overview so merchants can find affected orders without opening each one. Avoid a provider lookup for every row.

## Questions for discussion

- What evidence should clear a notice after a successful retry or a capture or refund in the Vipps merchant portal? Could a later synchronization job confirm the intended result for the same payment attempt and amount, including partial operations?
- If the merchant reimburses the customer outside Vipps, the provider balances may never reflect it. How should the merchant record that resolution in Woo?
- How should we distinguish acknowledging a warning from resolving the underlying discrepancy? What history should remain in the order notes?

Leave storage, synchronization and status changes undecided. The notice itself should never initiate another financial operation.
