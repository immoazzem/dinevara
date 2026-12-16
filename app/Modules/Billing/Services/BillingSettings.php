<?php

namespace App\Modules\Billing\Services;

use App\Modules\Tenancy\TenantSettings;

/**
 * Tenant billing configuration (spec section 9): VAT rate/mode and
 * service charge are tenant settings, snapshotted onto every invoice.
 * Rates are integer basis points (500 = 5%).
 */
class BillingSettings
{
    public function __construct(private readonly TenantSettings $settings) {}

    public function vatRateBp(): int
    {
        return (int) $this->settings->get('billing.vat_rate_bp', 500);
    }

    public function vatMode(): string
    {
        $mode = (string) $this->settings->get('billing.vat_mode', 'exclusive');

        return in_array($mode, ['exclusive', 'inclusive'], true) ? $mode : 'exclusive';
    }

    public function serviceChargeBp(): int
    {
        return (int) $this->settings->get('billing.service_charge_bp', 0);
    }

    public function receiptFooter(): ?string
    {
        $footer = $this->settings->get('billing.receipt_footer');

        return is_string($footer) ? $footer : null;
    }
}
