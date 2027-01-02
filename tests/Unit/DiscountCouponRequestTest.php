<?php

namespace Tests\Unit;

use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Modules\Ecommerce\Http\Requests\DiscountCouponRequest;
use PHPUnit\Framework\TestCase;

class DiscountCouponRequestTest extends TestCase
{
    /** @dataProvider amounts */
    public function test_coupon_benefit($type, $amount, $shipping, $valid): void
    {
        $input = ['code' => 'QA05', 'type' => $type, 'amount' => $amount, 'free_shipping' => $shipping];
        $request = DiscountCouponRequest::create('/ecommerce/discount-coupons', 'POST', $input);
        $factory = new Factory(new Translator(new ArrayLoader(), 'es'));
        $validator = $factory->make($input, $request->rules(), $request->messages());
        $request->withValidator($validator);
        self::assertSame($valid, $validator->passes());
        self::assertSame(!$valid, $validator->errors()->has('amount'));
    }

    public static function amounts(): array
    {
        return [
            ['percentage', 0, false, false],
            ['fixed', '0.00', '0', false],
            ['fixed', '0.01', false, true],
            ['percentage', 100, false, true],
            ['percentage', 101, true, false],
            ['fixed', 0, true, true],
            ['percentage', '0', 1, true],
            ['percentage', -1, true, false],
        ];
    }
}
