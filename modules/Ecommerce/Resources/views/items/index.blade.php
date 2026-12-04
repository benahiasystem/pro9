@php
    $priceDisplayDecimals = \App\Support\Exact\PriceDisplay::precision();
@endphp
@extends('ecommerce::layouts.layout_ecommerce_item.index')
@section('content')

@foreach ($records as $item)
<div class="col-6 col-md-4">
    <div class="product">
        <figure class="product-image-container">
            <a href="/ecommerce/item/{{ $item->id }}/{{ \Illuminate\Support\Str::slug($item->description) }}" class="product-image">
                <img src="{{ asset('storage/uploads/items/'.$item->image) }}" alt="product">
            </a>
            <a href="{{route('item_partial', ['id' => $item->id])}}" class="btn-quickview">Quick View</a>
            <span class="product-label label-sale">-20%</span>
            <span class="product-label label-hot">New</span>
        </figure>
        <div class="product-details">
            <div class="ratings-container">
                <div class="product-ratings">
                    <span class="ratings" style="width:0%"></span><!-- End .ratings -->
                </div><!-- End .product-ratings -->
            </div><!-- End .product-container -->
            <h2 class="product-title">
                <a href="product.html">{{$item->name}}</a>
            </h2>
            <div class="price-box" @if(!($storefront_show_prices ?? true)) style="display:none" @endif>
                <span class="old-price">{{ $item->currency_type['symbol'] }} {{ \App\Support\Exact\PriceDisplay::forField($item, 'sale_unit_price', $priceDisplayDecimals) }}</span>
                <span class="product-price">{{ $item->currency_type['symbol'] }} {{ \App\Support\Exact\PriceDisplay::forField($item, 'sale_unit_price', $priceDisplayDecimals) }}</span>
            </div><!-- End .price-box -->

            <div class="product-action">
                <a href="#" class="paction add-wishlist" title="Add to Wishlist">
                    <span>Add to Wishlist</span>
                </a>

                <a href="javascript:void(0)" role="button" data-product="{{ json_encode( $item ) }}" class="paction add-cart" title="Add to Cart">
                    <span>Add to Cart</span>
                </a>

                <a href="#" class="paction add-compare" title="Add to Compare">
                    <span>Add to Compare</span>
                </a>
            </div><!-- End .product-action -->
        </div><!-- End .product-details -->
    </div><!-- End .product -->
</div><!-- End .col-md-4 -->

@endforeach


@endsection
