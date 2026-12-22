<?php
/* This file just creates some exception types for error handling. IOK 2018-04-18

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


if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}
/**
 * Base exception for Payment API failures and gateway checks. The HTTP
 * response handler sets responsecode on rejected requests. It can be null
 * for transport failures, local checks and rewrapped token errors. Use
 * responsecode for HTTP status, not Exception::getCode(). CDX 2026-12-22
 */
class VippsAPIException extends Exception {
    public $responsecode = null;
}

// WordPress transport errors, missing HTTP status and HTTP 502.
// A transport failure has no HTTP status. A persistent firewall block can
// look like a timeout, and retrying a payment may be unsafe. CDX 2026-12-22
class TemporaryVippsAPIException extends VippsAPIException {
}

// Check the selected merchant, environment and credentials. Token acquisition
// also wraps other non-temporary exceptions here, so the class alone cannot
// establish that the keys are wrong. CDX 2026-12-22
class VippsAPIConfigurationException extends VippsAPIException {
}

// Historical name for HTTP 409 across all endpoints. Interpret the conflict
// in context. For example, an identical image can be reused. CDX 2026-12-22
class VippsAPIDuplicateOrderId extends VippsAPIException {
}

