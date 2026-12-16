<?php

/**
 * Stop a financial operation when we cannot verify the payment, reconcile its
 * balances or cover the requested amount. Callers can distinguish these cases
 * from a failed API request or an invalid argument. See README.md. CDX 2026-12-16
 */
class VippsAccountingException extends DomainException {}
