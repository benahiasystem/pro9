<?php

namespace Modules\Accounting\Models;

use Modules\Accounting\Domain\OpenItemNature;

final class OpenItem extends OwnedModel
{
    protected $attributes = ['nature' => OpenItemNature::DEBT];
    protected $casts = ['version' => 'integer', 'original_amount' => 'decimal:12', 'book_amount' => 'decimal:8', 'remaining_original' => 'decimal:12', 'remaining_book' => 'decimal:8', 'is_opening' => 'boolean'];
}
