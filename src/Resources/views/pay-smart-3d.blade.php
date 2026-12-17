@push('meta')
    <meta name="description" content="@lang('halkode::app.halkode.info')"/>
    <meta name="keywords" content="@lang('halkode::app.halkode.info')"/>
@endPush

@push('styles')
    <style>
        .halkode-page {
            min-height: 100vh;
            width: 100%;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px 16px;
            background-color: #f8fafc;
            box-sizing: border-box;
        }

        .halkode-card {
            width: 100%;
            max-width: 480px;
            background-color: #ffffff;
            border: 1px solid #e4e4e7;
            border-radius: 16px;
            padding: 32px;
            box-shadow: 0 10px 30px rgba(15, 23, 42, 0.08);
            box-sizing: border-box;
        }

        .halkode-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 28px;
        }

        .halkode-back {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 14px;
            font-weight: 500;
            color: #71717a;
            text-decoration: none;
        }

        .halkode-back:hover {
            color: #18181b;
            text-decoration: underline;
        }

        .halkode-logo {
            max-height: 40px;
            max-width: 150px;
            width: auto;
            object-fit: contain;
        }

        .halkode-field {
            margin-bottom: 16px;
        }

        .halkode-row-3 {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 12px;
            margin-bottom: 16px;
        }

        .halkode-card input.halkode-input,
        .halkode-card select.halkode-select {
            display: block;
            width: 100% !important;
            max-width: 100% !important;
            box-sizing: border-box;
            border: 1.5px solid #d4d4d8;
            border-radius: 10px;
            padding: 12px 14px;
            font-size: 15px;
            line-height: 1.4;
            color: #18181b;
            background-color: #ffffff;
            transition: border-color 0.15s ease, box-shadow 0.15s ease;
        }

        .halkode-card input.halkode-input:focus,
        .halkode-card select.halkode-select:focus {
            outline: none;
            border-color: #18181b;
            box-shadow: 0 0 0 3px rgba(24, 24, 27, 0.08);
        }

        .halkode-submit {
            width: 100% !important;
            max-width: 100% !important;
            margin-top: 8px;
            padding: 13px 20px !important;
            border-radius: 10px !important;
            justify-content: center;
        }

        .halkode-ssl {
            margin-top: 20px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            font-size: 12px;
            color: #71717a;
        }

        .halkode-brand-band {
            margin-top: 16px;
            text-align: center;
        }

        .halkode-brand-band img {
            height: 52px;
            max-width: 220px;
            width: auto;
            margin: 0 auto;
            object-fit: contain;
        }

        @media (max-width: 480px) {
            .halkode-card {
                padding: 20px;
            }

            .halkode-row-3 {
                gap: 8px;
            }
        }
    </style>
@endPush

@push('scripts')
    <script>
        const installmentMap = {};

        function updateInstallments() {
            const ccNo = document.getElementById('cc_no').value;
            const total = document.getElementById('total')?.value || "{{ $total }}";
            const currencyCode = "{{ core()->getCurrentCurrencyCode() }}";

            if (ccNo.length !== 16 || !total) return;

            fetch("{{ route('halkode.installments') }}", {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}'
                },
                body: JSON.stringify({ credit_card: ccNo, amount: total })
            })
                .then(response => response.json())
                .then(data => {
                    if (!Array.isArray(data)) throw new Error('Geçersiz veri formatı');

                    const select = document.getElementById('installments_number');
                    select.innerHTML = '';

                    data.forEach(item => {
                        installmentMap[item.installments_number] = parseFloat(item.amount);

                        const option = document.createElement('option');
                        option.value = item.installments_number;
                        option.text = parseInt(item.installments_number) === 1
                            ? `Tek Çekim - ${item.amount} ${currencyCode}`
                            : `${item.installments_number} Taksit x ${item.monthly_amount} ${currencyCode}`;

                        select.appendChild(option);
                    });

                    updatePayButton();
                })
                .catch(error => {
                    console.error('Taksit bilgisi alınamadı:', error);
                    alert('Taksit bilgisi alınamadı. Lütfen tekrar deneyin.');
                });
        }

        function updatePayButton() {
            const select = document.getElementById('installments_number');
            const button = document.getElementById('pay-button');
            const totalAmount = installmentMap[select?.value];

            if (button && totalAmount) {
                button.innerText = `@lang('halkode::app.resources.actions.pay') ${totalAmount.toFixed(2)} {{ core()->getCurrentCurrencyCode() }}`;
            }
        }

        document.addEventListener('change', e => {
            if (e.target.id === 'installments_number') updatePayButton();
        });
    </script>
@endpush

<x-shop::layouts
    :has-header="false"
    :has-feature="false"
    :has-footer="false"
>
    <x-slot:title>
        @lang('halkode::app.resources.title')
    </x-slot>

    <div class="halkode-page">
        <div class="halkode-card">
            <div class="halkode-header">
                <a href="{{ route('shop.checkout.cart.index') }}" class="halkode-back">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5"
                         stroke="currentColor" style="width: 16px; height: 16px;">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5 3 12m0 0 7.5-7.5M3 12h18"/>
                    </svg>

                    <span>@lang('halkode::app.resources.actions.back_to_cart')</span>
                </a>

                <div>
                    @if ($logo = core()->getCurrentChannel()->logo_url)
                        <img
                            src="{{ $logo }}"
                            alt="{{ config('app.name') }}"
                            class="halkode-logo"
                        />
                    @else
                        <img
                            src="{{ bagisto_asset('images/logo.svg', 'shop') }}"
                            alt="{{ config('app.name') }}"
                            class="halkode-logo"
                        />
                    @endif
                </div>
            </div>

            <x-shop::form
                method="POST"
                :action="route('halkode.callback')"
            >
                @csrf

                <div class="halkode-field">
                    <x-shop::form.control-group.control
                        type="text"
                        class="halkode-input"
                        name="cc_holder_name"
                        rules="required"
                        label="{{ __('halkode::app.resources.form.card_holder_name') }}"
                        placeholder="{{ __('halkode::app.resources.form.card_holder_name_placeholder') }}"
                    />

                    <x-shop::form.control-group.error control-name="cc_holder_name"/>
                </div>

                <div class="halkode-field">
                    <x-shop::form.control-group.control
                        id="cc_no"
                        type="text"
                        class="halkode-input"
                        name="cc_no"
                        rules="required"
                        oninput="if(this.value.length >= 6) updateInstallments()"
                        label="{{ __('halkode::app.resources.form.card_number') }}"
                        placeholder="{{ __('halkode::app.resources.form.card_number') }}"
                        maxlength="16"
                    />

                    <x-shop::form.control-group.error control-name="cc_no"/>
                </div>

                <div class="halkode-row-3">
                    <div>
                        <x-shop::form.control-group.control
                            type="text"
                            class="halkode-input"
                            name="expiry_month"
                            rules="required"
                            label="{{ __('halkode::app.resources.form.expiry_month') }}"
                            placeholder="{{ __('halkode::app.resources.form.expiry_month_placeholder') }}"
                            maxlength="2"
                            inputmode="numeric"
                        />

                        <x-shop::form.control-group.error control-name="expiry_month"/>
                    </div>

                    <div>
                        <x-shop::form.control-group.control
                            type="text"
                            class="halkode-input"
                            name="expiry_year"
                            rules="required"
                            label="{{ __('halkode::app.resources.form.expiry_year') }}"
                            placeholder="{{ __('halkode::app.resources.form.expiry_year_placeholder') }}"
                            maxlength="2"
                            inputmode="numeric"
                        />

                        <x-shop::form.control-group.error control-name="expiry_year"/>
                    </div>

                    <div>
                        <x-shop::form.control-group.control
                            type="password"
                            class="halkode-input"
                            name="cvv"
                            rules="required"
                            label="{{ __('halkode::app.resources.form.cvv') }}"
                            placeholder="{{ __('halkode::app.resources.form.cvv') }}"
                            maxlength="3"
                            inputmode="numeric"
                        />

                        <x-shop::form.control-group.error control-name="cvv"/>
                    </div>
                </div>

                <div class="halkode-field">
                    <select
                        id="installments_number"
                        name="installments_number"
                        required
                        onchange="updatePayButton()"
                        class="halkode-select"
                    >
                        <option value="1" selected>
                            @lang('halkode::app.resources.form.single_payment')
                        </option>
                    </select>
                </div>

                <x-shop::button
                    id="pay-button"
                    type="submit"
                    class="secondary-button halkode-submit"
                    :title="__('halkode::app.resources.actions.pay') . ' ' . $total . ' ' . core()->getCurrentCurrencyCode()"
                />
            </x-shop::form>

            <div class="halkode-ssl">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5"
                     stroke="currentColor" style="width: 14px; height: 14px;">
                    <path stroke-linecap="round" stroke-linejoin="round"
                          d="M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z"/>
                </svg>

                <span>@lang('halkode::app.resources.security.ssl')</span>
            </div>

            <div class="halkode-brand-band">
                <img
                    src="{{ asset('vendor/halkode/images/logo_band_colored.svg') }}"
                    alt="Halkode"
                />
            </div>
        </div>
    </div>
</x-shop::layouts>
