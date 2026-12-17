<?php

namespace Webkul\Halkode\Http\Controllers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Webkul\Halkode\Payment\Halkode;

class CommissionRateController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct(
        protected Halkode $halkode
    ) {
        //
    }

    /**
     * Get token to verify the merchant.
     */
    public function getToken(): string
    {
        $cacheKey = 'halkode_token_'.md5(
            ($this->halkode->isSandbox() ? 'sandbox:' : 'live:')
            .(string) $this->halkode->getApplicationKey()
            .':'.(string) $this->halkode->getMerchantKey()
        );

        $cached = Cache::get($cacheKey);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $response = Http::timeout(20)->post($this->halkode->getPaymentUrl().'/api/token', [
            'app_id'     => $this->halkode->getApplicationKey(),
            'app_secret' => $this->halkode->getAppSecret(),
        ]);

        $token = $response->successful() ? $response->json('data.token') : null;

        if (! is_string($token) || $token === '') {
            logger()->error('Halkode token request failed', [
                'status' => $response->status(),
                'body'   => $response->body(),
            ]);

            throw new RuntimeException('Unable to authenticate with Halkode API.');
        }

        Cache::put($cacheKey, $token, 3500);

        return $token;
    }

    /**
     * Get merchant commissions information.
     */
    public function index(): array
    {
        try {
            $token = $this->getToken();

            $response = Http::timeout(20)
                ->withToken($token)
                ->acceptJson()
                ->post($this->halkode->getPaymentUrl().'/api/commissions', [
                    'merchant_key' => $this->halkode->getMerchantKey(),
                ]);
        } catch (\Throwable $e) {
            report($e);

            return [];
        }

        $data = $response->successful() ? $response->json('data') : null;

        if (! is_array($data)) {
            logger()->warning('Halkode commissions response invalid', [
                'status' => $response->status(),
            ]);

            return [];
        }

        $rates = [];

        foreach ($data as $installment => $items) {
            if (! is_array($items)) {
                continue;
            }

            foreach ($items as $item) {
                if (! is_array($item) || ! isset($item['merchant_commission_percentage'])) {
                    continue;
                }

                $cardProgram = strtolower(trim((string) ($item['card_program'] ?? 'default')));

                $rates[(int) $installment][$cardProgram] =
                    ((float) $item['merchant_commission_percentage']) / 100;
            }
        }

        return $rates;
    }
}
