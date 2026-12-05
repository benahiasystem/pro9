<?php

namespace Modules\Accounting\Models;

final class PaymentMatchHead extends OwnedModel
{
    protected $casts = ['version' => 'integer', 'reserved' => 'array'];
}
