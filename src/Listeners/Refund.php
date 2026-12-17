<?php

namespace Webkul\Halkode\Listeners;

use Illuminate\Support\Facades\Http;
use Webkul\Halkode\Http\Controllers\CommissionRateController;
use Webkul\Halkode\Payment\Halkode;

class Refund
{
    /**
     * Create a new listener instance.
     *
     * @return void
     */
    public function __construct(
        protected Halkode $halkode,
        protected CommissionRateController $commissionRateController
    ) {
        //
    }

    /**
     * After refund is created.
     */
    public function afterCreated(\Webkul\Sales\Contracts\Refund $refund): void
    {
        $this->refundOrder($refund);
    }

    /**
     * Get token to verify the merchant.
     */
    public function getToken(): string
    {
        return $this->commissionRateController->getToken();
    }

    /**
     * Process refund via Halk Öde API.
     */
    public function refundOrder(\Webkul\Sales\Contracts\Refund $refund): void
    {
        $order = $refund->order;

        if (! $order || $order->payment?->method !== 'halkode') {
            return;
        }

        if ($refund->total_qty <= 0) {
            return;
        }

        $additional = $order->payment->additional;

        if (is_string($additional)) {
            $additional = json_decode($additional, true);
        }

        $invoiceId = is_array($additional) ? ($additional['invoice_id'] ?? null) : null;

        if (empty($invoiceId)) {
            logger()->warning('Halkode refund skipped: missing invoice_id', ['order_id' => $order->id]);

            return;
        }

        try {
            $token = $this->getToken();

            $response = Http::timeout(20)
                ->withToken($token)
                ->acceptJson()
                ->post($this->halkode->getPaymentUrl().'/api/refund', [
                    'merchant_key' => $this->halkode->getMerchantKey(),
                    'invoice_id'   => $invoiceId,
                    'amount'       => number_format((float) $refund->grand_total, 2, '.', ''),
                ]);

            logger()->info('Halkode Refund Response', [
                'order_id' => $order->id,
                'status'   => $response->status(),
                'body'     => $response->json() ?? $response->body(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
