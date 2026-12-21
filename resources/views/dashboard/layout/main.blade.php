<!DOCTYPE html>
<html lang="en">


<head>
    <meta charset="utf-8" />
    <title>@yield('title', config('app.name') . ' Dashboard')</title>

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <!-- App favicon -->
    <link rel="shortcut icon" href="/logo.png">

    <!-- Datatables css -->
    <link href="/assets/front-end/assets/vendor/datatables/responsive.bootstrap5.min.css" rel="stylesheet" type="text/css">
    <!-- For checkbox Select-->
    <link href="/assets/front-end/assets/vendor/datatables/select.bootstrap5.min.css" rel="stylesheet" type="text/css">
    <!-- For Buttons -->
    <link href="/assets/front-end/assets/vendor/datatables/buttons.bootstrap5.min.css" rel="stylesheet" type="text/css">
    <!-- Fixe header-->
    <link href="/assets/front-end/assets/vendor/datatables/fixedHeader.bootstrap5.min.css" rel="stylesheet" type="text/css">

    <!-- Daterangepicker css -->
    <link href="/assets/front-end/assets/vendor/daterangepicker/daterangepicker.css" rel="stylesheet" type="text/css">

    <!-- Vector Map css -->
    <link href="/assets/front-end/assets/vendor/jsvectormap/jsvectormap.min.css" rel="stylesheet" type="text/css">

    <!-- Theme Config Js -->
    <script src="/assets/front-end/assets/js/hyper-config.js"></script>

    <!-- Vendor css -->
    <link href="/assets/front-end/assets/css/vendor.min.css" rel="stylesheet" type="text/css" />

    <!-- App css -->
    <link href="/assets/front-end/assets/css/app.min.css" rel="stylesheet" type="text/css" id="app-style" />
    <link href="/assets/front-end/assets/style.css" rel="stylesheet" type="text/css" />

    <!-- Icons css -->
    <link href="/assets/front-end/assets/css/unicons/css/unicons.css" rel="stylesheet" type="text/css" />
    <link href="/assets/front-end/assets/css/remixicon/remixicon.css" rel="stylesheet" type="text/css" />
    <link href="/assets/front-end/assets/css/mdi/css/materialdesignicons.min.css" rel="stylesheet" type="text/css" />
    @if (config('app.name') === 'BillPay')
        <style>
            :root {
                --ct-primary: #fa5c7c;
                --ct-primary-rgb: 250, 92, 124;
                --ct-primary-text-emphasis: #642532;
                --ct-primary-bg-subtle: #ffeff2;
                --ct-primary-border-subtle: #fdbecb;
            }
            .btn-primary {
                --ct-btn-color: #fff;
                --ct-btn-bg: var(--ct-primary);
                --ct-btn-border-color: var(--ct-primary);
                --ct-btn-hover-color: #fff;
                --ct-btn-hover-bg: #e75573;
                --ct-btn-hover-border-color: #e75573;
                --ct-btn-focus-shadow-rgb: 251, 116, 144;
                --ct-btn-active-color: #fff;
                --ct-btn-active-bg: #e75573;
                --ct-btn-active-border-color: #e75573;
                --ct-btn-disabled-bg: var(--ct-primary);
                --ct-btn-disabled-border-color: var(--ct-primary);
                -webkit-box-shadow: 0 2px 6px 0 rgba(250, 92, 124, 0.5);
                box-shadow: 0 2px 6px 0 rgba(250, 92, 124, 0.5);
            }
            .btn-soft-primary {
                --ct-btn-color: var(--ct-primary);
                --ct-btn-bg: var(--ct-primary-bg-subtle);
                --ct-btn-hover-color: #fff;
                --ct-btn-hover-bg: var(--ct-primary);
                --ct-btn-hover-border-color: var(--ct-primary);
            }
            a {
                color: var(--ct-primary);
            }
            .text-primary {
                color: var(--ct-primary) !important;
            }
            .page-link.active, .active > .page-link {
                background-color: var(--ct-primary);
                border-color: var(--ct-primary);
            }
            .form-check-input:checked {
                background-color: var(--ct-primary);
                border-color: var(--ct-primary);
            }
            .progress-bar {
                background-color: var(--ct-primary);
            }
            .list-group-item.active {
                background-color: var(--ct-primary);
                border-color: var(--ct-primary);
            }
            .nav-tabs.nav-bordered li a.active {
                border-bottom-color: var(--ct-primary);
            }
            .dropdown-item.active, .dropdown-item:active {
                background-color: var(--ct-primary);
            }
        </style>
    @endif
    @stack('styles')
</head>

<body>
<div class="wrapper">
    @include('dashboard.component.topbar')
    @include('dashboard.component.sidebar')

    @yield('content')
</div>

<!-- Vendor js -->
<script src="/assets/front-end/assets/js/vendor.min.js"></script>

<!-- App js -->
<script src="/assets/front-end/assets/js/app.js"></script>

<!-- Daterangepicker js -->
<script src="/assets/front-end/assets/vendor/moment/moment.min.js"></script>
<script src="/assets/front-end/assets/vendor/daterangepicker/daterangepicker.js"></script>

<!-- Apex Charts js -->
<script src="/assets/front-end/assets/vendor/apexcharts/apexcharts.min.js"></script>

<!-- Vector Map Js -->
<script src="/assets/front-end/assets/vendor/jsvectormap/jsvectormap.min.js"></script>
<script src="/assets/front-end/assets/vendor/jsvectormap/world-merc.js"></script>
<script src="/assets/front-end/assets/vendor/jsvectormap/world.js"></script>

<!-- Datatables js -->
<script src="/assets/front-end/assets/vendor/datatables/dataTables.min.js"></script>
<script src="/assets/front-end/assets/vendor/datatables/dataTables.bootstrap5.min.js"></script>
<script src="/assets/front-end/assets/vendor/datatables/dataTables.responsive.min.js"></script>
<script src="/assets/front-end/assets/vendor/datatables/responsive.bootstrap5.min.js"></script>
<!-- Datatable Custom js -->
<script src="/assets/front-end/assets/js/pages/demo.datatable-init.js"></script>

<!-- Dashboard App js -->
<script src="/assets/front-end/assets/js/pages/demo.dashboard.js"></script>
<script src="/script.js"></script>

<script type="text/javascript">

    function linkTypeCheck() {
        if (document.getElementById('external').checked) {
            document.getElementById('ifExternal').style.visibility = 'visible';
            document.getElementById('ifExternal').style.display = 'block';
        } else {
            document.getElementById('ifExternal').style.visibility = 'hidden';
            document.getElementById('ifExternal').style.display = 'none';
        }
    }

</script>

@stack('scripts')
</body>



</html>
