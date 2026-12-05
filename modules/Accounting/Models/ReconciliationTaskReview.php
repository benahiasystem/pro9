<?php

namespace Modules\Accounting\Models;

final class ReconciliationTaskReview extends OwnedModel
{
    protected $casts = ['version_before' => 'integer', 'version_after' => 'integer', 'review_after_sequence' => 'integer', 'reviewed_by' => 'integer', 'request_payload' => 'array', 'evidence' => 'array'];
}
