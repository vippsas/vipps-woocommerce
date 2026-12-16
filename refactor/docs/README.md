# Vipps MobilePay API references

Downloaded on 2026-12-16 from the OpenAPI links in the official API references. These are unmodified snapshots for the refactor. The plugin does not load them.

| API | Local specification | Upstream YAML | Accounting schema |
| --- | --- | --- | --- |
| [ePayment](https://developer.vippsmobilepay.com/api/epayment/) | [1.8.5](epayment.yaml) | [Download](https://developer.vippsmobilepay.com/redocusaurus/epayment-swagger-id.yaml) | [Aggregate](epayment.yaml#L1192-L1208) requires all four amounts. |
| [Hosted Checkout](https://developer.vippsmobilepay.com/api/checkout/) | [v3](checkout.yaml) | [Download](https://developer.vippsmobilepay.com/redocusaurus/checkout-swagger-id.yaml) | [TransactionAggregate](checkout.yaml#L2637-L2660) allows individual amounts to be absent or null. |

The [operations module](../../payment/operations/README.md) refreshes balances using ePayment for wallet and card orders. The [payment lifecycle](../../payment/lifecycle/README.md) still handles Checkout sessions and supplies compatibility defaults for missing amounts.
