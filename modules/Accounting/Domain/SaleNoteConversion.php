<?php

namespace Modules\Accounting\Domain;

use Illuminate\Database\Query\Builder;

final class SaleNoteConversion
{
    public static function link(Builder $query, bool $hasRelated): void
    {
        $query->whereColumn('documents.sale_note_id', 'sale_notes.id')
            ->orWhereColumn('documents.id', 'sale_notes.document_id');
        if (!$hasRelated) { return; }

        $related = <<<'SQL'
            (jsonb_typeof(documents.sale_notes_relateds::jsonb) = 'array' AND (
                documents.sale_notes_relateds::jsonb @> jsonb_build_array(sale_notes.id)
                OR documents.sale_notes_relateds::jsonb @> jsonb_build_array(sale_notes.id::text)
                OR documents.sale_notes_relateds::jsonb @> jsonb_build_array(jsonb_build_object('id', sale_notes.id))
                OR documents.sale_notes_relateds::jsonb @> jsonb_build_array(jsonb_build_object('id', sale_notes.id::text))
            ))
            SQL;
        $query->orWhereRaw($related);
    }

    public static function rejectUnverifiableHistory(Builder $invoices): void
    {
        $malformed = <<<'SQL'
            CASE jsonb_typeof(documents.sale_notes_relateds::jsonb)
                WHEN 'null' THEN false
                WHEN 'array' THEN EXISTS (
                    SELECT 1
                    FROM jsonb_array_elements(documents.sale_notes_relateds::jsonb) AS item(value)
                    CROSS JOIN LATERAL (SELECT CASE jsonb_typeof(item.value)
                        WHEN 'object' THEN item.value -> 'id' ELSE item.value END AS id) AS reference
                    WHERE jsonb_typeof(reference.id) NOT IN ('string', 'number')
                        OR COALESCE(reference.id #>> '{}', '') !~ '^[1-9][0-9]{0,18}$'
                        OR (length(reference.id #>> '{}') = 19
                            AND (reference.id #>> '{}') COLLATE "C" > '9223372036854775807')
                )
                ELSE true
            END
            SQL;
        if ($invoices->whereNotNull('documents.sale_notes_relateds')->whereRaw($malformed)->exists()) {
            throw new ApiProblem('SAB_SALE_NOTE_LINK_UNVERIFIED', 'Revisa las conversiones de notas con relaciones incompletas en SAB.', 409);
        }
    }
}
