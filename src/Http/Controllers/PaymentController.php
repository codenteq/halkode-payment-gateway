<?php

namespace Webkul\Halkode\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Webkul\Checkout\Facades\Cart;
use Webkul\Checkout\Models\Cart as CartModel;
use Webkul\Halkode\Payment\Halkode;
use Webkul\Sales\Models\OrderPayment;
use Webkul\Sales\Repositories\InvoiceRepository;
use Webkul\Sales\Repositories\OrderRepository;
use Webkul\Sales\Transformers\OrderResource;

class PaymentController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct(
        protected OrderRepository $orderRepository,
        protected InvoiceRepository $invoiceRepository,
        protected Halkode $halkode,
        protected CommissionRateController $commissionRateController
    ) {
        //
    }

    /**
     * Redirects to the Halk Öde payment page.
     */
    public function redirect(): View|RedirectResponse
    {
        $cart = Cart::getCart();

        if (! $cart || $cart->items->isEmpty()) {
            return redirect()->route('shop.checkout.cart.index')
                ->with('error', 'Your shopping cart is empty.');
        }

        return view('halkode::pay-smart-3d', [
            'cart'  => $cart,
            'total' => number_format((float) $cart->grand_total, 2, '.', ''),
        ]);
    }

    /**
     * Submit card details to Halk Öde Pay Smart 3D endpoint.
     */
    public function callback(Request $request)
    {
        $validated = $request->validate([
            'cc_holder_name'      => ['required', 'string', 'max:255'],
            'cc_no'               => ['required', 'string', 'min:13', 'max:19'],
            'expiry_month'        => ['required', 'digits_between:1,2'],
            'expiry_year'         => ['required', 'digits_between:2,4'],
            'cvv'                 => ['required', 'digits_between:3,4'],
            'installments_number' => ['required', 'integer', 'min:1', 'max:12'],
        ]);

        $cart = Cart::collectTotals()->getCart();

        if (! $cart || $cart->items->isEmpty()) {
            return redirect()->route('halkode.cancel');
        }

        $invoiceId = 'HALKODE_'.strtoupper(Str::random(16));
        $totalFormatted = number_format((float) $cart->grand_total, 2, '.', '');
        $installmentsNumber = (int) $validated['installments_number'];

        $items = $cart->items->map(fn ($p) => [
            'name'        => $p->name,
            'price'       => round((float) $p->total_incl_tax - (float) $p->discount_amount, 2),
            'quantity'    => 1,
            'description' => $p->getTypeInstance()->isStockable() ? 'PHYSICAL_GOODS' : 'DIGITAL_GOODS',
        ])->toArray();

        if (empty($items)) {
            return redirect()->route('halkode.cancel');
        }

        if ((float) $cart->shipping_amount_incl_tax > 0) {
            $items[] = [
                'name'        => 'Shipping',
                'price'       => round((float) $cart->shipping_amount_incl_tax, 2),
                'quantity'    => 1,
                'description' => 'SERVICE',
            ];
        }

        $itemsSum = round(array_sum(array_column($items, 'price')), 2);
        $diff = round((float) $totalFormatted - $itemsSum, 2);

        if ($diff !== 0.0) {
            $lastIndex = count($items) - 1;
            $adjusted = round($items[$lastIndex]['price'] + $diff, 2);

            if ($adjusted > 0) {
                $items[$lastIndex]['price'] = $adjusted;
            }
        }

        $payload = [
            'cc_holder_name'      => $validated['cc_holder_name'],
            'cc_no'               => preg_replace('/\D+/', '', $validated['cc_no']),
            'expiry_month'        => str_pad($validated['expiry_month'], 2, '0', STR_PAD_LEFT),
            'expiry_year'         => $validated['expiry_year'],
            'cvv'                 => $validated['cvv'],
            'currency_code'       => 'TRY',
            'installments_number' => $installmentsNumber,
            'invoice_id'          => $invoiceId,
            'invoice_description' => 'Grand total: '.$totalFormatted,
            'total'               => $totalFormatted,
            'items'               => json_encode($items),
            'name'                => $cart->customer_first_name ?: ($cart->billing_address->first_name ?? ''),
            'surname'             => $cart->customer_last_name ?: ($cart->billing_address->last_name ?? ''),
            'merchant_key'        => $this->halkode->getMerchantKey(),
            'hash_key'            => $this->generateHash(
                $totalFormatted,
                $installmentsNumber,
                'TRY',
                (string) $this->halkode->getMerchantKey(),
                $invoiceId,
                (string) $this->halkode->getAppSecret()
            ),
            'return_url'          => route('halkode.success'),
            'cancel_url'          => route('halkode.cancel'),
        ];

        $pending = [
            'invoice_id'          => $invoiceId,
            'cart_id'             => $cart->id,
            'amount'              => (float) $cart->grand_total,
            'installments_number' => $installmentsNumber,
        ];

        session([
            'invoice_id'          => $invoiceId,
            'installments_number' => $installmentsNumber,
            'halkode_pending'     => $pending,
        ]);

        Cache::put("halkode_pending_{$invoiceId}", $pending, now()->addHours(2));

        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
            ])
                ->withoutRedirecting()
                ->timeout(30)
                ->post($this->halkode->getPaymentUrl().'/api/paySmart3D', $payload);
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('halkode.cancel');
        }

        if ($response->redirect() && ($location = $response->header('Location'))) {
            return redirect()->away($location);
        }

        if ($response->failed()) {
            logger()->error('Halkode paySmart3D request failed', [
                'status'     => $response->status(),
                'invoice_id' => $invoiceId,
            ]);

            return redirect()->route('halkode.cancel');
        }

        return response($response->body(), 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    /**
     * Verify payment server-to-server with Halk Öde before placing an order.
     */
    public function success(Request $request): RedirectResponse
    {
        $sessionPending = session('halkode_pending');
        $sessionInvoiceId = $sessionPending['invoice_id'] ?? session('invoice_id');
        $returnedInvoiceId = trim((string) $request->input('invoice_id', ''));

        if ($sessionInvoiceId && $returnedInvoiceId !== '' && ! hash_equals((string) $sessionInvoiceId, $returnedInvoiceId)) {
            logger()->warning('Halkode success rejected: mismatched invoice_id', [
                'session_invoice_id'  => $sessionInvoiceId,
                'returned_invoice_id' => $returnedInvoiceId,
            ]);

            return redirect()->route('shop.checkout.cart.index')
                ->with('error', 'Payment verification failed.');
        }

        $invoiceId = (string) ($sessionInvoiceId ?: $returnedInvoiceId);
        $pending = is_array($sessionPending) ? $sessionPending : ($invoiceId !== '' ? Cache::get("halkode_pending_{$invoiceId}") : null);

        if ($invoiceId === '' || ! is_array($pending) || empty($pending['cart_id'])) {
            logger()->warning('Halkode success rejected: missing pending payment', [
                'invoice_id' => $invoiceId,
            ]);

            return redirect()->route('shop.checkout.cart.index')
                ->with('error', 'Payment verification failed.');
        }

        $lock = Cache::lock("halkode_order_{$invoiceId}", 30);

        if (! $lock->get()) {
            return redirect()->route('shop.checkout.cart.index')
                ->with('error', 'Payment is already being processed.');
        }

        try {
            $completedOrderId = Cache::get("halkode_completed_{$invoiceId}");

            if ($completedOrderId) {
                session()->flash('order_id', $completedOrderId);

                return redirect()->route('shop.checkout.onepage.success');
            }

            $cart = Cart::getCart();

            if (! $cart || (int) $cart->id !== (int) $pending['cart_id']) {
                $cart = CartModel::with([
                    'items', 'items.children', 'items.product',
                    'billing_address', 'shipping_address',
                    'shipping_rates', 'payment', 'channel', 'customer',
                ])->find($pending['cart_id']);
            }

            if (! $cart) {
                return redirect()->route('shop.checkout.cart.index')
                    ->with('error', 'Active shopping cart not found.');
            }

            $expectedAmount = (float) ($pending['amount'] ?? $cart->grand_total);

            if (! $this->verifyPaymentStatus($invoiceId, $expectedAmount)) {
                logger()->warning('Halkode server-side checkstatus verification failed', [
                    'invoice_id'      => $invoiceId,
                    'expected_amount' => $expectedAmount,
                ]);

                return redirect()->route('shop.checkout.cart.index')
                    ->with('error', 'Payment could not be verified with Halk Öde.');
            }

            $data = (new OrderResource($cart))->jsonSerialize();

            $order = $this->orderRepository->create($data);

            $this->savePaymentOrderId($order['id'], $invoiceId, $pending['installments_number'] ?? session('installments_number'));

            if ($order->canInvoice()) {
                $this->invoiceRepository->create($this->prepareInvoiceData($order));
            }

            $cart->update(['is_active' => false]);
            Cart::deActivateCart();

            Cache::put("halkode_completed_{$invoiceId}", $order->id, now()->addHours(2));
            Cache::forget("halkode_pending_{$invoiceId}");
            session()->forget(['halkode_pending', 'invoice_id', 'installments_number']);

            session()->flash('order_id', $order->id);

            return redirect()->route('shop.checkout.onepage.success');
        } finally {
            $lock->release();
        }
    }

    /**
     * Redirect to the cart page with error message.
     */
    public function failure(Request $request): RedirectResponse
    {
        logger()->error('Halk Öde payment failed or was cancelled.', [
            'invoice_id'  => session('invoice_id'),
            'status_code' => $request->input('status_code'),
            'error'       => $request->input('error'),
        ]);

        session()->forget(['halkode_pending', 'invoice_id', 'installments_number']);
        session()->flash('error', $request->input('error') ?: 'Halk Öde payment failed or was cancelled.');

        return redirect()->route('shop.checkout.cart.index');
    }

    /**
     * Verify transaction status server-to-server via Halk Öde checkstatus API.
     */
    protected function verifyPaymentStatus(string $invoiceId, float $expectedAmount): bool
    {
        try {
            $token = $this->commissionRateController->getToken();

            $response = Http::timeout(20)
                ->withToken($token)
                ->acceptJson()
                ->post($this->halkode->getPaymentUrl().'/api/checkstatus', [
                    'invoice_id'   => $invoiceId,
                    'merchant_key' => $this->halkode->getMerchantKey(),
                ]);
        } catch (\Throwable $e) {
            report($e);

            return false;
        }

        if ($response->failed()) {
            return false;
        }

        $payload = $response->json();

        if (! is_array($payload)) {
            return false;
        }

        $statusCode = (int) ($payload['status_code'] ?? 0);
        $transactionStatus = strtolower((string) ($payload['transaction_status'] ?? ''));
        $returnedInvoice = (string) ($payload['invoice_id'] ?? '');
        $transactionAmount = isset($payload['transaction_amount']) ? (float) $payload['transaction_amount'] : null;

        if ($statusCode !== 100 || $transactionStatus !== 'completed') {
            return false;
        }

        if ($returnedInvoice !== '' && ! hash_equals($invoiceId, $returnedInvoice)) {
            return false;
        }

        if ($transactionAmount !== null && ($transactionAmount + 0.01 < $expectedAmount)) {
            return false;
        }

        return true;
    }

    /**
     * Prepares order's invoice data for creation.
     */
    protected function prepareInvoiceData($order): array
    {
        $invoiceData = [
            'order_id' => $order->id,
            'invoice'  => ['items' => []],
        ];

        foreach ($order->items as $item) {
            $invoiceData['invoice']['items'][$item->id] = $item->qty_to_invoice;
        }

        return $invoiceData;
    }

    /**
     * Saves the payment transaction ID to the database.
     */
    protected function savePaymentOrderId(int $orderId, string $invoiceId, mixed $installmentsNumber): void
    {
        OrderPayment::where('order_id', $orderId)
            ->update([
                'additional' => json_encode([
                    'invoice_id'          => $invoiceId,
                    'installments_number' => $installmentsNumber,
                ]),
            ]);
    }

    /**
     * Hash key created for security purposes.
     */
    protected function generateHash($total, $installment, $currency_code, $merchant_key, $invoice_id, $app_secret): string
    {
        $data = $total.'|'.$installment.'|'.$currency_code.'|'.$merchant_key.'|'.$invoice_id;
        $iv = bin2hex(random_bytes(8));
        $password = sha1($app_secret);
        $salt = bin2hex(random_bytes(2));
        $saltWithPassword = hash('sha256', $password.$salt);
        $encrypted = openssl_encrypt($data, 'aes-256-cbc', $saltWithPassword, 0, $iv);
        $msgEncryptedBundle = "$iv:$salt:$encrypted";

        return str_replace('/', '__', $msgEncryptedBundle);
    }
}
