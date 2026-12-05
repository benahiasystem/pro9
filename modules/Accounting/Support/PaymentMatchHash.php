<?php

namespace Modules\Accounting\Support;

final class PaymentMatchHash
{
    public static function applicationBasis(array $snapshot): string
    {
        // A documentary reservation is unaffected by how its cash movement
        // was derived. Keep the native payment facts and the received revision.
        unset($snapshot['payment']['hash'], $snapshot['payment']['cash_state'], $snapshot['payment']['physical_cash'],
            $snapshot['payment']['cash_basis'], $snapshot['payment']['net_received']);
        if ($snapshot['source_kind'] === 'purchases') {
            unset($snapshot['payment']['received_currency'], $snapshot['payment']['received_principal'],
                $snapshot['payment']['received_tax'], $snapshot['payment']['purchase_movement'],
                $snapshot['payment']['purchase_movement_count'], $snapshot['payment']['purchase_movement_ids']);
        }
        return ReconciliationHash::content($snapshot);
    }

    public static function digest(array $row): string
    {
        $data = (object) ['format' => 'accounting.payment-match.v1'];
        foreach (['id', 'organization_id', 'company_id', 'purpose', 'action', 'source_identity', 'ledger_identity', 'currency', 'direction', 'released_link_id', 'source_previous_id', 'ledger_previous_id', 'source_previous_hash', 'ledger_previous_hash', 'source_hash', 'ledger_hash', 'reason', 'date_difference_reason', 'reviewed_by_name', 'created_at', 'updated_at'] as $key) { $data->{$key} = $row[$key] ?? null; }
        foreach (['book_sequence', 'source_version_before', 'source_version_after', 'ledger_version_before', 'ledger_version_after', 'reviewed_by'] as $key) { $data->{$key} = (int) $row[$key]; }
        foreach (['amount', 'source_snapshot', 'ledger_snapshot', 'request_payload', 'evidence'] as $key) { $data->{$key} = json_decode($row[$key], false, 512, JSON_THROW_ON_ERROR); }
        return AuditHash::contentDigest($data);
    }
}
