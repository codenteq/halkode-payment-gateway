<?php

namespace Webkul\Halkode\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Webkul\Halkode\Payment\Halkode;

class InstallmentController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct(
        protected CommissionRateController $commission,
        protected Halkode $halkode
    ) {
        //
    }

    /**
     * Get token to verify the merchant.
     */
    public function getToken(): string
    {
        return $this->commission->getToken();
    }

    /**
     * Installment payment information.
     */
    public function index(Request $request): array
    {
        $validated = $request->validate([
            'credit_card' => ['required', 'string', 'min:6', 'max:19'],
            'amount'      => ['required', 'numeric', 'gt:0'],
        ]);

        $amount = (float) $validated['amount'];

        try {
            $token = $this->getToken();
            $commissionRates = $this->commission->index();

            $response = Http::timeout(20)
                ->withToken($token)
                ->acceptJson()
                ->post($this->halkode->getPaymentUrl().'/api/getpos', [
                    'merchant_key'  => $this->halkode->getMerchantKey(),
                    'credit_card'   => preg_replace('/\D+/', '', $validated['credit_card']),
                    'amount'        => number_format($amount, 2, '.', ''),
                    'currency_code' => 'TRY',
                ]);
        } catch (\Throwable $e) {
            report($e);

            return [];
        }

        $data = $response->successful() ? $response->json('data') : null;

        if (! is_array($data)) {
            logger()->warning('Halkode getpos response invalid', [
                'status' => $response->status(),
            ]);

            return [];
        }

        $installments = [];

        foreach ($data as $item) {
            if (! is_array($item) || empty($item['installments_number'])) {
                continue;
            }

            $num = (int) $item['installments_number'];

            if ($num <= 0) {
                continue;
            }

            $program = strtolower(trim((string) ($item['card_program'] ?? 'default')));

            $rate = (float) (
                $commissionRates[$num][$program]
                ?? $commissionRates[$num]['default']
                ?? 0
            );

            if ($rate < 0 || $rate >= 1) {
                $rate = 0.0;
            }

            if ($num === 1) {
                $gross = $amount;
                $net = round($gross * (1 - $rate), 2);
            } else {
                $gross = round($amount / (1 - $rate), 2);
                $net = round($gross * (1 - $rate), 2);
            }

            $installments[] = [
                'installments_number' => $num,
                'amount'              => number_format($gross, 2, '.', ''),
                'monthly_amount'      => number_format($gross / $num, 2, '.', ''),
                'merchant_net'        => number_format($net, 2, '.', ''),
                'commission_amount'   => number_format($gross - $net, 2, '.', ''),
                'commission_rate'     => number_format($rate * 100, 2).'%',
                'currency'            => $item['currency_code'] ?? 'TRY',
                'card_program'        => $program,
            ];
        }

        usort($installments, fn ($a, $b) => $a['installments_number'] <=> $b['installments_number']);

        return $installments;
    }
}
