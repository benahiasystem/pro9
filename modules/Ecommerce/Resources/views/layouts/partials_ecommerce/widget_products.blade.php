@php
    $priceDisplayDecimals = \App\Support\Exact\PriceDisplay::precision();
@endphp
<div class="widget widget-featured mt-2 d-none">
            <h3 class="widget-title">Productos Destacados</h3>

            <div class="widget-body">
                <div class="owl-carousel widget-featured-products">
                    <div class="featured-col">

                        @php
                        $row3 = $items->take(3);
                        $row3inverse = $items->take(-3);
                        
                        $configurationModel = \App\Models\Tenant\Configuration::first();
                        $defaultImage = $configurationModel->product_default_image ?? 'imagen-no-disponible.jpg';
                        $defaultImagePath = $defaultImage === 'imagen-no-disponible.jpg'
                            ? asset('logo/imagen-no-disponible.jpg')
// ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
                            : tenant_asset('storage/defaults/' . $defaultImage);
// ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
                        @endphp

                        @php
                            $catalogUrls = app(\App\Services\Storage\VersionedImage::class)->catalogUrls($row3);
                        @endphp
                        @foreach ($row3 as $item)
                        <div class="product product-sm">
                            <figure class="product-image-container">
                                <a href="/ecommerce/item/{{ $item->id }}/{{ \Illuminate\Support\Str::slug($item->description) }}" class="product-image">
                                    @php
                                        $itemImagePath = ($item->image && $item->image !== 'imagen-no-disponible.jpg')
// ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
                                            ? tenant_asset('storage/uploads/items/'.$item->image)
// ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
                                            : $defaultImagePath;
                                    @endphp
                                    <x-catalog-image :small="$catalogUrls[$item->image_small] ?? null" :original="$catalogUrls[$item->image] ?? $itemImagePath" :eager="$loop->index < 4" alt="{{ $item->description }}" />
                                </a>
                            </figure>
                            <div class="product-details">
                                <h2 class="product-title">
                                    <a href="/ecommerce/item/{{ $item->id }}/{{ \Illuminate\Support\Str::slug($item->description) }}">{{$item->description}}</a>
                                </h2>
                                <div class="ratings-container">
                                    <div class="product-ratings">
                                        <span class="ratings" style="width:80%"></span>
                                        <!-- End .ratings -->
                                    </div><!-- End .product-ratings -->
                                </div><!-- End .product-container -->
                                @if($storefront_show_prices ?? true)
                                <div class="price-box">
                                    <span class="product-price">{{ $item->currency_type_symbol }} {{ \App\Support\Exact\PriceDisplay::forField($item, 'sale_unit', $priceDisplayDecimals) }}</span>
                                </div><!-- End .price-box -->
                                @endif
                            </div><!-- End .product-details -->
                        </div><!-- End .product -->
                        @endforeach



                    </div><!-- End .featured-col -->

                    <div class="featured-col">

                        @php
                            $catalogUrls = app(\App\Services\Storage\VersionedImage::class)->catalogUrls($row3inverse);
                        @endphp
                        @foreach ($row3inverse as $item)
                        <div class="product product-sm">
                            <figure class="product-image-container">
                                <a href="/ecommerce/item/{{ $item->id }}/{{ \Illuminate\Support\Str::slug($item->description) }}" class="product-image">
                                    @php
                                        $itemImagePath = ($item->image && $item->image !== 'imagen-no-disponible.jpg')
// ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
                                            ? tenant_asset('storage/uploads/items/'.$item->image)
// ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
                                            : $defaultImagePath;
                                    @endphp
                                    <x-catalog-image :small="$catalogUrls[$item->image_small] ?? null" :original="$catalogUrls[$item->image] ?? $itemImagePath" :eager="$loop->index < 4" alt="{{ $item->description }}" />
                                </a>
                            </figure>
                            <div class="product-details">
                                <h2 class="product-title">
                                    <a href="/ecommerce/item/{{ $item->id }}/{{ \Illuminate\Support\Str::slug($item->description) }}">{{$item->description}}</a>
                                </h2>
                                <div class="ratings-container">
                                    <div class="product-ratings">
                                        <span class="ratings" style="width:80%"></span>
                                        <!-- End .ratings -->
                                    </div><!-- End .product-ratings -->
                                </div><!-- End .product-container -->
                                @if($storefront_show_prices ?? true)
                                <div class="price-box">
                                    <span class="product-price">
                                        {{ $item->currency_type_symbol }} {{ \App\Support\Exact\PriceDisplay::forField($item, 'sale_unit', $priceDisplayDecimals) }}</span>
                                </div><!-- End .price-box -->
                                @endif
                            </div><!-- End .product-details -->
                        </div><!-- End .product -->
                        @endforeach

                    </div><!-- End .featured-col -->
                </div><!-- End .widget-featured-slider -->
            </div><!-- End .widget-body -->
        </div><!-- End .widget -->
