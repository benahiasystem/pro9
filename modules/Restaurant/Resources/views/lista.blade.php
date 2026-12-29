@php
    $priceDisplayDecimals = \App\Support\Exact\PriceDisplay::precision();
@endphp
@extends('restaurant::layouts.list.lista_master')

@section('lista')
<div class="container" style="background-color:#eef5f5; border-radius:6px;">
    <div class="row">
        <div class="col-lg-12 mt-5 mb-5 text-center">
            <div class="content-logo">
            <a href="{{ route("tenant.restaurant.menu") }}" class="logo" style="max-width: 180px">
                    @php($headerLogo = data_get($company ?? null, 'logo') ?: data_get($information ?? null, 'logo'))
                    @if($headerLogo)
                        <img src="{{ asset('storage/uploads/logos/'.$headerLogo) }}" alt="Logo" />
                    @else
                        <img src="{{asset('logo/tulogo.png')}}" alt="Logo" />
                    @endif
                 </a>
            
            </div>
            <h1 class="display-4 font-weight-bold title">La Carta</h1>
            <p class="text-uppercase sub-title">¡Disfruta de nuestra variedad de platos!</p>
        </div>
        <div class="col-lg-12 mb-3">
            <div class="category-grid">
                @foreach ($categoriesWithProducts as $index => $categoryData)
                    <div class="category-section">
                        <!-- Título de la categoría -->
                        <h2 class="category-title-list text-center">{{ $categoryData['category']->name }}</h2>
                        <div class="menu-list">
                            <!-- Lista de productos -->
                            @foreach ($categoryData['products'] as $product)
                                <div class="item">
                                    <span class="relleno">
                                    <span class="nombre">{{ $product->description }}</span>
                                    </span>
                                    <span class="precio">{{ $product->currency_type['symbol'] }} {{ \App\Support\Exact\PriceDisplay::forField($product, 'sale_unit_price', $priceDisplayDecimals) }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    </div>
</div>
@endsection

<style>@include('tenant.layouts.partials.page-menu')</style>
