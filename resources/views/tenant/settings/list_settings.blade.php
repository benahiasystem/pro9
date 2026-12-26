@extends('tenant.layouts.app')

@push('styles')
{{-- Iconos de @tabler/icons, variante outline.
MIT License

Copyright (c) 2020-2026 Paweł Kuna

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
--}}
<style>
.card-report-links { list-style: none; padding-left: 0; }
.card-report-links .settings-icon {
    width: 1.1rem; height: 1.1rem; margin-right: 8px; vertical-align: -0.18em; opacity: 0.85;
    fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round;
}
</style>
@endpush

@section('content')
    <?php
    use App\Models\Tenant\Configuration;
    $configuration = Configuration::first();
    ?>
<div class="page-header pr-0">
    <span class="module-title-marker" data-page-title="Configuración"></span>
    <h2>
        <a href="/dashboard">
            <i class="fas fa-home"></i>
        </a>
    </h2>
    <ol class="breadcrumbs">
        <li class="active">
            <span>Dashboard</span>
        </li>
        <li>
            <span class="text-muted">Configuración</span>
        </li>
    </ol>
</div>

<div class="row tab-content-default row-new bg-transparent border-0" style="background: transparent !important;">
    <div class="col-6 col-lg-4 mb-4">
        <div class="card card-dashboard card-reports">
            <div class="card-body">
                <h6 class="card-title">General</h6>
                <ul class="card-report-links">
                    @if($user->type != 'integrator')
                    <li>
                        <a href="{{ url('list-banks') }}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M3 21l18 0" /><path d="M3 10l18 0" /><path d="M5 6l7 -3l7 3" /><path d="M4 10l0 11" /><path d="M20 10l0 11" /><path d="M8 14l0 3" /><path d="M12 14l0 3" /><path d="M16 14l0 3" /></svg>Listado de bancos</a>
                    </li>
                    <li>
                        <a href="{{url('list-bank-accounts')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M17 8v-3a1 1 0 0 0 -1 -1h-10a2 2 0 0 0 0 4h12a1 1 0 0 1 1 1v3m0 4v3a1 1 0 0 1 -1 1h-12a2 2 0 0 1 -2 -2v-12" /><path d="M20 12v4h-4a2 2 0 0 1 0 -4h4" /></svg>Listado de cuentas bancarias</a>
                    </li>
                    <li>
                        <a href="{{url('list-currencies')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M16.7 8a3 3 0 0 0 -2.7 -2h-4a3 3 0 0 0 0 6h4a3 3 0 0 1 0 6h-4a3 3 0 0 1 -2.7 -2" /><path d="M12 3v3m0 12v3" /></svg>Lista de monedas</a>
                    </li>
                    <li>
                        <a href="{{url('list-platforms')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M4 5a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v4a1 1 0 0 1 -1 1h-4a1 1 0 0 1 -1 -1l0 -4" /><path d="M4 15a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v4a1 1 0 0 1 -1 1h-4a1 1 0 0 1 -1 -1l0 -4" /><path d="M14 15a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v4a1 1 0 0 1 -1 1h-4a1 1 0 0 1 -1 -1l0 -4" /><path d="M14 7l6 0" /><path d="M17 4l0 6" /></svg>Plataformas</a>
                    </li>
                    @if(in_array('production_app', $vc_modules) && $configuration->isShowExtraInfoToItem())
                        <li>
                            <a href="{{route('extra_info_items.index')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M13 5h8" /><path d="M13 9h5" /><path d="M13 15h8" /><path d="M13 19h5" /><path d="M3 5a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v4a1 1 0 0 1 -1 1h-4a1 1 0 0 1 -1 -1l0 -4" /><path d="M3 15a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v4a1 1 0 0 1 -1 1h-4a1 1 0 0 1 -1 -1l0 -4" /></svg>Datos extra de items</a>
                        </li>
                    @endif
                    @endif
                </ul>
            </div>
        </div>
    </div>
    @if(!empty($companyMenu))
    <div class="col-6 col-lg-4 mb-4">
        <div class="card card-dashboard card-reports">
            <div class="card-body">
                <h6 class="card-title">Empresa</h6>
                <ul class="card-report-links">
                    <li>
                        <a href="{{route('tenant.companies.create')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M3 21l18 0" /><path d="M9 8l1 0" /><path d="M9 12l1 0" /><path d="M9 16l1 0" /><path d="M14 8l1 0" /><path d="M14 12l1 0" /><path d="M14 16l1 0" /><path d="M5 21v-16a2 2 0 0 1 2 -2h10a2 2 0 0 1 2 2v16" /></svg>Empresa</a>
                    </li>
                    <li>
                        <a href="{{route('tenant.bussiness_turns.index')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M3 9a2 2 0 0 1 2 -2h14a2 2 0 0 1 2 2v9a2 2 0 0 1 -2 2h-14a2 2 0 0 1 -2 -2l0 -9" /><path d="M8 7v-2a2 2 0 0 1 2 -2h4a2 2 0 0 1 2 2v2" /><path d="M12 12l0 .01" /><path d="M3 13a20 20 0 0 0 18 0" /></svg>Giro de negocio</a>
                    </li>
                    <li>
                        <a href="{{route('tenant.advanced.index')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M10.325 4.317c.426 -1.756 2.924 -1.756 3.35 0a1.724 1.724 0 0 0 2.573 1.066c1.543 -.94 3.31 .826 2.37 2.37a1.724 1.724 0 0 0 1.065 2.572c1.756 .426 1.756 2.924 0 3.35a1.724 1.724 0 0 0 -1.066 2.573c.94 1.543 -.826 3.31 -2.37 2.37a1.724 1.724 0 0 0 -2.572 1.065c-.426 1.756 -2.924 1.756 -3.35 0a1.724 1.724 0 0 0 -2.573 -1.066c-1.543 .94 -3.31 -.826 -2.37 -2.37a1.724 1.724 0 0 0 -1.065 -2.572c-1.756 -.426 -1.756 -2.924 0 -3.35a1.724 1.724 0 0 0 1.066 -2.573c-.94 -1.543 .826 -3.31 2.37 -2.37c1 .608 2.296 .07 2.572 -1.065" /><path d="M9 12a3 3 0 1 0 6 0a3 3 0 0 0 -6 0" /></svg>Avanzado</a>
                    </li>
                    <li>
                        <a href="{{route('tenant.advanced.index')}}?tab=mail"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M3 7a2 2 0 0 1 2 -2h14a2 2 0 0 1 2 2v10a2 2 0 0 1 -2 2h-14a2 2 0 0 1 -2 -2v-10" /><path d="M3 7l9 6l9 -6" /></svg>Configuración de correo</a>
                    </li>
                    <li>
                        <a href="{{route('tenant.payment.generate.index')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M9 15l6 -6" /><path d="M11 6l.463 -.536a5 5 0 0 1 7.071 7.072l-.534 .464" /><path d="M13 18l-.397 .534a5.068 5.068 0 0 1 -7.127 0a4.972 4.972 0 0 1 0 -7.071l.524 -.463" /></svg>Generador de link de pago</a>
                    </li>
                    @if($showStorefrontSettings)
                        <li>
                            <a href="{{route('tenant_ecommerce_configuration')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M4 19a2 2 0 1 0 4 0a2 2 0 1 0 -4 0" /><path d="M15 19a2 2 0 1 0 4 0a2 2 0 1 0 -4 0" /><path d="M17 17h-11v-14h-2" /><path d="M6 5l14 1l-1 7h-13" /></svg>Tienda Virtual/Restaurante</a>
                        </li>
                    @endif
                    <li>
                        <a href="{{route('tenant.whatsapp_bot.configuration')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M3 21l1.65 -3.8a9 9 0 1 1 3.4 2.9l-5.05 .9" /><path d="M9 10a.5 .5 0 0 0 1 0v-1a.5 .5 0 0 0 -1 0v1a5 5 0 0 0 5 5h1a.5 .5 0 0 0 0 -1h-1a.5 .5 0 0 0 0 1" /></svg>WhatsApp</a>
                    </li>
                </ul>
            </div>
        </div>
    </div>
    @endif
    <div class="col-6 col-lg-4 mb-4">
        <div class="card card-dashboard card-reports">
            <div class="card-body">
                {{-- ########## INICIO CAMBIO NELSON: RETIRO PALABRA SUNAT --}}
                <h6 class="card-title">LISTADOS</h6>
                {{-- ######### FIN CAMBIO NELSON: RETIRO PALABRA SUNAT --}}
                <ul class="card-report-links">
                    @if($user->type != 'integrator')
                    <li>
                        <a href="{{url('list-attributes')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M6.5 7.5a1 1 0 1 0 2 0a1 1 0 1 0 -2 0" /><path d="M3 6v5.172a2 2 0 0 0 .586 1.414l7.71 7.71a2.41 2.41 0 0 0 3.408 0l5.592 -5.592a2.41 2.41 0 0 0 0 -3.408l-7.71 -7.71a2 2 0 0 0 -1.414 -.586h-5.172a3 3 0 0 0 -3 3" /></svg>Listado de Atributos</a>
                    </li>
                    {{-- ########## INICIO CAMBIO CATÁLOGOS DE NOMBRES --}}
                    {{-- El catálogo peruano de detracciones fue retirado. --}}
                    {{-- ######### FIN CAMBIO CATÁLOGOS DE NOMBRES --}}
                    <li>
                        <a href="{{url('list-units')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M5 4h14a1 1 0 0 1 1 1v5a1 1 0 0 1 -1 1h-7a1 1 0 0 0 -1 1v7a1 1 0 0 1 -1 1h-5a1 1 0 0 1 -1 -1v-14a1 1 0 0 1 1 -1" /><path d="M4 8l2 0" /><path d="M4 12l3 0" /><path d="M4 16l2 0" /><path d="M8 4l0 2" /><path d="M12 4l0 3" /><path d="M16 4l0 2" /></svg>Listado de unidades</a>
                    </li>
                    <li>
                        <a href="{{url('list-item-affectations')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M16 17a1 1 0 1 0 2 0a1 1 0 1 0 -2 0" /><path d="M6 7a1 1 0 1 0 2 0a1 1 0 1 0 -2 0" /><path d="M6 18l12 -12" /></svg>Listado de afectación por producto
                        </a>
                    </li>
                    <li>
                        <a href="{{url('list-operation-types')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M3.5 5.5l1.5 1.5l2.5 -2.5" /><path d="M3.5 11.5l1.5 1.5l2.5 -2.5" /><path d="M3.5 17.5l1.5 1.5l2.5 -2.5" /><path d="M11 6l9 0" /><path d="M11 12l9 0" /><path d="M11 18l9 0" /></svg>Listado de tipos de operacion
                        </a>
                    </li>
                    <li>
                        <a href="{{url('list-transfer-reason-types')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M20 10h-16l5.5 -6" /><path d="M4 14h16l-5.5 6" /></svg>Tipos de motivos de transferencias</a>
                    </li>
                    @endif
                </ul>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-4 mb-4">
        <div class="card card-dashboard card-reports">
            <div class="card-body">
                <h6 class="card-title">Ingresos / Egresos</h6>
                <ul class="card-report-links">
                    @if($user->type != 'integrator')
                    <li>
                        <a href="{{url('list-payment-methods')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M9 12a3 3 0 1 0 6 0a3 3 0 0 0 -6 0" /><path d="M3 8a2 2 0 0 1 2 -2h14a2 2 0 0 1 2 2v8a2 2 0 0 1 -2 2h-14a2 2 0 0 1 -2 -2l0 -8" /><path d="M18 12h.01" /><path d="M6 12h.01" /></svg>Métodos de pago - ingreso / gastos</a>
                    </li>
                    <li>
                        <a href="{{url('list-incomes')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M7 15h-3a1 1 0 0 1 -1 -1v-8a1 1 0 0 1 1 -1h12a1 1 0 0 1 1 1v3" /><path d="M7 10a1 1 0 0 1 1 -1h12a1 1 0 0 1 1 1v8a1 1 0 0 1 -1 1h-12a1 1 0 0 1 -1 -1l0 -8" /><path d="M12 14a2 2 0 1 0 4 0a2 2 0 0 0 -4 0" /></svg>Motivos de ingresos / Gastos</a>
                    </li>
                    @endif
                    @if($user->type != 'integrator')
                    <li>
                        <a href="{{url('list-vouchers-type')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M5 21v-16a2 2 0 0 1 2 -2h10a2 2 0 0 1 2 2v16l-3 -2l-2 2l-2 -2l-2 2l-2 -2l-3 2" /><path d="M14 8h-2.5a1.5 1.5 0 0 0 0 3h1a1.5 1.5 0 0 1 0 3h-2.5m2 0v1.5m0 -9v1.5" /></svg>Tipos de comprobantes INGRESOS Y GASTOS</a>
                    </li>
                    @endif
                </ul>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-4 mb-4">
        <div class="card card-dashboard card-reports">
            <div class="card-body">
                <h6 class="card-title">Plantillas PDF</h6>
                <ul class="card-report-links">
                    <li>
                        <a href="{{route('tenant.advanced.pdf_templates')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M14 3v4a1 1 0 0 0 1 1h4" /><path d="M5 12v-7a2 2 0 0 1 2 -2h7l5 5v4" /><path d="M5 18h1.5a1.5 1.5 0 0 0 0 -3h-1.5v6" /><path d="M17 18h2" /><path d="M20 15h-3v6" /><path d="M11 15v6h1a2 2 0 0 0 2 -2v-2a2 2 0 0 0 -2 -2h-1" /></svg>PDF</a>
                    </li>
                    <li>
                        <a href="{{route('tenant.advanced.pdf_ticket_templates')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M15 5l0 2" /><path d="M15 11l0 2" /><path d="M15 17l0 2" /><path d="M5 5h14a2 2 0 0 1 2 2v3a2 2 0 0 0 0 4v3a2 2 0 0 1 -2 2h-14a2 2 0 0 1 -2 -2v-3a2 2 0 0 0 0 -4v-3a2 2 0 0 1 2 -2" /></svg>PDF - Ticket</a>
                    </li>
                    <li>
                        <a href="{{route('tenant.advanced.pdf_preprinted_templates')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M17 17h2a2 2 0 0 0 2 -2v-4a2 2 0 0 0 -2 -2h-14a2 2 0 0 0 -2 2v4a2 2 0 0 0 2 2h2" /><path d="M17 9v-4a2 2 0 0 0 -2 -2h-6a2 2 0 0 0 -2 2v4" /><path d="M7 15a2 2 0 0 1 2 -2h6a2 2 0 0 1 2 2v4a2 2 0 0 1 -2 2h-6a2 2 0 0 1 -2 -2l0 -4" /></svg>Pre Impresos</a>
                    </li>
                </ul>
            </div>
        </div>
    </div>
    @if(!empty($advanceMenu))
    <div class="col-6 col-lg-4 mb-4">
        <div class="card card-dashboard card-reports">
            <div class="card-body">
                <h6 class="card-title">Avanzado</h6>
                <ul class="card-report-links">
                    @if($user->type != 'integrator')
                    <li>
                        <a href="{{route('tenant.tasks.index')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M3 12a9 9 0 1 0 18 0a9 9 0 0 0 -18 0" /><path d="M12 7v5l3 3" /></svg>Tareas programadas</a>
                    </li>
                    @endif
                    {{-- ######## INICIO MODALIDAD DE EMISIÓN FISCAL ######## --}}
                        {{-- <li>
                            <a href="{{route('tenant.offline_configurations.index')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M9.58 5.548c.24 -.11 .492 -.207 .752 -.286c1.88 -.572 3.956 -.193 5.444 1c1.488 1.19 2.162 3.007 1.77 4.769h.99c1.913 0 3.464 1.56 3.464 3.486c0 .957 -.383 1.824 -1.003 2.454m-2.997 1.033h-11.343c-2.572 -.004 -4.657 -2.011 -4.657 -4.487c0 -2.475 2.085 -4.482 4.657 -4.482c.13 -.582 .37 -1.128 .7 -1.62" /><path d="M3 3l18 18" /></svg>Modo offline</a>
                        </li> --}}
                        {{-- Etapa 8 (deprecación visual): la numeración/correlativo ahora se gestiona por serie
                             en Establecimientos → Series. La vista global (tenant.series_configurations.*) y el
                             consumo del correlativo (Functions::newNumber + SeriesConfiguration) se mantienen
                             intactos; aquí solo se redirige el acceso y se avisa con un badge/tooltip. --}}
                        <li>
                            <a href="{{route('tenant.establishments.index')}}"
                               title="La numeración ahora se configura en cada serie, desde Establecimientos → Series.">
                                <svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M5 9l14 0" /><path d="M5 15l14 0" /><path d="M11 4l-4 16" /><path d="M17 4l-4 16" /></svg>Numeración de facturación
                                <span class="badge badge-info">Ahora en Series</span>
                            </a>
                        </li>
                    {{-- ######## FIN MODALIDAD DE EMISIÓN FISCAL ######## --}}
                    <li>
                        <a href="{{route('tenant.company_accounts.create')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M4 5a2 2 0 0 1 2 -2h12a2 2 0 0 1 2 2v14a2 2 0 0 1 -2 2h-12a2 2 0 0 1 -2 -2l0 -14" /><path d="M8 8a1 1 0 0 1 1 -1h6a1 1 0 0 1 1 1v1a1 1 0 0 1 -1 1h-6a1 1 0 0 1 -1 -1l0 -1" /><path d="M8 14l0 .01" /><path d="M12 14l0 .01" /><path d="M16 14l0 .01" /><path d="M8 17l0 .01" /><path d="M12 17l0 .01" /><path d="M16 17l0 .01" /></svg>Avanzado - Contable</a>
                    </li>
                    @if($user->type != 'integrator')
                    <li>
                        <a href="{{route('tenant.inventories.configuration.index')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M7 16.5l-5 -3l5 -3l5 3v5.5l-5 3l0 -5.5" /><path d="M2 13.5v5.5l5 3" /><path d="M7 16.545l5 -3.03" /><path d="M17 16.5l-5 -3l5 -3l5 3v5.5l-5 3l0 -5.5" /><path d="M12 19l5 3" /><path d="M17 16.5l5 -3" /><path d="M12 13.5v-5.5l-5 -3l5 -3l5 3v5.5" /><path d="M7 5.03v5.455" /><path d="M12 8l5 -3" /></svg>Inventarios</a>
                    </li>
                    @endif
                    @if($user->type === 'admin')
                    <li>
                    </li>
                    @endif
                    @if($configuration->isMiTiendaPe()== true)
                    <li>
                        <a href="{{route('tenant.mi_tienda_pe.configuration.index')}}">
                            <svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M6.331 8h11.339a2 2 0 0 1 1.977 2.304l-1.255 8.152a3 3 0 0 1 -2.966 2.544h-6.852a3 3 0 0 1 -2.965 -2.544l-1.255 -8.152a2 2 0 0 1 1.977 -2.304" /><path d="M9 11v-5a3 3 0 0 1 6 0v5" /></svg>MiTienda
                        </a>
                    </li>
                    @endif
                    <li>
                        <a href="{{route('tenant.item-editor-tag.index')}}" target="_blank"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M3 8v4.172a2 2 0 0 0 .586 1.414l5.71 5.71a2.41 2.41 0 0 0 3.408 0l3.592 -3.592a2.41 2.41 0 0 0 0 -3.408l-5.71 -5.71a2 2 0 0 0 -1.414 -.586h-4.172a2 2 0 0 0 -2 2" /><path d="M18 19l1.592 -1.592a4.82 4.82 0 0 0 0 -6.816l-4.592 -4.592" /><path d="M7 10h-.01" /></svg>Editor de etiqueta
                        </a>
                    </li>
                    @if (Route::has('tenant.custom-fields.index'))
                    <li>
                        <a href="{{route('tenant.custom-fields.index')}}">
                            <svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M12 3a3 3 0 0 0 -3 3v12a3 3 0 0 0 3 3" /><path d="M6 3a3 3 0 0 1 3 3v12a3 3 0 0 1 -3 3" /><path d="M13 7h7a1 1 0 0 1 1 1v8a1 1 0 0 1 -1 1h-7" /><path d="M5 7h-1a1 1 0 0 0 -1 1v8a1 1 0 0 0 1 1h1" /><path d="M17 12h.01" /><path d="M13 12h.01" /></svg>Campos personalizados
                        </a>
                    </li>
                    @endif
                    @if (Route::has('tenant.webhooks.index'))
                    <li>
                        <a href="{{route('tenant.webhooks.index')}}">
                            <svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M3 12a3 3 0 1 0 6 0a3 3 0 1 0 -6 0" /><path d="M15 6a3 3 0 1 0 6 0a3 3 0 1 0 -6 0" /><path d="M15 18a3 3 0 1 0 6 0a3 3 0 1 0 -6 0" /><path d="M8.7 10.7l6.6 -3.4" /><path d="M8.7 13.3l6.6 3.4" /></svg>Webhooks
                        </a>
                    </li>
                    @endif
                    @if (Route::has('tenant.product-variables.index'))
                    <li>
                        <a href="{{route('tenant.product-variables.index')}}">
                            <svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M10 7a2 2 0 0 1 2 -2h6a2 2 0 0 1 2 2v10a2 2 0 0 1 -2 2h-6a2 2 0 0 1 -2 -2l0 -10" /><path d="M7 7l0 10" /><path d="M4 8l0 8" /></svg>Atributos de productos
                        </a>
                    </li>
                    @endif
                </ul>
            </div>
        </div>
    </div>
    @endif
    @if (! $useLoginGlobal)
    @if(!empty($visualMenu))
    <div class="col-6 col-lg-4 mb-4">
        <div class="card card-dashboard card-reports">
            <div class="card-body">
                <h6 class="card-title">Visual</h6>
                <ul class="card-report-links">
                    {{-- @if($user->type != 'integrator')
                    <li class="{{($path[0] === 'catalogs') ? 'nav-active' : ''}}">
                        <a class="nav-link" href="{{route('tenant.catalogs.index')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M5 4h4l3 3h7a2 2 0 0 1 2 2v8a2 2 0 0 1 -2 2h-14a2 2 0 0 1 -2 -2v-11a2 2 0 0 1 2 -2" /></svg>Catálogos</a>
                    </li>
                    @endif --}}
                    <li>
                        <a href="#" class="style-switcher-open"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M12 21a9 9 0 0 1 0 -18c4.97 0 9 3.582 9 8c0 1.06 -.474 2.078 -1.318 2.828c-.844 .75 -1.989 1.172 -3.182 1.172h-2.5a2 2 0 0 0 -1 3.75a1.3 1.3 0 0 1 -1 2.25" /><path d="M7.5 10.5a1 1 0 1 0 2 0a1 1 0 1 0 -2 0" /><path d="M11.5 7.5a1 1 0 1 0 2 0a1 1 0 1 0 -2 0" /><path d="M15.5 10.5a1 1 0 1 0 2 0a1 1 0 1 0 -2 0" /></svg>Estilos y temas</a>
                    </li>
                    <li>
                        <a href="{{route('tenant.login_page')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M15 8v-2a2 2 0 0 0 -2 -2h-7a2 2 0 0 0 -2 2v12a2 2 0 0 0 2 2h7a2 2 0 0 0 2 -2v-2" /><path d="M21 12h-13l3 -3" /><path d="M11 15l-3 -3" /></svg>Login</a>
                    </li>
                </ul>
            </div>
        </div>
    </div>
    @endif
    @endif
    <div class="col-6 col-lg-4 mb-4">
        <div class="card card-dashboard card-reports">
            <div class="card-body">
                <h6 class="card-title">Comisiones</h6>
                <ul class="card-report-links">
                    <li>
                        <a href="{{route('tenant.user_commissions.index')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M5 7a4 4 0 1 0 8 0a4 4 0 1 0 -8 0" /><path d="M3 21v-2a4 4 0 0 1 4 -4h4a4 4 0 0 1 4 4v2" /><path d="M16 3.13a4 4 0 0 1 0 7.75" /><path d="M21 21v-2a4 4 0 0 0 -3 -3.85" /></svg>Vendedores</a>
                    </li>
                    <li>
                        <a href="{{route('tenant.incentives.index')}}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M12 3l8 4.5l0 9l-8 4.5l-8 -4.5l0 -9l8 -4.5" /><path d="M12 12l8 -4.5" /><path d="M12 12l0 9" /><path d="M12 12l-8 -4.5" /></svg>Productos</a>
                    </li>
                    <li>
                        <a href="{{ route('tenant.pending_account_commissions.index') }}"><svg class="settings-icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M17 8v-3a1 1 0 0 0 -1 -1h-8m-3.413 .584a2 2 0 0 0 1.413 3.416h2m4 0h6a1 1 0 0 1 1 1v3" /><path d="M19 19a1 1 0 0 1 -1 1h-12a2 2 0 0 1 -2 -2v-12" /><path d="M16 12h4v4m-4 0a2 2 0 0 1 -2 -2" /><path d="M3 3l18 18" /></svg>Cuentas pendientes</a>
                    </li>
                </ul>
            </div>
        </div>
    </div>
</div>
@endsection
