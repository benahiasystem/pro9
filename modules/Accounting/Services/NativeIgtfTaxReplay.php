<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Domain\{ApiProblem, NativeDocumentAttribution};
use Modules\Accounting\Support\{NativeChangeContract, NativePaymentMovement, ReconciliationHash as H, TenantDB as DB};

/** Rebuilds one tax row from a verified publication, without allocating accounting amounts. */
final class NativeIgtfTaxReplay
{
    private const LIMIT = 1000;
    private const INBOX = 'accounting_native_inbox';

    public function __construct(private NativeChangeStream $stream, private NativeIgtfTaxBaseline $baseline,
        private NativeIgtfJointReplay $jointReplay, private NativeIgtfPublicationBoundary $publicationBoundary)
    {
    }

    public function verify(string $epoch, string $taxId, ?array $anchor = null, ?string $baselineHash = null,
        ?string $fiscalBoundaryHash = null): array
    {
        if (!preg_match('/^[1-9][0-9]{0,18}$/D', $taxId) ||
            (strlen($taxId) === 19 && strcmp($taxId, '9223372036854775807') > 0)) {
            throw new ApiProblem('NATIVE_IGTF_REPLAY_ID', 'Indica un identificador válido de impuesto de SAB.');
        }

        return DB::readSnapshot(function () use ($epoch, $taxId, $anchor, $baselineHash, $fiscalBoundaryHash) {
            $boundary = $this->stream->verifiedSnapshot($epoch, $anchor);
            if ($boundary['capture_profile_version'] !== NativeChangeContract::FISCAL_TAX_CONTEXT_VERSION) {
                throw new ApiProblem('NATIVE_IGTF_REPLAY_PROFILE', 'La época no conserva los cambios de impuestos de IGTF.', 409);
            }
            $sealed = $fiscalBoundaryHash === null ? null : $this->publicationBoundary->resolve($boundary, $fiscalBoundaryHash);
            if ($sealed) {
                if ($anchor !== null && ($anchor['sequence'] !== $sealed['sequence'] || $anchor['hash'] !== $sealed['stream_hash'])) {
                    throw new ApiProblem('NATIVE_IGTF_BOUNDARY_CHECKPOINT', 'El ancla publicada difiere del punto fiscal sellado.', 409);
                }
                $boundary['sequence'] = $sealed['sequence'];
                $boundary['stream_hash'] = $sealed['stream_hash'];
            } elseif ($boundary['pending'] !== 0) {
                throw new ApiProblem('NATIVE_IGTF_REPLAY_PENDING', 'Completa la publicación de la época antes de cotejar la secuencia fiscal.', 409);
            }

            $baseline = $this->baseline->initialRow($boundary, $taxId);
            if ($sealed && ($baseline['manifest_hash'] ?? null) !== $sealed['baseline_manifest_hash']) {
                throw new ApiProblem('NATIVE_IGTF_BASELINE_CHECKPOINT', 'La línea base difiere del punto fiscal sellado.', 409);
            }
            if ($baselineHash !== null && (!$baseline || !hash_equals($baseline['manifest_hash'], $baselineHash))) {
                throw new ApiProblem('NATIVE_IGTF_BASELINE_CHECKPOINT', 'La línea base no coincide con la huella externa.', 409);
            }
            return $this->taxAtBoundary($boundary, $taxId, $baseline, $sealed, $baselineHash)['summary'];
        });
    }

    /** Reuse the already-verified tenant prefix for a bounded group from an authorized book. */
    public function imagesForCut(array $boundary, array $receipt, array $ids): array
    {
        DB::assertReadSnapshot();
        $base = $this->baseline->selectedRows($boundary, $ids);
        if (($base['manifest_hash'] ?? null) !== $receipt['baseline_manifest_hash']) {
            throw new ApiProblem('NATIVE_IGTF_BASELINE_CHECKPOINT', 'La línea base difiere del punto fiscal sellado.', 409);
        }
        $boundary['sequence'] = $receipt['sequence'];
        $boundary['stream_hash'] = $receipt['stream_hash'];
        $images = [];
        foreach ($ids as $id) {
            $result = $this->taxAtBoundary($boundary, (string) $id, $base['rows'][$id] ?? null);
            $images[$id] = ['tax_image' => $result['tax_image'], 'opening' => $result['opening']];
        }
        return $images;
    }

    private function taxAtBoundary(array $boundary, string $taxId, ?array $baseline,
        ?array $sealed = null, ?string $baselineHash = null): array
    {
        $epoch = $boundary['epoch'];
        $rows = DB::table(self::INBOX)->where('epoch', $epoch)->where('resource_table', 'document_taxes')
            ->where('native_id', $taxId)->where('stream_sequence', '<=', $boundary['sequence'])
            ->orderBy('revision')->limit(self::LIMIT + 1)->get();
        if ($rows->count() > self::LIMIT) {
            throw new ApiProblem('NATIVE_IGTF_REPLAY_LIMIT', 'La secuencia del impuesto supera el límite de verificación.', 413);
        }

        $previousImage = $baseline['image'] ?? null;
        $first = $rows->first();
        $startsAtInsert = $first?->action === 'insert' && (int) $first->revision === 1;
        $initialBasis = $previousImage !== null ? 'activation_baseline' : ($startsAtInsert ? 'captured_insert' : null);
        $continuous = $initialBasis !== null;
        $openingLinksRetained = $initialBasis === 'activation_baseline';
        $generation = null;
        $generations = 0;
        $gaps = 0;
        foreach ($rows as $row) {
            $body = $this->body($row);
            if (($initialBasis !== null || $row !== $first) && H::content($previousImage) !== H::content($body->before)) {
                $continuous = false;
                ++$gaps;
            }
            if ($row->action === 'insert') {
                ++$generations;
                $generation = $body->after->tax_kind === 'IGTF'
                    ? $this->insertionEvidence($row, $body, $boundary['sequence']) : null;
            } elseif ($body->after !== null && ($body->after->tax_kind !== 'IGTF' ||
                $body->before->document_id !== $body->after->document_id ||
                $body->before->document_payment_id !== $body->after->document_payment_id)) {
                $generation = null;
            }
            if ($openingLinksRetained && ($body->after === null || $body->after->tax_kind !== 'IGTF' ||
                $body->after->document_id !== $baseline['image']->document_id ||
                $body->after->document_payment_id !== $baseline['image']->document_payment_id)) {
                $openingLinksRetained = false;
            }
            $previousImage = $body->after;
        }

        $joint = null;
        if (($baseline['joint_rows'] ?? null) !== null) {
            $joint = $continuous && $openingLinksRetained
                ? $this->jointReplay->verify($baseline['joint_rows'], $previousImage, $epoch, $boundary['sequence'])
                : ['status' => 'requires_review', 'reason' => 'tax_continuity_unverified'];
        }
        if ($joint === null && $initialBasis === 'captured_insert' && $continuous && $previousImage !== null) {
            $joint = isset($generation['opening'])
                ? $this->jointReplay->verify($generation['opening'], $previousImage, $epoch, $boundary['sequence'], $generation['insertion'])
                : ['status' => 'requires_review', 'reason' => 'insertion_evidence_incomplete'];
        }
        $opening = $baseline['joint_rows'] ?? $generation['opening'] ?? null;
        return ['tax_image' => ($joint['status'] ?? null) === 'continuous' ? $previousImage : null,
            'opening' => $opening, 'summary' => [
            'format' => 'accounting.native-igtf-tax-replay.v1', 'epoch' => $epoch, 'tax_id' => $taxId,
            'published_through' => $boundary['sequence'], 'stream_hash' => $boundary['stream_hash'],
            'external_checkpoint_matched' => $boundary['external_checkpoint_matched'],
            'fiscal_boundary' => $sealed,
            'events' => $rows->count(), 'generations' => $generations, 'image_gaps' => $gaps,
            'initial_basis' => $initialBasis, 'baseline_manifest_hash' => $baseline['manifest_hash'] ?? null,
            'external_baseline_matched' => $baselineHash !== null,
            'opening_joint_evidence' => $baseline['joint'] ?? null,
            'joint_replay' => $joint,
            'tax_row_state' => match (true) {
                $rows->isEmpty() && $initialBasis === null => 'unobserved',
                $initialBasis === null => 'initial_evidence_required',
                !$continuous => 'continuity_unverified',
                $previousImage === null => 'deleted',
                $previousImage->tax_kind !== 'IGTF' => 'reclassified',
                default => 'present',
            },
            'last_image_hash' => $previousImage !== null ? H::content($previousImage) : null,
            'latest_insertion_evidence' => $continuous ? ($generation['evidence'] ?? null) : null,
        ]];
    }

    private function insertionEvidence(object $tax, object $body, int $through): ?array
    {
        $parentId = $body->after->document_payment_id;
        if ($parentId === null) { return null; }
        $payments = DB::table(self::INBOX)->where('epoch', $tax->epoch)
            ->where('resource_table', 'document_payments')->where('action', 'insert')->where('stream_sequence', '<=', $through)
            ->whereRaw("(body::json ->> 'treasury_xid') = ?", [$body->treasury_xid])
            ->where(fn($query) => $query->where('native_id', $parentId)
                ->orWhereRaw("(body::json #>> '{after,receipt_parent_id}') = ?", [$parentId]))->limit(3)->get();
        if ($payments->count() !== 2) { return null; }

        $parent = $payments->first(fn($payment) => (string) $payment->native_id === $parentId);
        if (!$parent) { return null; }
        $child = $payments->first(fn($payment) => $payment->event_uuid !== $parent->event_uuid);
        $parentBody = $this->body($parent);
        $childBody = $this->body($child);
        $parentDocument = $parentBody->payment_parents->after ?? null;
        $childDocument = $childBody->payment_parents->after ?? null;
        $issuer = NativeDocumentAttribution::canonicalTaxId($parentDocument->issuer_number ?? null);
        if (($parentBody->after->receipt_parent_id ?? null) !== null || ($childBody->after->receipt_parent_id ?? null) !== $parentId ||
            ($childBody->after->document_id ?? null) !== $body->after->document_id ||
            ($parentBody->after->date_of_payment ?? null) === null ||
            $parentBody->after->date_of_payment !== ($childBody->after->date_of_payment ?? null) ||
            $issuer === null || $issuer !== NativeDocumentAttribution::canonicalTaxId($childDocument->issuer_number ?? null) ||
            empty($parentDocument->external_id) || empty($childDocument->external_id)) {
            return null;
        }

        $treasury = $this->insertionTreasury($tax->epoch, $parentId, $body->treasury_xid, $through);
        $result = ['evidence' => ['tax_event_id' => $tax->event_uuid, 'receipt_event_id' => $parent->event_uuid,
            'application_event_id' => $child->event_uuid, 'treasury_event_id' => $treasury?->event_uuid]];
        if (!$treasury || (int) $parent->revision !== 1 || (int) $child->revision !== 1 || (int) $treasury->revision !== 1) {
            return $result;
        }

        $orders = DB::table('accounting_native_outbox')->where('epoch', $tax->epoch)
            ->whereIn('event_uuid', [$parent->event_uuid, $child->event_uuid, $tax->event_uuid])
            ->pluck('id', 'event_uuid');
        $parentOrder = $orders[$parent->event_uuid] ?? null;
        if ($parentOrder === null || ($orders[$child->event_uuid] ?? 0) <= $parentOrder ||
            ($orders[$tax->event_uuid] ?? 0) <= $parentOrder || (int) $treasury->capture_order <= $parentOrder) {
            return $result;
        }

        $result['opening'] = (object) [
            'tax' => $body->after,
            'receipt' => (object) ['payment' => $parentBody->after, 'owner' => $parentDocument, 'tax_base_exact' => null],
            'applications' => [(object) ['payment' => $childBody->after, 'owner' => $childDocument, 'has_movement' => false]],
            'movements' => [$this->body($treasury)->after],
        ];
        $result['insertion'] = ['capture_order' => (string) $parentOrder,
            'seed_events' => [$parent->event_uuid, $child->event_uuid, $treasury->event_uuid]];
        return $result;
    }

    private function insertionTreasury(string $epoch, string $receipt, string $transaction, int $through): ?object
    {
        $movements = DB::table(self::INBOX . ' as i')->join('accounting_native_outbox as e', 'e.event_uuid', '=', 'i.event_uuid')
            ->where('i.epoch', $epoch)->where('i.resource_table', 'global_payments')->where('i.action', 'insert')
            ->where('i.contract_version', NativeChangeContract::TREASURY_CONTEXT_VERSION)->where('i.stream_sequence', '<=', $through)
            ->whereRaw("(i.body::json ->> 'treasury_xid') = ?", [$transaction])
            ->whereRaw("(i.body::json #>> '{after,payment_type}') = ?", [NativePaymentMovement::TYPES['sales']])
            ->whereRaw("(i.body::json #>> '{after,payment_id}') = ?", [$receipt])
            ->limit(2)->get(['i.*', 'e.id as capture_order']);
        return $movements->count() === 1 ? $movements->first() : null;
    }

    private function body(object $row): object
    {
        return json_decode($row->body, false, 512, JSON_THROW_ON_ERROR);
    }
}
