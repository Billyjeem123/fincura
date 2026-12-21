@extends('dashboard.layout.sms')

@section('content')
    <div class="wrapper">
        <div class="content-page">
            <div class="content">
                <div class="container-fluid">

                    <!-- Page Header -->
                    <div class="row mb-4">
                        <div class="col-12">
                            <h2 class="text-dark mb-0">Virtual Card Settings</h2>
                            <p class="text-muted">Manage virtual card fees and rates</p>
                        </div>
                    </div>
                    @php
                        use App\Helpers\Utility;
                    @endphp

                        <!-- Wallet Balance & Alert Email Overview Card -->
                    <div class="row mb-4">
                        <div class="col-md-6 mb-3 mb-md-0">
                            <div class="card border-0 shadow-sm h-100 bg-white">
                                <div class="card-body d-flex align-items-center">
                                    <div class="bg-primary bg-opacity-10 rounded p-3 me-3">
                                        <i class="fa fa-wallet fa-2x text-primary"></i>
                                    </div>
                                    <div>
                                        <span class="text-muted d-block small fw-bold text-uppercase">Live ZiiroPay USD Balance</span>
                                        <h3 class="text-dark mb-0 fw-bold">
                                            ${{ number_format((float) ($walletBalance ?? 0.00), 2) }}
                                        </h3>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="card border-0 shadow-sm h-100 bg-white">
                                <div class="card-body d-flex align-items-center justify-content-between">
                                    <div class="d-flex align-items-center">
                                        <div class="bg-warning bg-opacity-10 rounded p-3 me-3">
                                            <i class="fa fa-envelope fa-2x text-warning"></i>
                                        </div>
                                        <div>
                                            <span class="text-muted d-block small fw-bold text-uppercase">Low Balance Recovery Email</span>
                                            <strong class="text-dark">
                                                {{ $alertEmail }}
                                            </strong>
                                        </div>
                                    </div>
                                    @if($alertEmail === 'Not Set' || empty($alertEmail))
                                        <div>
                                            <a href="{{ route('user.settings') ?? '#' }}" class="btn btn-sm btn-outline-danger">
                                                <i class="fa fa-exclamation-triangle me-1"></i> Set in Settings
                                            </a>
                                        </div>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-6">
                            <div class="alert alert-info mb-3">
                                <strong>Platform Buy USD Rate:</strong>
                                ₦{{ number_format(Utility::getAppBuyRate(), 2) }}/$1
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="alert alert-info mb-3">
                                <strong>Platform Sell USD Rate:</strong>
                                ₦{{ number_format(Utility::getAppSellRate(), 2) }}/$1
                            </div>
                        </div>
                    </div>

                    <!-- Add/Update Setting Card -->
                    <div class="row mb-4">
                        <div class="col-12">
                            <div class="card border-0 shadow-sm">
                                <div class="card-body p-4">
                                    <h5 class="card-title mb-3">Update Virtual Card Configuration</h5>

                                    <form action="{{ route('admin.virtual-card.settings.store') }}" method="POST">
                                        @csrf

                                        <div class="row g-3 align-items-end">
                                            <!-- Setting Type -->
                                            <div class="col-md-3">
                                                <label class="form-label">Setting Type</label>
                                                <select name="setting_type" id="setting_type" class="form-select @error('setting_type') is-invalid @enderror" required>
                                                    <option value="">Choose setting type</option>
                                                    <option value="virtual_card_topup_fee">Virtual Card Top Up Fee</option>
                                                    <option value="virtual_card_creation_fee">Virtual Card Creation Fee</option>
                                                    <option value="withdrawal_fee">Withdrawal Fee</option>
                                                    <option value="buy_rate_markup">Buy Rate Markup (Add to Market)</option>
                                                    <option value="sell_rate_markup">Sell Rate Markup (Subtract from Market)</option>
                                                </select>
                                                @error('setting_type')
                                                <div class="invalid-feedback">{{ $message }}</div>
                                                @enderror
                                            </div>

                                            <!-- Conversion Rate -->
                                            <div class="col-md-3" id="conversion_rate_container" style="display: none;">
                                                <label class="form-label">Conversion Rate (₦)</label>
                                                <input type="number" name="conversion_rate" id="conversion_rate"
                                                       class="form-control"
                                                       placeholder="0.00" min="0" step="0.01"
                                                       value="{{ \App\Models\Settings::get('dollar_conversion_rate', 0) }}">
                                            </div>

                                            <!-- Fee Type -->
                                            <div class="col-md-2" id="fee_type_container" style="display: none;">
                                                <label class="form-label">Fee Type</label>
                                                <select name="fee_type" id="fee_type" class="form-select @error('fee_type') is-invalid @enderror">
                                                    <option value="fixed">Fixed Only</option>
                                                    <option value="percentage">Percentage Only</option>
                                                    <option value="fixed_plus_percentage">Fixed + Percentage</option>
                                                    <option value="percentage_capped">Percentage Capped</option>
                                                </select>
                                                @error('fee_type')
                                                <div class="invalid-feedback">{{ $message }}</div>
                                                @enderror
                                            </div>

                                            <!-- Fixed Fee -->
                                            <div class="col-md-2" id="fixed_fee_container" style="display: none;">
                                                <label class="form-label">Fixed Fee ($)</label>
                                                <input type="number" name="fixed_fee" id="fixed_fee"
                                                       class="form-control @error('fixed_fee') is-invalid @enderror"
                                                       placeholder="0.00" min="0" step="0.01" value="0">
                                                @error('fixed_fee')
                                                <div class="invalid-feedback">{{ $message }}</div>
                                                @enderror
                                            </div>

                                            <!-- Percentage Fee -->
                                            <div class="col-md-2" id="percentage_fee_container" style="display: none;">
                                                <label class="form-label">Percentage (%)</label>
                                                <input type="number" name="percentage_fee" id="percentage_fee"
                                                       class="form-control @error('percentage_fee') is-invalid @enderror"
                                                       placeholder="0.00" min="0" step="0.01" max="100" value="0">
                                                @error('percentage_fee')
                                                <div class="invalid-feedback">{{ $message }}</div>
                                                @enderror
                                            </div>

                                            <!-- Max Fee -->
                                            <div class="col-md-2" id="max_fee_container" style="display: none;">
                                                <label class="form-label">Max Fee ($)</label>
                                                <input type="number" name="max_fee" id="max_fee"
                                                       class="form-control @error('max_fee') is-invalid @enderror"
                                                       placeholder="17.00" min="0" step="0.01" value="17">
                                                @error('max_fee')
                                                <div class="invalid-feedback">{{ $message }}</div>
                                                @enderror
                                            </div>

                                            <!-- Submit Button -->
                                            <div class="col-md-2">
                                                <button type="submit" class="btn btn-primary w-100">
                                                    <i class="fa fa-save me-1"></i> Save
                                                </button>
                                            </div>
                                        </div>

                                        <div class="row mt-3">
                                            <div class="col-12">
                                                <small class="text-muted" id="fee-calculation-example"></small>
                                            </div>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>


                    <!-- Low Balance Threshold Configuration Card -->
                    <div class="row mb-4">
                        <div class="col-12">
                            <div class="card border-0 shadow-sm">
                                <div class="card-body p-4">
                                    <h5 class="card-title mb-3">Low Balance Alert Threshold</h5>
                                    <p class="text-muted small">Set the minimum USD balance limit. If the ZiiroPay wallet balance falls below this amount, an automatic warning email will be sent to your recovery email address.</p>

                                    <form action="{{ route('admin.settings.update_treshold') }}" method="POST">
                                        @csrf
                                        <input type="hidden" name="setting_type" value="low_balance_threshold">

                                        <div class="row g-3 align-items-end">
                                            <div class="col-md-4">
                                                <label class="form-label">Threshold Amount ($)</label>
                                                <input type="number" name="low_balance_threshold" id="low_balance_threshold"
                                                       class="form-control @error('low_balance_threshold') is-invalid @enderror"
                                                       placeholder="10.00" min="0" step="0.01"
                                                       value="{{ \App\Models\Settings::get('low_balance_threshold', 10.00) }}" required>
                                                @error('low_balance_threshold')
                                                <div class="invalid-feedback">{{ $message }}</div>
                                                @enderror
                                            </div>

                                            <div class="col-md-2">
                                                <button type="submit" class="btn btn-primary w-100">
                                                    <i class="fa fa-save me-1"></i> Save Threshold
                                                </button>
                                            </div>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Settings List -->
                    <div class="row">
                        <div class="col-12">
                            <div class="card border-0 shadow-sm">
                                <div class="card-body p-4">
                                    <h5 class="card-title mb-3">Current Settings</h5>

                                    <div class="table-responsive">
                                        <table class="table table-hover">
                                            <thead class="table-light">
                                            <tr>
                                                <th class="border-0">Setting</th>
                                                <th class="border-0">Current Value</th>
                                                <th class="border-0">Fee Structure</th>
                                                <th class="border-0">Last Updated</th>
                                                <th class="border-0 text-end">Actions</th>
                                            </tr>
                                            </thead>
                                            <tbody>
                                            @php
                                                $settings = [
                                                    [
                                                        'type' => 'virtual_card_topup_fee',
                                                        'label' => 'Virtual Card Top Up Fee',
                                                        'icon' => 'fa-credit-card',
                                                        'color' => 'success',
                                                        'is_fee' => true
                                                    ],
                                                    [
                                                        'type' => 'withdrawal_fee',
                                                        'label' => 'Withdrawal Card Fee',
                                                        'icon' => 'fa-credit-card',
                                                        'color' => 'success',
                                                        'is_fee' => true
                                                    ],
                                                    [
                                                        'type' => 'virtual_card_creation_fee',
                                                        'label' => 'Virtual Card Creation Fee',
                                                        'icon' => 'fa-plus-circle',
                                                        'color' => 'primary',
                                                        'is_fee' => true
                                                    ],
                                                    [
                                                        'type' => 'buy_rate_markup',
                                                        'label' => 'Buy Rate Markup (NGN)',
                                                        'icon' => 'fa-trending-up',
                                                        'color' => 'success',
                                                        'is_fee' => false
                                                    ],
                                                    [
                                                        'type' => 'sell_rate_markup',
                                                        'label' => 'Sell Rate Markup (NGN)',
                                                        'icon' => 'fa-trending-down',
                                                        'color' => 'danger',
                                                        'is_fee' => false
                                                    ],
                                                    [
                                                        'type' => 'strowallet_buy_rate',
                                                        'label' => 'Strowallet Buy Rate',
                                                        'icon' => 'fa-bank',
                                                        'color' => 'dark',
                                                        'is_fee' => false
                                                    ],
                                                    [
                                                        'type' => 'strowallet_sell_rate',
                                                        'label' => 'Strowallet Sell Rate',
                                                        'icon' => 'fa-bank',
                                                        'color' => 'dark',
                                                        'is_fee' => false
                                                    ]
                                                ];
                                            @endphp

                                            @foreach($settings as $setting)
                                                @php
                                                    if ($setting['is_fee']) {
                                                        $feeStructure = Utility::getFeeStructure($setting['type']);
                                                        $displayValue = Utility::formatFeeDisplay($setting['type']);
                                                    } else {
                                                        $feeStructure = null;
                                                        if ($setting['type'] === 'strowallet_buy_rate') {
                                                            $displayValue = '₦' . number_format($strollwalletBuyRate ?? 0, 2) . ' / $1';
                                                        } elseif ($setting['type'] === 'strowallet_sell_rate') {
                                                            $displayValue = '₦' . number_format($strollwalletSellRate ?? 0, 2) . ' / $1';
                                                        } else {
                                                            $displayValue = number_format(\App\Models\Settings::get($setting['type'], 0), 2) . '% markup';
                                                        }
                                                    }

                                                    $defaultStructure = ['fixed_fee' => 0, 'percentage_fee' => 0, 'max_fee' => 0, 'fee_type' => 'fixed'];
                                                    $feeStructureJson = json_encode($feeStructure ?? $defaultStructure);
                                                    $settingTypeJson = json_encode($setting['type']);
                                                    $isFeeBool = $setting['is_fee'] ? 'true' : 'false';
                                                @endphp

                                                <tr>
                                                    <td class="align-middle">
                                                        <div class="d-flex align-items-center">
                                                            <div class="bg-{{ $setting['color'] }} bg-opacity-10 rounded p-2 me-2">
                                                                <i class="fa {{ $setting['icon'] }} text-{{ $setting['color'] }}"></i>
                                                            </div>
                                                            <span class="fw-medium">{{ $setting['label'] }}</span>
                                                        </div>
                                                    </td>
                                                    <td class="align-middle">
                                                        <span class="badge bg-light text-dark fs-6">
                                                            {{ $displayValue }}
                                                        </span>
                                                    </td>
                                                    <td class="align-middle">
                                                        @if($setting['is_fee'] && $feeStructure)
                                                            @if(($feeStructure['fee_type'] ?? '') === 'fixed')
                                                                <span class="badge bg-info">Fixed Only</span>
                                                            @elseif(($feeStructure['fee_type'] ?? '') === 'percentage')
                                                                <span class="badge bg-warning">Percentage Only</span>
                                                            @elseif(($feeStructure['fee_type'] ?? '') === 'fixed_plus_percentage')
                                                                <span class="badge bg-success">Fixed + Percentage</span>
                                                            @elseif(($feeStructure['fee_type'] ?? '') === 'percentage_capped')
                                                                <span class="badge bg-primary">Percentage Capped</span>
                                                            @endif
                                                        @else
                                                            <span class="text-muted">-</span>
                                                        @endif
                                                    </td>
                                                    <td class="align-middle text-muted">
                                                        {{ now()->format('M d, Y') }}
                                                    </td>
                                                    <td class="align-middle text-end">
                                                        <button type="button" class="btn btn-sm btn-outline-primary"
                                                                onclick='editSetting({!! $settingTypeJson !!}, {!! $feeStructureJson !!}, {{ $isFeeBool }})'
                                                                title="Edit">
                                                            <i class="fa fa-edit me-1"></i> Edit
                                                        </button>
                                                    </td>
                                                </tr>
                                            @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                </div>
            </div>
        </div>
    </div>

    <!-- Edit Setting Modal -->
    <div class="modal fade" id="editSettingModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header border-0 pb-0">
                    <h5 class="modal-title" id="edit_modal_title">Edit Setting</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form id="editSettingForm" action="{{ route('admin.virtual-card.settings.store') }}" method="POST">
                    @csrf
                    <div class="modal-body">
                        <input type="hidden" name="setting_type" id="edit_setting_type">

                        <!-- Conversion Rate -->
                        <div id="edit_conversion_rate_container" style="display: none;">
                            <div class="mb-3">
                                <label class="form-label fw-medium">Conversion Rate (%)</label>
                                <div class="input-group">
                                    <input type="number" name="conversion_rate" id="edit_conversion_rate"
                                           class="form-control" min="0" step="0.01"
                                           placeholder="Enter percentage (e.g. 5 for 5%)">
                                    <span class="input-group-text">%</span>
                                </div>
                            </div>
                        </div>

                        <!-- Fee Settings -->
                        <div id="edit_fee_settings_container" style="display: none;">
                            <div class="mb-3">
                                <label class="form-label fw-medium">Fee Type</label>
                                <select name="fee_type" id="edit_fee_type" class="form-select">
                                    <option value="fixed">Fixed Amount Only</option>
                                    <option value="percentage">Percentage Only</option>
                                    <option value="fixed_plus_percentage">Fixed + Percentage</option>
                                    <option value="percentage_capped">Percentage Capped</option>
                                </select>
                            </div>

                            <div class="row g-3">
                                <div class="col-md-4" id="edit_fixed_fee_container">
                                    <label class="form-label fw-medium">Fixed Fee ($)</label>
                                    <input type="number" name="fixed_fee" id="edit_fixed_fee"
                                           class="form-control" min="0" step="0.01" value="0" placeholder="0.00">
                                </div>

                                <div class="col-md-4" id="edit_percentage_fee_container">
                                    <label class="form-label fw-medium">Percentage Fee (%)</label>
                                    <input type="number" name="percentage_fee" id="edit_percentage_fee"
                                           class="form-control" min="0" step="0.01" max="100" value="0" placeholder="0.00">
                                </div>

                                <div class="col-md-4" id="edit_max_fee_container">
                                    <label class="form-label fw-medium">Max Fee Cap ($)</label>
                                    <input type="number" name="max_fee" id="edit_max_fee"
                                           class="form-control" min="0" step="0.01" value="0" placeholder="17.00">
                                </div>
                            </div>

                            <!-- Preview -->
                            <div class="mt-4 p-3 bg-light rounded" id="edit_fee_preview">
                                <h6 class="mb-3">Fee Examples:</h6>
                                <div class="row g-2">
                                    <div class="col-md-3">
                                        <div class="small">
                                            <strong>$10 transaction:</strong><br>
                                            Fee: <span id="preview_10" class="text-primary">$0.00</span>
                                        </div>
                                    </div>
                                    <div class="col-md-3">
                                        <div class="small">
                                            <strong>$50 transaction:</strong><br>
                                            Fee: <span id="preview_50" class="text-primary">$0.00</span>
                                        </div>
                                    </div>
                                    <div class="col-md-3">
                                        <div class="small">
                                            <strong>$100 transaction:</strong><br>
                                            Fee: <span id="preview_100" class="text-primary">$0.00</span>
                                        </div>
                                    </div>
                                    <div class="col-md-3">
                                        <div class="small">
                                            <strong>$150 transaction:</strong><br>
                                            Fee: <span id="preview_150" class="text-primary">$0.00</span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer border-0 pt-0">
                        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">
                            <i class="fa fa-save me-1"></i> Update Setting
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const settingType = document.getElementById('setting_type');
            const feeType = document.getElementById('fee_type');
            const fixedFee = document.getElementById('fixed_fee');
            const percentageFee = document.getElementById('percentage_fee');
            const maxFee = document.getElementById('max_fee');

            const conversionContainer = document.getElementById('conversion_rate_container');
            const feeTypeContainer = document.getElementById('fee_type_container');
            const fixedContainer = document.getElementById('fixed_fee_container');
            const percentageContainer = document.getElementById('percentage_fee_container');
            const maxContainer = document.getElementById('max_fee_container');
            const exampleDiv = document.getElementById('fee-calculation-example');

            function updateSettingTypeDisplay() {
                if (!settingType) return;
                const selectedType = settingType.value;
                const isConversionRate = selectedType === 'buy_rate_markup' || selectedType === 'sell_rate_markup';

                if (isConversionRate) {
                    if (conversionContainer) conversionContainer.style.display = 'block';
                    if (feeTypeContainer) feeTypeContainer.style.display = 'none';
                    if (fixedContainer) fixedContainer.style.display = 'none';
                    if (percentageContainer) percentageContainer.style.display = 'none';
                    if (maxContainer) maxContainer.style.display = 'none';
                    if (exampleDiv) exampleDiv.textContent = '';
                } else if (selectedType) {
                    if (conversionContainer) conversionContainer.style.display = 'none';
                    if (feeTypeContainer) feeTypeContainer.style.display = 'block';
                    updateFeeInputs();
                } else {
                    if (conversionContainer) conversionContainer.style.display = 'none';
                    if (feeTypeContainer) feeTypeContainer.style.display = 'none';
                    if (fixedContainer) fixedContainer.style.display = 'none';
                    if (percentageContainer) percentageContainer.style.display = 'none';
                    if (maxContainer) maxContainer.style.display = 'none';
                    if (exampleDiv) exampleDiv.textContent = '';
                }
            }

            function updateFeeInputs() {
                if (!feeType) return;
                const selectedType = feeType.value;

                if (selectedType === 'fixed') {
                    if (fixedContainer) fixedContainer.style.display = 'block';
                    if (percentageContainer) percentageContainer.style.display = 'none';
                    if (maxContainer) maxContainer.style.display = 'none';
                } else if (selectedType === 'percentage') {
                    if (fixedContainer) fixedContainer.style.display = 'none';
                    if (percentageContainer) percentageContainer.style.display = 'block';
                    if (maxContainer) maxContainer.style.display = 'none';
                } else if (selectedType === 'fixed_plus_percentage') {
                    if (fixedContainer) fixedContainer.style.display = 'block';
                    if (percentageContainer) percentageContainer.style.display = 'block';
                    if (maxContainer) maxContainer.style.display = 'none';
                } else if (selectedType === 'percentage_capped') {
                    if (fixedContainer) fixedContainer.style.display = 'none';
                    if (percentageContainer) percentageContainer.style.display = 'block';
                    if (maxContainer) maxContainer.style.display = 'block';
                }
                updateExample();
            }

            function updateExample() {
                if (!exampleDiv) return;
                const fixed = parseFloat(fixedFee?.value) || 0;
                const percent = parseFloat(percentageFee?.value) || 0;
                const cap = parseFloat(maxFee?.value) || 0;
                const type = feeType?.value;

                const amounts = [10, 50, 100, 150];
                let examples = amounts.map(amount => {
                    let fee = 0;
                    if (type === 'fixed') fee = fixed;
                    else if (type === 'percentage') fee = (amount * percent / 100);
                    else if (type === 'fixed_plus_percentage') fee = fixed + (amount * percent / 100);
                    else if (type === 'percentage_capped') {
                        fee = (amount * percent / 100);
                        if (cap > 0) fee = Math.min(fee, cap);
                    }
                    return `$${amount} → Fee: $${fee.toFixed(2)}`;
                }).join(' | ');

                exampleDiv.innerHTML = `<strong>Examples:</strong> ${examples}`;
            }

            if (settingType) settingType.addEventListener('change', updateSettingTypeDisplay);
            if (feeType) feeType.addEventListener('change', updateFeeInputs);
            if (fixedFee) fixedFee.addEventListener('input', updateExample);
            if (percentageFee) percentageFee.addEventListener('input', updateExample);
            if (maxFee) maxFee.addEventListener('input', updateExample);

            updateSettingTypeDisplay();
        });

        function editSetting(settingType, feeStructure, isFee) {
            const editSettingTypeInput = document.getElementById('edit_setting_type');
            if (editSettingTypeInput) editSettingTypeInput.value = settingType;

            const conversionContainer = document.getElementById('edit_conversion_rate_container');
            const feeSettingsContainer = document.getElementById('edit_fee_settings_container');

            if (!isFee) {
                if (conversionContainer) conversionContainer.style.display = 'block';
                if (feeSettingsContainer) feeSettingsContainer.style.display = 'none';
            } else {
                if (conversionContainer) conversionContainer.style.display = 'none';
                if (feeSettingsContainer) feeSettingsContainer.style.display = 'block';

                const editFeeType = document.getElementById('edit_fee_type');
                const editFixedFee = document.getElementById('edit_fixed_fee');
                const editPercentageFee = document.getElementById('edit_percentage_fee');
                const editMaxFee = document.getElementById('edit_max_fee');

                if (feeStructure && typeof feeStructure === 'object') {
                    if (editFeeType) editFeeType.value = feeStructure.fee_type || 'fixed';
                    if (editFixedFee) editFixedFee.value = feeStructure.fixed_fee || 0;
                    if (editPercentageFee) editPercentageFee.value = feeStructure.percentage_fee || 0;
                    if (editMaxFee) editMaxFee.value = feeStructure.max_fee || 0;
                }
                updateEditFeeInputs();
            }

            const modalElement = document.getElementById('editSettingModal');
            if (modalElement) {
                new bootstrap.Modal(modalElement).show();
            }
        }

        function updateEditFeeInputs() {
            const feeType = document.getElementById('edit_fee_type');
            const fixedContainer = document.getElementById('edit_fixed_fee_container');
            const percentageContainer = document.getElementById('edit_percentage_fee_container');
            const maxContainer = document.getElementById('edit_max_fee_container');

            if (!feeType) return;
            const selectedType = feeType.value;

            if (selectedType === 'fixed') {
                if (fixedContainer) fixedContainer.style.display = 'block';
                if (percentageContainer) percentageContainer.style.display = 'none';
                if (maxContainer) maxContainer.style.display = 'none';
            } else if (selectedType === 'percentage') {
                if (fixedContainer) fixedContainer.style.display = 'none';
                if (percentageContainer) percentageContainer.style.display = 'block';
                if (maxContainer) maxContainer.style.display = 'none';
            } else if (selectedType === 'fixed_plus_percentage') {
                if (fixedContainer) fixedContainer.style.display = 'block';
                if (percentageContainer) percentageContainer.style.display = 'block';
                if (maxContainer) maxContainer.style.display = 'none';
            } else if (selectedType === 'percentage_capped') {
                if (fixedContainer) fixedContainer.style.display = 'none';
                if (percentageContainer) percentageContainer.style.display = 'block';
                if (maxContainer) maxContainer.style.display = 'block';
            }
            updateFeePreview();
        }

        function updateFeePreview() {
            const feeType = document.getElementById('edit_fee_type')?.value;
            const fixed = parseFloat(document.getElementById('edit_fixed_fee')?.value) || 0;
            const percent = parseFloat(document.getElementById('edit_percentage_fee')?.value) || 0;
            const cap = parseFloat(document.getElementById('edit_max_fee')?.value) || 0;

            const amounts = [10, 50, 100, 150];
            amounts.forEach(amount => {
                let fee = 0;
                if (feeType === 'fixed') fee = fixed;
                else if (feeType === 'percentage') fee = (amount * percent / 100);
                else if (feeType === 'fixed_plus_percentage') fee = fixed + (amount * percent / 100);
                else if (feeType === 'percentage_capped') {
                    fee = (amount * percent / 100);
                    if (cap > 0) fee = Math.min(fee, cap);
                }

                const previewElement = document.getElementById(`preview_${amount}`);
                if (previewElement) previewElement.textContent = `$${fee.toFixed(2)}`;
            });
        }

        document.addEventListener('DOMContentLoaded', function() {
            document.getElementById('edit_fee_type')?.addEventListener('change', updateEditFeeInputs);
            document.getElementById('edit_fixed_fee')?.addEventListener('input', updateFeePreview);
            document.getElementById('edit_percentage_fee')?.addEventListener('input', updateFeePreview);
            document.getElementById('edit_max_fee')?.addEventListener('input', updateFeePreview);
        });
    </script>
@endsection
