<?php

namespace Modules\Accounting\Models;

final class PaymentMatchEvent extends OwnedModel
{
    protected $casts = ['book_sequence' => 'integer', 'source_version_before' => 'integer', 'source_version_after' => 'integer', 'ledger_version_before' => 'integer', 'ledger_version_after' => 'integer', 'amount' => 'array', 'source_snapshot' => 'array', 'ledger_snapshot' => 'array', 'request_payload' => 'array', 'evidence' => 'array', 'reviewed_by' => 'integer'];
}
