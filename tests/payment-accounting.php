<?php

// Standalone examples from payment/operations/README.md. Amounts are in øre. CDX 2026-12-15
if (PHP_SAPI !== 'cli') exit;
require dirname(__DIR__) . '/payment/operations/VippsAccounting.class.php';

function expect($actual, $expected, string $case): void {
    if ($actual !== $expected) {
        throw new RuntimeException("$case expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function expect_error(string $exception, callable $operation, string $case): void {
    try {
        $operation();
    } catch (Throwable $error) {
        if ($error instanceof $exception) return;
        throw $error;
    }
    throw new RuntimeException("$case expected $exception");
}

// Example 1. A refund never restores the reservation. CDX 2026-12-15
foreach ([
    'authorized' => [0, 0, 0, 30000, 0],
    'two shipped' => [20000, 0, 0, 10000, 20000],
    'partial refund' => [20000, 5000, 0, 10000, 15000],
    'all captured money refunded' => [20000, 20000, 0, 10000, 0],
    'reservation released' => [20000, 20000, 10000, 0, 0],
] as $case => [$captured, $refunded, $cancelled, $reserved, $refundable]) {
    $payment = new VippsAccounting(30000, $captured, $refunded, $cancelled);
    expect($payment->get_remaining_reserved_amount(), $reserved, "$case reserved");
    expect($payment->get_remaining_refundable_amount(), $refundable, "$case refundable");
}

// Example 2. A Woo refund before capture changes our commitment, leaving the reservation intact. CDX 2026-12-15
$payment = new VippsAccounting(30000, 0, 0, 0);
$split = VippsAccounting::calculate_refund(10000, $payment->get_remaining_capturable_amount(30000, 0), 0);
expect($split, ['noncapturable' => 10000, 'refund' => 0], 'refund before capture');
expect($payment->get_remaining_capturable_amount(30000, $split['noncapturable']), 20000, 'reduced capture');
expect($payment->get_remaining_reserved_amount(), 30000, 'reservation before capture');
foreach ([0, 10000] as $cancelled) {
    $payment = new VippsAccounting(30000, 20000, 0, $cancelled);
    expect($payment->get_remaining_capturable_amount(30000, 10000), 0, 'capture finished');
    expect($payment->get_remaining_reserved_amount(), 10000 - $cancelled, 'surplus reservation');
}

// Example 3. Release the extra øre only after capture. CDX 2026-12-15
$payment = new VippsAccounting(6038, 0, 0, 0);
expect($payment->get_remaining_capturable_amount(6037, 0), 6037, 'Woo total');
$payment = new VippsAccounting(6038, 6037, 0, 0);
expect($payment->get_remaining_capturable_amount(6037, 0), 0, 'rounding surplus excluded');
expect($payment->get_remaining_reserved_amount(), 1, 'one øre left to release');
$payment = new VippsAccounting(6038, 6037, 0, 1);
expect($payment->get_remaining_reserved_amount(), 0, 'rounding surplus released');
expect($payment->get_remaining_refundable_amount(), 6037, 'captured funds still refundable');

// Example 4. The order contains a single line of chairs. CDX 2026-12-15
foreach ([30000 => 0, 40000 => 10000] as $total => $outstanding) {
    $payment = new VippsAccounting($total, 20000, 0, 0);
    $split = VippsAccounting::calculate_refund(10000, $payment->get_remaining_capturable_amount($total, 0), 20000);
    expect($split, ['noncapturable' => 10000, 'refund' => 0], 'one chair returned');
    expect($payment->get_remaining_capturable_amount($total, $split['noncapturable']), $outstanding, 'backorder capture');
}
expect(VippsAccounting::calculate_refund(15000, 10000, 20000),
    ['noncapturable' => 10000, 'refund' => 5000], 'mixed refund');
$payment = new VippsAccounting(30000, 20000, 5000, 0);
expect($payment->get_remaining_capturable_amount(30000, 10000), 0, 'refunded funds stay captured');
expect(VippsAccounting::calculate_refund(15000, 0, $payment->get_remaining_refundable_amount()),
    ['noncapturable' => 0, 'refund' => 15000], 'refund remaining captured funds');

foreach ([-1, '1', 1.5, null, false] as $invalid) {
    expect_error(InvalidArgumentException::class, fn() => new VippsAccounting(100, $invalid, 0, 0), 'invalid amount');
}
expect_error(VippsAccountingException::class, fn() => new VippsAccounting(100, 101, 0, 0), 'overcapture');
expect_error(VippsAccountingException::class, fn() => new VippsAccounting(100, 80, 0, 21), 'excess cancellation');
expect_error(VippsAccountingException::class, fn() => new VippsAccounting(100, 80, 81, 0), 'excess provider refund');
expect_error(VippsAccountingException::class, fn() => $payment->get_remaining_capturable_amount(30001, 0), 'short reservation');
expect_error(VippsAccountingException::class, fn() => $payment->get_remaining_capturable_amount(30000, 10001), 'excess withheld');
expect_error(VippsAccountingException::class, fn() => VippsAccounting::calculate_refund(15001, 0, 15000), 'excess second refund');

echo "Payment accounting checks passed.\n";
