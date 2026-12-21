@php use Illuminate\Support\Facades\Auth; @endphp
<div class="leftside-menu">

    <!-- Logos -->
    <a href="{{route('admin.home')}}" class="logo logo-light">
        <span class="logo-lg"><img src="/logo.png" alt="logo"></span>
        <span class="logo-sm"><img src="/favicon.png" alt="small logo"></span>
    </a>

    <a href="{{route('admin.home')}}" class="logo logo-dark">
        <span class="logo-lg"><img src="/assets/front-end/assets/images/logo-dark.png" alt="dark logo"></span>
        <span class="logo-sm"><img src="/assets/front-end/assets/images/favicon.png" alt="small logo"></span>
    </a>

    <div class="button-sm-hover" data-bs-toggle="tooltip" data-bs-placement="right" title="Show Full Sidebar">
        <i class="ri-checkbox-blank-circle-line align-middle"></i>
    </div>
    <div class="button-close-fullsidebar">
        <i class="ri-close-fill align-middle"></i>
    </div>

    @php
        $currApp = config('app.name');
        $isAdmin = Auth::guard('admin')->check();
        $user = Auth::guard('admin')->user();

        // App Exclusion Lists
        $excludeUserManagement = [];
        $excludeKYC = [];
        $excludeTransactions = [];
        $excludeCards = [];
        $excludeWallet = [];
        $excludeAirtimeToCash = [];
        $excludeGiftCards = [];
        $excludeSecurity = [];
        $excludeSystemConfig = [];
        $excludeSupport = [];
        $excludeRewards = [];
        $excludeBanners = [];
        $excludeEsim = [];
        $excludeRevenues = [];
        $excludeCrypto = [];

        // Helper to check if user is Super/Dev OR has specific permission
        $hasAccess = function($permissions) use ($user) {
            return $user->hasRole(['super-admin', 'developer']) || $user->hasAnyPermission((array)$permissions);
        };
    @endphp

    <div class="h-100" id="leftside-menu-container" data-simplebar>
        <ul class="side-nav">

            <!-- ============================================================== -->
            <!-- 1. CORE & ANALYTICS -->
            <!-- ============================================================== -->
            <li class="side-nav-title">Core & Analytics</li>

            <li class="side-nav-item">
                <a href="{{ route('admin.home') }}"
                   class="side-nav-link"
                   style="{{ request()->routeIs('admin.home') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">
                    <i class="uil-home-alt" style="{{ request()->routeIs('admin.home') ? 'color: #2563eb !important;' : '' }}"></i>
                    <span> Dashboard </span>
                </a>
            </li>

            @if ($hasAccess('view transaction analytics'))
                <li class="side-nav-item">
                    <a href="{{ route('transactions.analytics') }}"
                       class="side-nav-link"
                       style="{{ request()->routeIs('transactions.analytics') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">
                        <i class="uil-chart-line" style="{{ request()->routeIs('transactions.analytics') ? 'color: #2563eb !important;' : '' }}"></i>
                        <span> Transaction Analytics </span>
                    </a>
                </li>
            @endif


            <!-- ============================================================== -->
            <!-- 2. USER & ACCESS MANAGEMENT -->
            <!-- ============================================================== -->
            <li class="side-nav-title mt-2">User & Access</li>

            @if (!in_array($currApp, $excludeUserManagement) && $hasAccess(['view all users', 'view user activity logs', 'manage account deletions']))
                @php
                    $isUsersActive = request()->routeIs('admin.management', 'active.users', 'suspended.users', 'admin.users.deleted', 'users.activity', 'admin.account-deletion.index');
                @endphp
                <li class="side-nav-item">
                    <a data-bs-toggle="collapse" href="#sidebarUsers"
                       class="side-nav-link {{ $isUsersActive ? '' : 'collapsed' }}"
                       aria-expanded="{{ $isUsersActive ? 'true' : 'false' }}"
                       style="{{ $isUsersActive ? 'color: #2563eb !important; font-weight: 650;' : '' }}">
                        <i class="uil-users-alt" style="{{ $isUsersActive ? 'color: #2563eb !important;' : '' }}"></i>
                        <span> User Management </span>
                        <span class="menu-arrow" style="{{ $isUsersActive ? 'color: #2563eb !important;' : '' }}"></span>
                    </a>
                    <div class="collapse {{ $isUsersActive ? 'show' : '' }}" id="sidebarUsers">
                        <ul class="side-nav-second-level pt-1">
                            @if($hasAccess('view all users'))
                                <li><a href="{{ route('admin.management') }}" style="{{ request()->routeIs('admin.management') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">All Users</a></li>
                                <li><a href="{{ route('active.users') }}" style="{{ request()->routeIs('active.users') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Active Users</a></li>
                                <li><a href="{{ route('suspended.users') }}" style="{{ request()->routeIs('suspended.users') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Suspended Users</a></li>
                                <li><a href="{{ route('admin.users.deleted') }}" style="{{ request()->routeIs('admin.users.deleted') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Deleted Users</a></li>
                            @endif
                            @if($hasAccess('view user activity logs'))
                                <li><a href="{{ route('users.activity') }}" style="{{ request()->routeIs('users.activity') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Activity Logs</a></li>
                            @endif
                            @if($hasAccess('manage account deletions'))
                                <li><a href="{{ route('admin.account-deletion.index') }}" style="{{ request()->routeIs('admin.account-deletion.index') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Deletion Requests</a></li>
                            @endif
                        </ul>
                    </div>
                </li>
            @endif

            @if (!in_array($currApp, $excludeKYC) && $hasAccess(['view kyc', 'manage kyc']))
                @php
                    $isKycActive = request()->routeIs('users.kyc', 'admin.kyc.tier1', 'admin.kyc.tier2', 'admin.kyc.tier3', 'admin.kyc.*', 'users.tier_*');
                @endphp
                <li class="side-nav-item">
                    <a data-bs-toggle="collapse" href="#sidebarKYC"
                       class="side-nav-link {{ $isKycActive ? '' : 'collapsed' }}"
                       aria-expanded="{{ $isKycActive ? 'true' : 'false' }}"
                       style="{{ $isKycActive ? 'color: #2563eb !important; font-weight: 650;' : '' }}">
                        <i class="uil-user-check" style="{{ $isKycActive ? 'color: #2563eb !important;' : '' }}"></i>
                        <span> KYC Management </span>
                        <span class="menu-arrow" style="{{ $isKycActive ? 'color: #2563eb !important;' : '' }}"></span>
                    </a>
                    <div class="collapse {{ $isKycActive ? 'show' : '' }}" id="sidebarKYC">
                        <ul class="side-nav-second-level pt-1">
                            <li><a href="{{ route('users.kyc') }}" style="{{ request()->routeIs('users.kyc') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Manage KYC</a></li>
                            <li><a href="{{ route('admin.kyc.tier1') }}" style="{{ request()->routeIs('admin.kyc.tier1') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Tier 1 (BVN)</a></li>
                            <li><a href="{{ route('admin.kyc.tier2') }}" style="{{ request()->routeIs('admin.kyc.tier2') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Tier 2 (Government ID)</a></li>
                            <li><a href="{{ route('admin.kyc.tier3') }}" style="{{ request()->routeIs('admin.kyc.tier3') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Tier 3 (Address/Passport)</a></li>
                        </ul>
                    </div>
                </li>
            @endif

            @if ($hasAccess('manage user roles'))
                @php
                    $isRolesActive = request()->routeIs('users.role', 'users.permission');
                @endphp
                <li class="side-nav-item">
                    <a data-bs-toggle="collapse" href="#sidebarRoles"
                       class="side-nav-link {{ $isRolesActive ? '' : 'collapsed' }}"
                       aria-expanded="{{ $isRolesActive ? 'true' : 'false' }}"
                       style="{{ $isRolesActive ? 'color: #2563eb !important; font-weight: 650;' : '' }}">
                        <i class="uil-shield-check" style="{{ $isRolesActive ? 'color: #2563eb !important;' : '' }}"></i>
                        <span> Roles & Permissions </span>
                        <span class="menu-arrow" style="{{ $isRolesActive ? 'color: #2563eb !important;' : '' }}"></span>
                    </a>
                    <div class="collapse {{ $isRolesActive ? 'show' : '' }}" id="sidebarRoles">
                        <ul class="side-nav-second-level pt-1">
                            <li><a href="{{ route('users.role') }}" style="{{ request()->routeIs('users.role') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">User Roles</a></li>
                            <li><a href="{{ route('users.permission') }}" style="{{ request()->routeIs('users.permission') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">User Permissions</a></li>
                        </ul>
                    </div>
                </li>
            @endif


            <!-- ============================================================== -->
            <!-- 3. FINANCIAL OPERATIONS & REPORTING -->
            <!-- ============================================================== -->
            <li class="side-nav-title mt-2">Financial Operations</li>

            @if (!in_array($currApp, $excludeTransactions) && $hasAccess(['view all transactions', 'view pending transactions']))
                @php
                    $isTxActive = request()->routeIs('all.transactions', 'pending.transactions', 'failed.transactions', 'successful.transactions');
                @endphp
                <li class="side-nav-item">
                    <a data-bs-toggle="collapse" href="#sidebarTransactions"
                       class="side-nav-link {{ $isTxActive ? '' : 'collapsed' }}"
                       aria-expanded="{{ $isTxActive ? 'true' : 'false' }}"
                       style="{{ $isTxActive ? 'color: #2563eb !important; font-weight: 650;' : '' }}">
                        <i class="uil-exchange-alt" style="{{ $isTxActive ? 'color: #2563eb !important;' : '' }}"></i>
                        <span> Transactions </span>
                        <span class="menu-arrow" style="{{ $isTxActive ? 'color: #2563eb !important;' : '' }}"></span>
                    </a>
                    <div class="collapse {{ $isTxActive ? 'show' : '' }}" id="sidebarTransactions">
                        <ul class="side-nav-second-level pt-1">
                            <li><a href="{{ route('all.transactions') }}" style="{{ request()->routeIs('all.transactions') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">All Transactions</a></li>
                            <li><a href="{{ route('pending.transactions') }}" style="{{ request()->routeIs('pending.transactions') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Pending Transactions</a></li>
                            <li><a href="{{ route('failed.transactions') }}" style="{{ request()->routeIs('failed.transactions') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Failed Transactions</a></li>
                            <li><a href="{{ route('successful.transactions') }}" style="{{ request()->routeIs('successful.transactions') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Successful Transactions</a></li>
                        </ul>
                    </div>
                </li>
            @endif

            @if (!in_array($currApp, $excludeWallet) && $hasAccess(['view wallet overview', 'view wallet funding']))
                @php
                    $isWalletActive = request()->routeIs('wallet-report', 'wallet-funding');
                @endphp
                <li class="side-nav-item">
                    <a data-bs-toggle="collapse" href="#sidebarWallet"
                       class="side-nav-link {{ $isWalletActive ? '' : 'collapsed' }}"
                       aria-expanded="{{ $isWalletActive ? 'true' : 'false' }}"
                       style="{{ $isWalletActive ? 'color: #2563eb !important; font-weight: 650;' : '' }}">
                        <i class="uil-wallet" style="{{ $isWalletActive ? 'color: #2563eb !important;' : '' }}"></i>
                        <span> Wallet Operations </span>
                        <span class="menu-arrow" style="{{ $isWalletActive ? 'color: #2563eb !important;' : '' }}"></span>
                    </a>
                    <div class="collapse {{ $isWalletActive ? 'show' : '' }}" id="sidebarWallet">
                        <ul class="side-nav-second-level pt-1">
                            <li><a href="{{ route('wallet-report') }}" style="{{ request()->routeIs('wallet-report') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Wallet Overview</a></li>
                            <li><a href="{{ route('wallet-funding') }}" style="{{ request()->routeIs('wallet-funding') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Wallet Funding Logs</a></li>
                        </ul>
                    </div>
                </li>
            @endif

            @if (!in_array($currApp, $excludeRevenues) && $hasAccess('view revenues'))
                @php
                    $openDiscrepanciesBadge = \App\Models\FinancialDiscrepancy::where('status', 'open')->count();
                    $isSweepsActive = request()->routeIs('revenue.sweeps.index', 'revenue.sweeps.analytics');
                @endphp

                <li class="side-nav-item">
                    <a data-bs-toggle="collapse" href="#sidebarRevenueSweeps"
                       class="side-nav-link {{ $isSweepsActive ? '' : 'collapsed' }}"
                       aria-expanded="{{ $isSweepsActive ? 'true' : 'false' }}"
                       style="{{ $isSweepsActive ? 'color: #2563eb !important; font-weight: 650;' : '' }}">
                        <i class="uil-money-insert" style="{{ $isSweepsActive ? 'color: #2563eb !important;' : '' }}"></i>
                        <span> Revenue Sweeps </span>
                        @if ($openDiscrepanciesBadge > 0)
                            <span class="badge bg-danger float-end">{{ $openDiscrepanciesBadge }}</span>
                        @else
                            <span class="menu-arrow" style="{{ $isSweepsActive ? 'color: #2563eb !important;' : '' }}"></span>
                        @endif
                    </a>
                    <div class="collapse {{ $isSweepsActive ? 'show' : '' }}" id="sidebarRevenueSweeps">
                        <ul class="side-nav-second-level pt-1">
                            <li>
                                <a href="{{ route('revenue.sweeps.analytics') }}" style="{{ request()->routeIs('revenue.sweeps.analytics') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">
                                    Analytics &amp; Reports
                                </a>
                            </li>
                            <li>
                                <a href="{{ route('revenue.sweeps.index') }}" style="{{ request()->routeIs('revenue.sweeps.index') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">
                                    Sweeps &amp; Discrepancies
                                </a>
                            </li>
                        </ul>
                    </div>
                </li>

                @php
                    $isWebhooksActive = request()->routeIs('payment.index');
                @endphp

                    <!-- Webhook Ingestion Logs -->
                <li class="side-nav-item">
                    <a data-bs-toggle="collapse" href="#sidebarWebhooks"
                       class="side-nav-link {{ $isWebhooksActive ? '' : 'collapsed' }}"
                       aria-expanded="{{ $isWebhooksActive ? 'true' : 'false' }}"
                       style="{{ $isWebhooksActive ? 'color: #3b82f6 !important; font-weight: 650;' : '' }}">
                        <i class="uil-rss" style="{{ $isWebhooksActive ? 'color: #3b82f6 !important;' : '' }}"></i>
                        <span> Webhook Events </span>
                        <span class="menu-arrow" style="{{ $isWebhooksActive ? 'color: #3b82f6 !important;' : '' }}"></span>
                    </a>
                    <div class="collapse {{ $isWebhooksActive ? 'show' : '' }}" id="sidebarWebhooks">
                        <ul class="side-nav-second-level pt-1">
                            <li>
                                <a href="{{ route('payment.index') }}"
                                   style="{{ request()->routeIs('payment.index') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">
                                    Payment Webhooks
                                </a>
                            </li>
                        </ul>
                    </div>
                </li>

                @php
                    $isRevenueReportsActive = request()->routeIs('bill.payment.revenue', 'payment.revenue', 'virtual.revenue');
                @endphp
                <li class="side-nav-item">
                    <a data-bs-toggle="collapse" href="#sidebarRevenue"
                       class="side-nav-link {{ $isRevenueReportsActive ? '' : 'collapsed' }}"
                       aria-expanded="{{ $isRevenueReportsActive ? 'true' : 'false' }}"
                       style="{{ $isRevenueReportsActive ? 'color: #2563eb !important; font-weight: 650;' : '' }}">
                        <i class="uil-chart-bar" style="{{ $isRevenueReportsActive ? 'color: #2563eb !important;' : '' }}"></i>
                        <span> Revenue Reports </span>
                        <span class="menu-arrow" style="{{ $isRevenueReportsActive ? 'color: #3b82f6 !important;' : '' }}"></span>
                    </a>
                    <div class="collapse {{ $isRevenueReportsActive ? 'show' : '' }}" id="sidebarRevenue">
                        <ul class="side-nav-second-level pt-1">
                            <li><a href="{{ route('bill.payment.revenue') }}" style="{{ request()->routeIs('bill.payment.revenue') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Bill Payments Revenue</a></li>
                            <li><a href="{{ route('payment.revenue') }}" style="{{ request()->routeIs('payment.revenue') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Transactions Revenue</a></li>
                            <li><a href="{{ route('virtual.revenue') }}" style="{{ request()->routeIs('virtual.revenue') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Virtual Cards Revenue</a></li>
                        </ul>
                    </div>
                </li>
            @endif



            @php
                $disbursementDiscrepancyTypes = [
                    'disbursement_uncertain_outcome',
                    'disbursement_duplicate_reference',
                    'insufficient_revenue_account_liquidity',
                    'provider_disbursement_reversed',
                    'provider_disbursement_rejected',
                ];
                $openDisburseDiscrepanciesBadge = \App\Models\FinancialDiscrepancy::where('status', 'open')
                    ->whereIn('discrepancy_type', $disbursementDiscrepancyTypes)
                    ->count();
                $isDisbursementsActive = request()->routeIs('user.disbursements.index', 'user.disbursements.analytics');
            @endphp

            <li class="side-nav-item">
                <a data-bs-toggle="collapse" href="#sidebarUserDisbursements"
                   class="side-nav-link {{ $isDisbursementsActive ? '' : 'collapsed' }}"
                   aria-expanded="{{ $isDisbursementsActive ? 'true' : 'false' }}"
                   style="{{ $isDisbursementsActive ? 'color: #2563eb !important; font-weight: 650;' : '' }}">
                    <i class="uil-money-withdrawal" style="{{ $isDisbursementsActive ? 'color: #2563eb !important;' : '' }}"></i>
                    <span> User Disbursements </span>
                    @if ($openDisburseDiscrepanciesBadge > 0)
                        <span class="badge bg-danger float-end">{{ $openDisburseDiscrepanciesBadge }}</span>
                    @else
                        <span class="menu-arrow" style="{{ $isDisbursementsActive ? 'color: #2563eb !important;' : '' }}"></span>
                    @endif
                </a>
                <div class="collapse {{ $isDisbursementsActive ? 'show' : '' }}" id="sidebarUserDisbursements">
                    <ul class="side-nav-second-level pt-1">
                        <li>
                            <a href="{{ route('user.disbursements.analytics') }}"
                               style="{{ request()->routeIs('user.disbursements.analytics') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">
                                Analytics &amp; Reports
                            </a>
                        </li>
                        <li>
                            <a href="{{ route('user.disbursements.index') }}"
                               style="{{ request()->routeIs('user.disbursements.index') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">
                                Payouts &amp; Discrepancies
                            </a>
                        </li>
                    </ul>
                </div>
            </li>


            <!-- ============================================================== -->
            <!-- 4. PRODUCTS & SERVICES -->
            <!-- ============================================================== -->
            <li class="side-nav-title mt-2">Products & Services</li>

            @if ($hasAccess('manage flights'))
                @php
                    $isFlightsActive = request()->routeIs('admin.flights.*');
                @endphp
                <li class="side-nav-item">
                    <a data-bs-toggle="collapse" href="#sidebarFlights"
                       class="side-nav-link {{ $isFlightsActive ? '' : 'collapsed' }}"
                       aria-expanded="{{ $isFlightsActive ? 'true' : 'false' }}"
                       style="{{ $isFlightsActive ? 'color: #2563eb !important; font-weight: 650;' : '' }}">
                        <i class="uil-plane" style="{{ $isFlightsActive ? 'color: #2563eb !important;' : '' }}"></i>
                        <span> Flight Transactions </span>
                        <span class="menu-arrow" style="{{ $isFlightsActive ? 'color: #3b82f6 !important;' : '' }}"></span>
                    </a>
                    <div class="collapse {{ $isFlightsActive ? 'show' : '' }}" id="sidebarFlights">
                        <ul class="side-nav-second-level pt-1">
                            <li><a href="{{ route('admin.flights.index') }}" style="{{ request()->routeIs('admin.flights.*') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">All Bookings</a></li>
                        </ul>
                    </div>
                </li>
            @endif

            @if ($hasAccess('manage fx conversions'))
                <li class="side-nav-item">
                    <a href="{{ route('admin.conversions.index') }}"
                       class="side-nav-link"
                       style="{{ request()->routeIs('admin.conversions.*') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">
                        <i class="uil-exchange" style="{{ request()->routeIs('admin.conversions.*') ? 'color: #3b82f6 !important;' : '' }}"></i>
                        <span> FX Conversions </span>
                    </a>
                </li>
            @endif

            @if (!in_array($currApp, $excludeCards) && $hasAccess(['manage virtual cards', 'manage naira cards']))
                @php
                    $isCardsActive = request()->routeIs('settings.index', 'all.virtual.users', 'virtual.deletion.request', 'naira-cards.index');
                @endphp
                <li class="side-nav-item">
                    <a data-bs-toggle="collapse" href="#sidebarCards"
                       class="side-nav-link {{ $isCardsActive ? '' : 'collapsed' }}"
                       aria-expanded="{{ $isCardsActive ? 'true' : 'false' }}"
                       style="{{ $isCardsActive ? 'color: #2563eb !important; font-weight: 650;' : '' }}">
                        <i class="uil-credit-card" style="{{ $isCardsActive ? 'color: #3b82f6 !important;' : '' }}"></i>
                        <span> Card Services </span>
                        <span class="menu-arrow" style="{{ $isCardsActive ? 'color: #3b82f6 !important;' : '' }}"></span>
                    </a>
                    <div class="collapse {{ $isCardsActive ? 'show' : '' }}" id="sidebarCards">
                        <ul class="side-nav-second-level pt-1">
                            <li><a href="{{ route('settings.index') }}" style="{{ request()->routeIs('settings.index') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Virtual Card Config</a></li>
                            <li><a href="{{ route('all.virtual.users') }}" style="{{ request()->routeIs('all.virtual.users') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Virtual Card Logs</a></li>
                            <li><a href="{{ route('virtual.deletion.request') }}" style="{{ request()->routeIs('virtual.deletion.request') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Deletion Requests</a></li>
                            <li><a href="{{ route('naira-cards.index') }}" style="{{ request()->routeIs('naira-cards.index') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Naira Cards</a></li>
                        </ul>
                    </div>
                </li>
            @endif

{{--            @if (!in_array($currApp, $excludeCrypto) && $hasAccess(['manage crypto providers', 'view crypto transactions']))--}}
{{--                @php--}}
{{--                    $isCryptoActive = request()->routeIs('crypto.providers.add', 'crypto.transactions.view');--}}
{{--                @endphp--}}
{{--                <li class="side-nav-item">--}}
{{--                    <a data-bs-toggle="collapse" href="#sidebarCrypto"--}}
{{--                       class="side-nav-link {{ $isCryptoActive ? '' : 'collapsed' }}"--}}
{{--                       aria-expanded="{{ $isCryptoActive ? 'true' : 'false' }}"--}}
{{--                       style="{{ $isCryptoActive ? 'color: #2563eb !important; font-weight: 650;' : '' }}">--}}
{{--                        <i class="uil-bitcoin" style="{{ $isCryptoActive ? 'color: #3b82f6 !important;' : '' }}"></i>--}}
{{--                        <span> Crypto Assets </span>--}}
{{--                        <span class="menu-arrow" style="{{ $isCryptoActive ? 'color: #3b82f6 !important;' : '' }}"></span>--}}
{{--                    </a>--}}
{{--                    <div class="collapse {{ $isCryptoActive ? 'show' : '' }}" id="sidebarCrypto">--}}
{{--                        <ul class="side-nav-second-level pt-1">--}}
{{--                            <li><a href="{{ route('crypto.providers.add') }}" style="{{ request()->routeIs('crypto.providers.add') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Add Provider</a></li>--}}
{{--                            <li><a href="{{ route('crypto.transactions.view') }}" style="{{ request()->routeIs('crypto.transactions.view') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">View Crypto Transactions</a></li>--}}
{{--                        </ul>--}}
{{--                    </div>--}}
{{--                </li>--}}
{{--            @endif--}}

            @if (!in_array($currApp, $excludeCards) && $hasAccess(['manage gift-cards', 'manage airtime to cash']))
                @php
                    $isExchangeActive = request()->routeIs('airtime_to_cash', 'airtime_to_cash_records', 'gift-cards.listing', 'gift-cards');
                @endphp
                <li class="side-nav-item">
                    <a data-bs-toggle="collapse" href="#sidebarExchange"
                       class="side-nav-link {{ $isExchangeActive ? '' : 'collapsed' }}"
                       aria-expanded="{{ $isExchangeActive ? 'true' : 'false' }}"
                       style="{{ $isExchangeActive ? 'color: #2563eb !important; font-weight: 650;' : '' }}">
                        <i class="uil-repeat" style="{{ $isExchangeActive ? 'color: #3b82f6 !important;' : '' }}"></i>
                        <span> Exchange Services </span>
                        <span class="menu-arrow" style="{{ $isExchangeActive ? 'color: #3b82f6 !important;' : '' }}"></span>
                    </a>
                    <div class="collapse {{ $isExchangeActive ? 'show' : '' }}" id="sidebarExchange">
                        <ul class="side-nav-second-level pt-1">
                            <li><a href="{{ route('airtime_to_cash') }}" style="{{ request()->routeIs('airtime_to_cash') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Airtime to Cash Config</a></li>
                            <li><a href="{{ route('airtime_to_cash_records') }}" style="{{ request()->routeIs('airtime_to_cash_records') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Airtime Records</a></li>
                            <li><a href="{{ route('gift-cards.listing') }}" style="{{ request()->routeIs('gift-cards.listing') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">GiftCard Types</a></li>
                            <li><a href="{{ route('gift-cards') }}" style="{{ request()->routeIs('gift-cards') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">GiftCard Records</a></li>
                        </ul>
                    </div>
                </li>
            @endif

{{--            @if (!in_array($currApp, $excludeEsim) && $hasAccess('manage esim'))--}}
{{--                <li class="side-nav-item">--}}
{{--                    <a href="{{ route('esim.settings.index') }}"--}}
{{--                       class="side-nav-link"--}}
{{--                       style="{{ request()->routeIs('esim.settings.index') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">--}}
{{--                        <i class="ri-sim-card-line" style="{{ request()->routeIs('esim.settings.index') ? 'color: #3b82f6 !important;' : '' }}"></i>--}}
{{--                        <span> eSIM Management </span>--}}
{{--                    </a>--}}
{{--                </li>--}}
{{--            @endif--}}

            @if ($hasAccess('manage migrations'))
                @php
                    $isMigrationActive = request()->routeIs('migration_refunds');
                @endphp
                <li class="side-nav-item">
                    <a data-bs-toggle="collapse" href="#sidebarMigration"
                       class="side-nav-link {{ $isMigrationActive ? '' : 'collapsed' }}"
                       aria-expanded="{{ $isMigrationActive ? 'true' : 'false' }}"
                       style="{{ $isMigrationActive ? 'color: #3b82f6 !important; font-weight: 650;' : '' }}">
                        <i class="uil-refresh" style="{{ $isMigrationActive ? 'color: #3b82f6 !important;' : '' }}"></i>
                        <span> Migration Management </span>
                        <span class="menu-arrow" style="{{ $isMigrationActive ? 'color: #3b82f6 !important;' : '' }}"></span>
                    </a>
                    <div class="collapse {{ $isMigrationActive ? 'show' : '' }}" id="sidebarMigration">
                        <ul class="side-nav-second-level pt-1">
                            <li><a href="{{ route('migration_refunds') }}" style="{{ request()->routeIs('migration_refunds') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Refunded Users</a></li>
                        </ul>
                    </div>
                </li>

                <li class="side-nav-item">
                    <a href="{{ route('admin.restricted-users.index') }}"
                       class="side-nav-link"
                       style="{{ request()->routeIs('admin.restricted-users.*') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">
                        <i class="uil-user-exclamation" style="{{ request()->routeIs('admin.restricted-users.*') ? 'color: #3b82f6 !important;' : '' }}"></i>
                        <span> Restricted Users </span>
                    </a>
                </li>
            @endif


            <!-- ============================================================== -->
            <!-- 5. MARKETING & COMMUNICATIONS -->
            <!-- ============================================================== -->
            <li class="side-nav-title mt-2">Marketing & Engagement</li>

            @if($hasAccess(['send announcements', 'view notifications', 'manage banners']))
                @php
                    $isMarketingActive = request()->routeIs('broadcast-message', 'announcement', 'banners.index', 'user.notification', 'admin.push-notification.settings.*');
                @endphp
                <li class="side-nav-item">
                    <a data-bs-toggle="collapse" href="#sidebarMarketing"
                       class="side-nav-link {{ $isMarketingActive ? '' : 'collapsed' }}"
                       aria-expanded="{{ $isMarketingActive ? 'true' : 'false' }}"
                       style="{{ $isMarketingActive ? 'color: #3b82f6 !important; font-weight: 650;' : '' }}">
                        <i class="uil-megaphone" style="{{ $isMarketingActive ? 'color: #3b82f6 !important;' : '' }}"></i>
                        <span> Communications </span>
                        <span class="menu-arrow" style="{{ $isMarketingActive ? 'color: #3b82f6 !important;' : '' }}"></span>
                    </a>
                    <div class="collapse {{ $isMarketingActive ? 'show' : '' }}" id="sidebarMarketing">
                        <ul class="side-nav-second-level pt-1">
                            <li><a href="{{ route('broadcast-message') }}" style="{{ request()->routeIs('broadcast-message') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Announcements</a></li>
                            <li><a href="{{ route('announcement') }}" style="{{ request()->routeIs('announcement') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">In-App Popups</a></li>
                            <li><a href="{{ route('banners.index') }}" style="{{ request()->routeIs('banners.index') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">App Banners</a></li>
                            <li><a href="{{ route('user.notification') }}" style="{{ request()->routeIs('user.notification') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Notifications</a></li>
                            <li><a href="{{ route('admin.push-notification.settings.index') }}" style="{{ request()->routeIs('admin.push-notification.settings.*') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Push Settings (Firebase)</a></li>
                        </ul>
                    </div>
                </li>
            @endif

            @if (!in_array($currApp, $excludeRewards) && $hasAccess('view rewards'))
                @php
                    $isRewardsActive = request()->routeIs('rewards.index', 'rewards.transactions');
                @endphp
                <li class="side-nav-item">
                    <a data-bs-toggle="collapse" href="#sidebarRewards"
                       class="side-nav-link {{ $isRewardsActive ? '' : 'collapsed' }}"
                       aria-expanded="{{ $isRewardsActive ? 'true' : 'false' }}"
                       style="{{ $isRewardsActive ? 'color: #3b82f6 !important; font-weight: 650;' : '' }}">
                        <i class="uil-gift" style="{{ $isRewardsActive ? 'color: #3b82f6 !important;' : '' }}"></i>
                        <span> Referrals & Rewards </span>
                        <span class="menu-arrow" style="{{ $isRewardsActive ? 'color: #3b82f6 !important;' : '' }}"></span>
                    </a>
                    <div class="collapse {{ $isRewardsActive ? 'show' : '' }}" id="sidebarRewards">
                        <ul class="side-nav-second-level pt-1">
                            <li><a href="{{ route('rewards.index') }}" style="{{ request()->routeIs('rewards.index') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Dashboard</a></li>
                            <li><a href="{{ route('rewards.transactions') }}" style="{{ request()->routeIs('rewards.transactions') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">Reward Transactions</a></li>
                        </ul>
                    </div>
                </li>
            @endif


            <!-- ============================================================== -->
            <!-- 6. SYSTEM CONFIGURATION & SECURITY -->
            <!-- ============================================================== -->
            <li class="side-nav-title mt-2">System Config & Security</li>

            @if($hasAccess('view fraudulent transaction reports'))
                <li class="side-nav-item">
                    <a href="{{ route('wallet-transactions.fraud.checks') }}"
                       class="side-nav-link"
                       style="{{ request()->routeIs('wallet-transactions.fraud.checks') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">
                        <i class="uil-shield-check" style="{{ request()->routeIs('wallet-transactions.fraud.checks') ? 'color: #3b82f6 !important;' : '' }}"></i>
                        <span> Fraud Monitoring </span>
                    </a>
                </li>
            @endif

            @if($hasAccess('manage settings'))
                <li class="side-nav-item">
                    <a href="{{ route('user.settings') }}"
                       class="side-nav-link"
                       style="{{ request()->routeIs('user.settings') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">
                        <i class="uil-cog" style="{{ request()->routeIs('user.settings') ? 'color: #3b82f6 !important;' : '' }}"></i>
                        <span> General Settings </span>
                    </a>
                </li>

                <!-- Financial Rates & Fees -->
                <li class="side-nav-item">
                    <a href="{{ route('transaction.fee') }}"
                       class="side-nav-link"
                       style="{{ request()->routeIs('transaction.fee') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">
                        <i class="uil-receipt-alt" style="{{ request()->routeIs('transaction.fee') ? 'color: #3b82f6 !important;' : '' }}"></i>
                        <span> Transaction Fees </span>
                    </a>
                </li>
                <li class="side-nav-item">
                    <a href="{{ route('delivery.fee') }}"
                       class="side-nav-link"
                       style="{{ request()->routeIs('delivery.fee') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">
                        <i class="uil-truck" style="{{ request()->routeIs('delivery.fee') ? 'color: #3b82f6 !important;' : '' }}"></i>
                        <span> Delivery Fees </span>
                    </a>
                </li>
                <li class="side-nav-item">
                    <a href="{{ route('dollar_rate') }}"
                       class="side-nav-link"
                       style="{{ request()->routeIs('dollar_rate') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">
                        <i class="uil-dollar-sign-alt" style="{{ request()->routeIs('dollar_rate') ? 'color: #3b82f6 !important;' : '' }}"></i>
                        <span> Currency Rates </span>
                    </a>
                </li>
{{--                <li class="side-nav-item">--}}
{{--                    <a href="{{ route('all.epin.rate') }}"--}}
{{--                       class="side-nav-link"--}}
{{--                       style="{{ request()->routeIs('all.epin.rate') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">--}}
{{--                        <i class="uil-ticket" style="{{ request()->routeIs('all.epin.rate') ? 'color: #3b82f6 !important;' : '' }}"></i>--}}
{{--                        <span> E-Pin Rates </span>--}}
{{--                    </a>--}}
{{--                </li>--}}

                <li class="side-nav-item">
                    <a href="{{ route('set_preferred_provider') }}"
                       class="side-nav-link"
                       style="{{ request()->routeIs('set_preferred_provider') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">
                        <i class="uil-sliders-v-alt" style="{{ request()->routeIs('set_preferred_provider') ? 'color: #3b82f6 !important;' : '' }}"></i>
                        <span> Preferred Provider </span>
                    </a>
                </li>
                <li class="side-nav-item">
                    <a href="{{ route('set_payment_services') }}"
                       class="side-nav-link"
                       style="{{ request()->routeIs('set_payment_services') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">
                        <i class="uil-server-network" style="{{ request()->routeIs('set_payment_services') ? 'color: #3b82f6 !important;' : '' }}"></i>
                        <span> Payment Services </span>
                    </a>
                </li>

                <!-- Compliance & Limits -->
                <li class="side-nav-item">
                    <a href="{{ route('kyc.configure') }}"
                       class="side-nav-link"
                       style="{{ request()->routeIs('kyc.configure') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">
                        <i class="uil-user-check" style="{{ request()->routeIs('kyc.configure') ? 'color: #3b82f6 !important;' : '' }}"></i>
                        <span> Configure KYC Rules </span>
                    </a>
                </li>
                <li class="side-nav-item">
                    <a href="{{ route('tier_settings') }}"
                       class="side-nav-link"
                       style="{{ request()->routeIs('tier_settings') ? 'background: #eef2ff !important; color: #2563eb !important; border-radius: 5px; font-weight: 500;' : '' }}">
                        <i class="uil-layer-group" style="{{ request()->routeIs('tier_settings') ? 'color: #3b82f6 !important;' : '' }}"></i>
                        <span> Tier Limits </span>
                    </a>
                </li>
            @endif

        </ul>
        <div class="clearfix"></div>
    </div>
</div>
