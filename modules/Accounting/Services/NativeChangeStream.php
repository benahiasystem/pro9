<?php

namespace Modules\Accounting\Services;

use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, NativeSalesChange};
use Modules\Accounting\Models\PurchaseClaimEvent;
use Modules\Accounting\Support\{NativeChangeContract, NativeSourceTenant, PostgresIntegrity, ReconciliationHash as H, TenantDB as DB};

/** Tenant-native evidence. Publication has no book authority and no accounting side effects. */
final class NativeChangeStream
{
    private const CONTROL = 'accounting_native_capture_control';
    private const TRANSITIONS = 'accounting_native_profile_transitions';
    private const PUBLISH = 'accounting_native_publish_state';
    private const OUTBOX = 'accounting_native_outbox';
    private const INBOX = 'accounting_native_inbox';
    private const PENDING = 'accounting_native_pending';
    private const HEADS = 'accounting_native_capture_heads';
    private const EXCERPT_SIZE = 25;
    private const EXCERPT_SCAN_LIMIT = 200;
    private const EXCERPT_SCAN_BYTES = 8 * 1024 * 1024;
    public const MAX_BATCH = 100;

    public function __construct(private NativeChangeContract $contract)
    {
    }

    private function integrity(): ApiProblem
    {
        return new ApiProblem('NATIVE_STREAM_INTEGRITY', 'La época o la secuencia de cambios nativos no coincide con la evidencia conservada.', 409);
    }

    private function root(): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new ApiProblem('NATIVE_STREAM_ROOT', 'La operación requiere su propia transacción del tenant.', 409);
        }
    }

    private function identity(): array
    {
        $serverIdentity = DB::getDriverName() === 'pgsql' ? NativeChangeContract::POSTGRES_SERVER_IDENTITY : '@@server_uuid';
        $server = DB::selectOne("SELECT $serverIdentity AS identity", [], false)->identity ?? null;
        if (!is_string($server) || !Str::isUuid($server)) { throw $this->integrity(); }
        return ['server_uuid' => $server, 'tenant_hash' => NativeSourceTenant::identity()];
    }

    private function requireBinding(object $control, array $identity, string $fingerprint): ?array
    {
        $transition = $this->requireContract($control, $fingerprint);
        if (!$this->bindingMatches($control, $identity)) {
            throw new ApiProblem('NATIVE_STREAM_BINDING', 'La captura restaurada o modificada requiere una revisión de su época antes de publicar.', 409);
        }
        return $transition;
    }

    private function requireContract(object $control, string $fingerprint): ?array
    {
        if (!Str::isUuid($control->epoch ?? '') || $control->activated_at === null ||
            !Str::isUuid($control->server_uuid ?? '') || !preg_match('/^[a-f0-9]{64}$/D', $control->tenant_hash ?? '')) {
            throw new ApiProblem('NATIVE_STREAM_BINDING', 'La captura restaurada o modificada requiere una revisión de su época antes de publicar.', 409);
        }
        $transition = $this->verifiedTransition($control, $fingerprint);
        if ($transition === null && $control->contract_hash !== $fingerprint) {
            throw new ApiProblem('NATIVE_STREAM_BINDING', 'La captura restaurada o modificada requiere una revisión de su época antes de publicar.', 409);
        }
        return $transition;
    }

    private function verifiedTransition(object $control, string $fingerprint): ?array
    {
        if (!DB::getSchemaBuilder()->hasTable(self::TRANSITIONS)) { return null; }
        $row = DB::table(self::TRANSITIONS)->where('epoch', $control->epoch)->first();
        if (!$row) { return null; }
        $receipt = [
            'epoch' => $row->epoch, 'from_hash' => $row->from_hash, 'to_hash' => $row->to_hash,
            'sequence' => (int) $row->sequence, 'stream_hash' => $row->stream_hash,
        ];
        if ($receipt['from_hash'] !== $control->contract_hash || $receipt['to_hash'] !== $fingerprint ||
            $receipt['from_hash'] === $receipt['to_hash'] || $row->receipt_hash !== $this->transitionHash($receipt)) {
            throw $this->integrity();
        }
        if ($receipt['sequence'] !== 0 || $receipt['stream_hash'] !== null) {
            $this->checkpoint($control->epoch, ['sequence' => $receipt['sequence'], 'hash' => $receipt['stream_hash']]);
        }
        return $receipt + ['receipt_hash' => $row->receipt_hash];
    }

    private function transitionHash(array $receipt): string
    {
        return H::content(['format' => 'accounting.native-capture-v3-to-v4.v1', ...$receipt]);
    }

    public function upgradeTreasury(string $epoch, array $anchor, ?callable $beforeCommit = null): array
    {
        $this->root();
        if (DB::getDriverName() !== 'pgsql') { throw $this->integrity(); }
        return $this->contract->withInstallationLock(function () use ($epoch, $anchor, $beforeCommit) {
            $this->contract->lockCaptureTablesForUpgrade();
            $control = DB::table(self::CONTROL)->where('id', 1)->lockForUpdate()->first();
            if (!$control || $control->epoch !== $epoch) { throw $this->integrity(); }
            $profile = $this->contract->installedProfile();
            $existing = $this->requireBinding($control, $this->identity(), $profile['hash']);
            if ($existing !== null) {
                if ($existing['sequence'] !== $anchor['sequence'] || $existing['stream_hash'] !== $anchor['hash']) {
                    throw $this->integrity();
                }
                if ($beforeCommit !== null) { $beforeCommit($existing); }
                return $existing;
            }
            if ($profile['version'] !== NativeChangeContract::PURCHASE_REVIEW_VERSION) { throw $this->integrity(); }
            $state = DB::table(self::PUBLISH)->where('epoch', $epoch)->lockForUpdate()->first();
            if (!$state || (int) $state->cursor !== $anchor['sequence'] || $state->last_hash !== $anchor['hash']) {
                throw $this->integrity();
            }
            $empty = $anchor === ['sequence' => 0, 'hash' => null];
            $snapshot = $this->inspectEpoch($epoch, $state, $empty ? null : $anchor);
            if ($snapshot['pending'] !== 0) {
                throw new ApiProblem('NATIVE_STREAM_TRANSITION_PENDING', 'Publica todos los cambios antes de actualizar el perfil de captura.', 409);
            }
            $this->contract->install(true, true, true);
            $next = $this->contract->installedProfile();
            if ($next['version'] !== NativeChangeContract::TREASURY_CONTEXT_VERSION) { throw $this->integrity(); }
            $receipt = ['epoch' => $epoch, 'from_hash' => $profile['hash'], 'to_hash' => $next['hash'],
                'sequence' => $anchor['sequence'], 'stream_hash' => $anchor['hash']];
            $receipt['receipt_hash'] = $this->transitionHash($receipt);
            DB::statement("CREATE INDEX IF NOT EXISTS acct_native_treasury_xid ON public.accounting_native_outbox (epoch, (body::json ->> 'treasury_xid'))");
            DB::table(self::TRANSITIONS)->insert($receipt);
            if ($beforeCommit !== null) { $beforeCommit($receipt); }
            return $receipt;
        });
    }

    public function applyRestoredBinding(string $epoch, callable $authorize, callable $beforeCommit): array
    {
        $this->root();
        if (DB::getDriverName() !== 'pgsql') { throw $this->integrity(); }
        return DB::transaction(function () use ($epoch, $authorize, $beforeCommit) {
            $this->contract->lockCaptureTablesForUpgrade();
            DB::statement('LOCK TABLE public.accounting_companies, public.accounting_journal_entries,
                public.accounting_journal_lines, public.accounting_audit_heads, public.accounting_audit_events,
                public.accounting_attachments, public.accounting_report_jobs, public.accounting_report_artifacts,
                public.accounting_import_jobs IN SHARE ROW EXCLUSIVE MODE NOWAIT');
            return $this->contract->withInstallationLock(function () use ($epoch, $authorize, $beforeCommit) {
                $control = DB::table(self::CONTROL)->where('id', 1)->lockForUpdate()->first();
                if (!$control || $control->epoch !== $epoch) { throw $this->integrity(); }
                $this->requireContract($control, $this->contract->fingerprint());
                $identity = $this->identity();
                $existing = NativeSourceTenant::captureRebinding($control);
                $alreadyBound = $this->bindingMatches($control, $identity);
                $intent = $authorize($existing, $alreadyBound);
                if ($alreadyBound && $existing !== null) {
                    $receipt = (array) $existing;
                    $beforeCommit($receipt);
                    return $receipt;
                }
                if ($alreadyBound) { throw $this->integrity(); }
                $receipt = ['epoch' => $epoch, 'revision' => (int) ($existing?->revision ?? 0) + 1,
                    'previous_receipt_sha256' => $existing === null ? null : NativeSourceTenant::receiptHash((array) $existing),
                    'original_server_uuid' => $existing?->original_server_uuid ?? $control->server_uuid,
                    'original_tenant_hash' => $existing?->original_tenant_hash ?? $control->tenant_hash,
                    'restored_server_uuid' => $identity['server_uuid'], 'restored_tenant_hash' => $identity['tenant_hash'],
                    ...$intent];
                DB::table(NativeSourceTenant::REBINDINGS)->insert($receipt);
                PostgresIntegrity::drop(self::CONTROL, 'acct_native_control_update');
                if (DB::table(self::CONTROL)->where('id', 1)->where('epoch', $epoch)->update($identity) !== 1) {
                    throw $this->integrity();
                }
                PostgresIntegrity::reject(self::CONTROL, 'acct_native_control_update', 'UPDATE',
                    'Accounting capture epoch changes require review',
                    'OLD.id IS DISTINCT FROM NEW.id OR OLD.epoch IS NOT NULL OR NEW.epoch IS NULL OR '
                    .'NEW.server_uuid IS NULL OR NEW.tenant_hash IS NULL OR NEW.contract_hash IS NULL OR NEW.activated_at IS NULL');
                $beforeCommit($receipt);
                return $receipt;
            });
        });
    }

    private function bindingMatches(object $control, array $identity): bool
    {
        return $control->server_uuid === $identity['server_uuid'] && $control->tenant_hash === $identity['tenant_hash'];
    }

    public function activate(bool $includeFiscalTaxes = false): array
    {
        $this->root();
        if ($includeFiscalTaxes && DB::getDriverName() !== 'pgsql') { throw $this->integrity(); }
        return $this->contract->withInstallationLock(fn() => DB::transaction(function () use ($includeFiscalTaxes) {
            $control = DB::table(self::CONTROL)->where('id', 1)->lockForUpdate()->first();
            if (!$control) { throw $this->integrity(); }
            $identity = $this->identity();
            $profile = $this->contract->installedProfile();
            if ($includeFiscalTaxes && $profile['version'] !== NativeChangeContract::FISCAL_TAX_CONTEXT_VERSION) {
                if ($control->epoch !== null) {
                    throw new ApiProblem('NATIVE_FISCAL_PROFILE_REQUIRES_NEW_EPOCH',
                        'La captura fiscal adicional requiere una instalación sin época activa.', 409);
                }
                $this->contract->install(true, true, true, true);
                $profile = $this->contract->installedProfile();
            }
            $fingerprint = $profile['hash'];
            if ($control->epoch !== null) {
                $this->requireBinding($control, $identity, $fingerprint);
                if (!DB::table(self::PUBLISH)->where('epoch', $control->epoch)->exists()) { throw $this->integrity(); }
                return ['epoch' => $control->epoch, 'activated_at' => $control->activated_at, 'already_active' => true];
            }
            foreach ([self::PUBLISH, self::OUTBOX, self::INBOX, self::PENDING, self::HEADS] as $table) {
                if (DB::table($table)->exists()) { throw $this->integrity(); }
            }
            $capturesFiscalTaxes = $profile['version'] === NativeChangeContract::FISCAL_TAX_CONTEXT_VERSION;
            if ($capturesFiscalTaxes && !$includeFiscalTaxes) {
                throw new ApiProblem('NATIVE_FISCAL_PROFILE_ACTIVATION_REQUIRED',
                    'Activa el perfil fiscal con la opción de captura IGTF para sellar la línea base bajo bloqueo.', 409);
            }
            $epoch = (string) Str::uuid();
            // Selecting the control row waited for even inactive writers. Every
            // subsequent captured write observes this epoch with a locking read.
            $clock = DB::getDriverName() === 'pgsql' ? "timezone('UTC', clock_timestamp())" : 'UTC_TIMESTAMP(6)';
            $activated = DB::selectOne("SELECT $clock AS activated", [], false)->activated;
            DB::table(self::PUBLISH)->insert(['epoch' => $epoch, 'cursor' => 0]);
            DB::table(self::CONTROL)->where('id', 1)->update([
                'epoch' => $epoch, ...$identity, 'contract_hash' => $fingerprint, 'activated_at' => $activated,
            ]);
            $result = ['epoch' => $epoch, 'activated_at' => $activated, 'already_active' => false];
            if ($capturesFiscalTaxes) {
                $binding = [...$identity, 'contract_hash' => $fingerprint, 'activated_at' => $activated];
                $result['fiscal_tax_baseline'] = app(NativeIgtfTaxBaseline::class)->capture($epoch, $binding);
                $result['retention_opening_baseline'] = app(NativeRetentionOpeningBaseline::class)->capture($epoch, $binding);
            }
            return $result;
        }, 5), $includeFiscalTaxes);
    }

    private function event(object $row): array
    {
        $version = (int) $row->contract_version;
        $paymentContext = $version === NativeChangeContract::PAYMENT_CONTEXT_VERSION && $row->resource_table === 'document_payments';
        $purchaseReview = $version === NativeChangeContract::PURCHASE_REVIEW_VERSION &&
            in_array($row->resource_table, NativeChangeContract::PURCHASE_RESOURCES, true);
        $treasury = $version === NativeChangeContract::TREASURY_CONTEXT_VERSION && $row->resource_table === 'global_payments';
        $fiscalTax = $version === NativeChangeContract::FISCAL_TAX_CONTEXT_VERSION && $row->resource_table === 'document_taxes';
        if (($row->resource_table === 'document_taxes') !== $fiscalTax ||
            !Str::isUuid($row->event_uuid ?? '') || (int) $row->native_id < 1 || (int) $row->revision < 1 ||
            ($version !== NativeChangeContract::VERSION && !$paymentContext && !$purchaseReview && !$treasury && !$fiscalTax) || !$this->contract->supports($row->resource_table) ||
            !in_array($row->action, ['insert', 'update', 'delete'], true) ||
            !is_string($row->body ?? null) || strlen($row->body) > NativeChangeContract::MAX_BYTES) {
            throw $this->integrity();
        }
        try {
            $body = json_decode($row->body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            $before = $body->before ?? null;
            $after = $body->after ?? null;
            if ((!$before instanceof \stdClass && $row->action !== 'insert') ||
                (!$after instanceof \stdClass && $row->action !== 'delete') ||
                ($row->action === 'insert' && $before !== null) || ($row->action === 'delete' && $after !== null) ||
                ($before !== null && ($before->id ?? null) !== (string) $row->native_id) ||
                ($after !== null && ($after->id ?? null) !== (string) $row->native_id) ||
                !(($body->cascaded_children ?? null) instanceof \stdClass)) {
                throw $this->integrity();
            }
            foreach ([$before, $after] as $image) {
                if ($treasury ? !$this->contract->validTreasuryImage($image) : ($image !== null && property_exists($image, 'treasury_context'))) {
                    throw $this->integrity();
                }
            }
            if ($fiscalTax && (!$this->contract->validFiscalTaxImage($before) || !$this->contract->validFiscalTaxImage($after)
                || (($before->tax_kind ?? null) !== 'IGTF' && ($after->tax_kind ?? null) !== 'IGTF')
                || (array) $body->cascaded_children !== [])) {
                throw $this->integrity();
            }
            if (property_exists($body, 'treasury_xid')) {
                if ((!$treasury && !$fiscalTax && !$paymentContext && !($purchaseReview && $row->resource_table === 'purchase_payments'))
                    || !is_string($body->treasury_xid) || !preg_match('/^[1-9][0-9]{0,19}$/D', $body->treasury_xid)) {
                    throw $this->integrity();
                }
            } elseif ($treasury || $fiscalTax) {
                throw $this->integrity();
            }
            if (property_exists($body, 'treasury_receipt_derived')
                && (!$paymentContext || $row->action !== 'insert' || !isset($body->treasury_xid) || !is_bool($body->treasury_receipt_derived))) {
                throw $this->integrity();
            }
            if (property_exists($body, 'treasury_purchase_currency')
                && (!$purchaseReview || $row->resource_table !== 'purchase_payments' || $row->action !== 'insert'
                    || !isset($body->treasury_xid) || ($body->treasury_purchase_currency !== null && !is_string($body->treasury_purchase_currency)))) {
                throw $this->integrity();
            }
            if ($paymentContext) {
                $parents = $body->payment_parents ?? null;
                if (!$parents instanceof \stdClass || !property_exists($parents, 'before') || !property_exists($parents, 'after') ||
                    count(get_object_vars($parents)) !== 2 || !$this->validPaymentParent($before, $parents->before) ||
                    !$this->validPaymentParent($after, $parents->after)) {
                    throw $this->integrity();
                }
            } elseif (property_exists($body, 'payment_parents')) {
                throw $this->integrity();
            }
            if ($purchaseReview) {
                $reviews = $body->purchase_reviews ?? null;
                $purchase = $row->resource_table === 'purchases';
                if (!$reviews instanceof \stdClass || count(get_object_vars($reviews)) !== 2 ||
                    !property_exists($reviews, 'before') || !property_exists($reviews, 'after') ||
                    !$this->validPurchaseReview($before, $reviews->before, $purchase) ||
                    !$this->validPurchaseReview($after, $reviews->after, $purchase)) {
                    throw $this->integrity();
                }
            } elseif (property_exists($body, 'purchase_reviews')) {
                throw $this->integrity();
            }
        } catch (\JsonException) {
            throw $this->integrity();
        }
        return [
            'epoch' => $row->epoch, 'event_uuid' => $row->event_uuid, 'resource_table' => $row->resource_table,
            'native_id' => (string) $row->native_id, 'revision' => (string) $row->revision, 'action' => $row->action,
            'contract_version' => (int) $row->contract_version, 'body' => $row->body, 'recorded_at' => $row->recorded_at,
        ];
    }

    private function validPaymentParent(?\stdClass $payment, mixed $parent): bool
    {
        if ($parent === null) {
            return true;
        }
        if (!$payment || !$parent instanceof \stdClass || !is_string($parent->id ?? null) ||
            $parent->id !== ($payment->document_id ?? null)) {
            return false;
        }
        foreach (get_object_vars($parent) as $field => $value) {
            if (!in_array($field, ['id', 'external_id', 'issuer_number', 'series', 'number', 'date_of_issue'], true) ||
                ($value !== null && (!is_string($value) || strlen($value) > 200))) {
                return false;
            }
        }
        return true;
    }

    private function validPurchaseReview(?\stdClass $image, mixed $review, bool $isHeader): bool
    {
        if ($review === null) { return true; }
        return $review instanceof \stdClass && count(get_object_vars($review)) === 5 &&
            $image !== null && is_string($review->purchase_id ?? null) &&
            ($isHeader ? $image->id : ($image->purchase_id ?? null)) === $review->purchase_id &&
            is_string($review->purchase_external_id ?? null) && Str::isUuid($review->purchase_external_id) &&
            (!$isHeader || ($image->external_id ?? null) === $review->purchase_external_id) &&
            is_string($review->claim_event_id ?? null) && Str::isUuid($review->claim_event_id) &&
            is_string($review->claim_event_hash ?? null) && preg_match('/^[a-f0-9]{64}$/D', $review->claim_event_hash) &&
            is_string($review->reviewed_revision ?? null) && preg_match('/^(?:0|[1-9][0-9]{0,19})$/D', $review->reviewed_revision);
    }

    private function eventHash(array $event): string
    {
        $facts = $event;
        $facts['body'] = hash('sha256', $event['body']);
        return H::content(['format' => 'accounting.native-row-event.v1', ...$facts]);
    }

    private function streamHash(string $epoch, int $sequence, string $eventHash, ?string $previousHash): string
    {
        return H::content(['format' => 'accounting.native-published-event.v1', 'epoch' => $epoch,
            'sequence' => $sequence, 'event_hash' => $eventHash, 'previous_hash' => $previousHash]);
    }

    private function activeControl(?string $epoch, bool $lock): object
    {
        $control = DB::table(self::CONTROL)->where('id', 1)->when($lock, fn($q) => $q->sharedLock())->first();
        if (!$control || $control->epoch === null) {
            throw new ApiProblem('NATIVE_STREAM_DISABLED', 'La captura nativa aún no está activa para este tenant.', 409);
        }
        if ($epoch !== null && $control->epoch !== $epoch) { throw $this->integrity(); }
        return $control;
    }

    private function checkpoint(string $epoch, ?array $anchor): void
    {
        if ($anchor === null) { return; }
        $sequence = $anchor['sequence'] ?? null;
        $hash = $anchor['hash'] ?? null;
        if (!is_int($sequence) || $sequence < 1 || !is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)) {
            throw new ApiProblem('NATIVE_STREAM_CHECKPOINT', 'Indica una secuencia positiva y su huella publicada.', 422);
        }
        $row = DB::table(self::INBOX)->where('epoch', $epoch)->where('stream_sequence', $sequence)->first();
        if (!$row || !hash_equals($hash, $row->stream_hash) ||
            $this->eventHash($this->event($row)) !== $row->event_hash ||
            $this->streamHash($epoch, $sequence, $row->event_hash, $row->previous_hash) !== $hash) {
            throw new ApiProblem('NATIVE_STREAM_CHECKPOINT_MISMATCH', 'La bandeja no contiene el punto de control externo esperado.', 409);
        }
    }

    private function assertPublishedCopy(object $row, ?object $source, string $epoch, ?string $previous): void
    {
        $event = $this->event($row);
        if (!$source || $row->previous_hash !== $previous || $event !== $this->event($source) ||
            $this->eventHash($event) !== $row->event_hash ||
            $this->streamHash($epoch, (int) $row->stream_sequence, $row->event_hash, $previous) !== $row->stream_hash) {
            throw $this->integrity();
        }
    }

    /** Called within a decision that already holds the native purchase row. */
    public function purchaseRevisionAtDecision(int $nativeId, string $externalId): array
    {
        DB::assertReadSnapshot();
        if (!DB::getSchemaBuilder()->hasTable(self::CONTROL)) {
            return ['state' => 'capture_inactive'];
        }
        $control = DB::table(self::CONTROL)->where('id', 1)->sharedLock()->first();
        if (!$control) { return ['state' => 'unverified']; }
        if ($control->epoch === null) { return ['state' => 'capture_inactive']; }

        try {
            $this->requireBinding($control, $this->identity(), $this->contract->fingerprint());
            $projection = $this->contract->purchaseHeaderProjection();
            $purchase = DB::table('purchases as p')->where('p.id', $nativeId)
                ->selectRaw($projection . ' AS image')->sharedLock()->first();
            $image = json_decode($purchase->image ?? 'null', false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            if (!$image instanceof \stdClass || ($image->id ?? null) !== (string) $nativeId ||
                ($image->external_id ?? null) !== $externalId) {
                return ['state' => 'unverified'];
            }
            $journal = fn(string $table) => DB::table($table)->where('epoch', $control->epoch)
                ->where('resource_table', 'purchases')->where('native_id', $nativeId);
            $head = $journal(self::HEADS)->sharedLock()->first();
            $latest = $journal(self::OUTBOX)->orderByDesc('revision')->sharedLock()->first();
            $proof = [
                'epoch' => $control->epoch, 'contract_hash' => $control->contract_hash, 'tenant_identity' => NativeSourceTenant::captureRebinding($control)?->original_tenant_hash ?? $control->tenant_hash,
                'native_id' => (string) $nativeId, 'native_external_id' => $externalId, 'image_hash' => H::content($image),
            ];
            if (!$head && !$latest) {
                return ['state' => 'without_revision', ...$proof, 'revision' => '0'];
            }
            if (!$head || !$latest || (string) $head->revision !== (string) $latest->revision || $latest->action === 'delete') {
                return ['state' => 'unverified'];
            }
            $event = $this->event($latest);
            $after = json_decode($event['body'], false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING)->after;
            if (!hash_equals($proof['image_hash'], H::content($after))) {
                return ['state' => 'unverified'];
            }
            return ['state' => 'matched', ...$proof, 'revision' => $event['revision'],
                'event_id' => $event['event_uuid'], 'event_hash' => $this->eventHash($event)];
        } catch (ApiProblem | \JsonException) {
            return ['state' => 'unverified'];
        }
    }

    /**
     * Read-only excerpt for an already authorized sale. Proves the selected
     * rows against the source copies and their publication links.
     */
    public function saleExcerpt(int $nativeId, string $taxId, string $generation, ?string $beforeEvent): array
    {
        DB::assertReadSnapshot();
        $control = $this->activeControl(null, false);
        $this->requireBinding($control, $this->identity(), $this->contract->fingerprint());
        if (isset($this->ambiguousSaleGenerations($control->epoch, $nativeId)[$nativeId . ':' . $generation])) {
            throw new ApiProblem('NATIVE_SALE_HISTORY_IDENTITY', 'El identificador de esta venta se reutilizó en SAB. Su historial requiere revisar la identidad de origen.', 409);
        }
        $state = DB::table(self::PUBLISH)->where('epoch', $control->epoch)->first();
        if (!$state) { throw $this->integrity(); }
        $query = DB::table(self::INBOX)->where('epoch', $control->epoch)->where('resource_table', 'documents')
            ->where('native_id', $nativeId)->where('stream_sequence', '<=', $state->cursor);
        if ($beforeEvent !== null) {
            $cursor = (clone $query)->where('event_uuid', $beforeEvent)->first();
            if (!$cursor || !$this->saleImages($cursor, $taxId, $generation)) {
                throw new ApiProblem('NATIVE_SALE_HISTORY_CURSOR', 'La referencia de página no está disponible para esta venta.', 404);
            }
            $this->assertExcerptRow($cursor);
            $query->where('revision', '<', $cursor->revision);
        }
        $rows = [];
        $next = null;
        $scanned = $bytes = 0;
        foreach ($query->lazyByIdDesc(self::EXCERPT_SIZE, 'revision') as $row) {
            $bytes += strlen($row->body);
            if (++$scanned > self::EXCERPT_SCAN_LIMIT || $bytes > self::EXCERPT_SCAN_BYTES) {
                throw new ApiProblem('NATIVE_SALE_HISTORY_SCOPE', 'El historial supera el límite de revisión de esta consulta.', 413);
            }
            $images = $this->saleImages($row, $taxId, $generation);
            if ($images === null) { continue; }
            $this->assertExcerptRow($row);
            if (count($rows) === self::EXCERPT_SIZE) {
                $next = $rows[self::EXCERPT_SIZE - 1]['id'];
                break;
            }
            $rows[] = ['id' => $row->event_uuid, 'action' => $row->action, 'recorded_at_utc' => $this->isoUtc($row->recorded_at),
                'event_hash' => $row->event_hash, 'stream_hash' => $row->stream_hash, ...$images];
        }
        return ['data' => $rows, 'meta' => ['next_before' => $next, 'epoch' => $control->epoch, 'capture_started_at_utc' => $this->isoUtc($control->activated_at),
            'coverage' => 'published_sales_header_rows', 'integrity' => 'selected_rows_and_source_copies']];
    }

    private function isoUtc(string $value): string
    {
        return str_replace(' ', 'T', $value) . 'Z';
    }

    private function saleImages(object $row, string $taxId, string $generation): ?array
    {
        $body = json_decode($row->body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        $before = $body->before ?? null;
        $after = $body->after ?? null;
        if (($before !== null && !$before instanceof \stdClass) || ($after !== null && !$after instanceof \stdClass)) {
            throw $this->integrity();
        }
        return NativeSalesChange::forBook($before, $after, $taxId, $generation);
    }

    /** Excerpt for a received purchase whose immutable decision has already been authorized. */
    public function purchaseExcerpt(int $nativeId, array $decision, ?string $beforeEvent): array
    {
        DB::assertReadSnapshot();
        $proof = $decision['evidence']['native_revision_observation'] ?? [];
        if (!in_array($proof['state'] ?? null, ['matched', 'without_revision'], true)) {
            throw new ApiProblem('NATIVE_PURCHASE_HISTORY_IDENTITY', 'La recepción requiere una decisión vinculada a la revisión de SAB.', 409);
        }
        $control = $this->activeControl($proof['epoch'], false);
        $profile = $this->contract->installedProfile();
        $this->requireBinding($control, $this->identity(), $profile['hash']);
        if ($profile['version'] < NativeChangeContract::PURCHASE_REVIEW_VERSION || $proof['contract_hash'] !== $control->contract_hash) {
            throw new ApiProblem('NATIVE_PURCHASE_HISTORY_UNAVAILABLE', 'La captura de esta época no incluye referencias de compras revisadas.', 409);
        }
        $state = DB::table(self::PUBLISH)->where('epoch', $control->epoch)->first();
        if (!$state) { throw $this->integrity(); }
        $journal = DB::table(self::INBOX)->where('epoch', $control->epoch)->where('resource_table', 'purchases')
            ->where('native_id', $nativeId)->where('contract_version', NativeChangeContract::PURCHASE_REVIEW_VERSION)
            ->where('stream_sequence', '<=', $state->cursor)->where('revision', '>', $proof['revision']);
        $query = clone $journal;
        if ($beforeEvent !== null) {
            $cursor = (clone $query)->where('event_uuid', $beforeEvent)->first();
            if (!$cursor || !$this->purchaseExcerptImages($cursor, $journal, $decision, $proof)) {
                throw new ApiProblem('NATIVE_PURCHASE_HISTORY_CURSOR', 'La referencia de página no está disponible para esta compra.', 404);
            }
            $query->where('revision', '<', $cursor->revision);
        }
        $rows = [];
        $next = null;
        $scanned = $bytes = 0;
        foreach ($this->purchaseExcerptCandidates($query, $decision['id']) as $row) {
            $bytes += strlen($row->body);
            if (++$scanned > self::EXCERPT_SCAN_LIMIT || $bytes > self::EXCERPT_SCAN_BYTES) {
                throw new ApiProblem('NATIVE_PURCHASE_HISTORY_SCOPE', 'El historial supera el límite de revisión de esta consulta.', 413);
            }
            $images = $this->purchaseExcerptImages($row, $journal, $decision, $proof);
            if ($images === null) { continue; }
            if (count($rows) === self::EXCERPT_SIZE) {
                $next = $rows[self::EXCERPT_SIZE - 1]['id'];
                break;
            }
            $projected = ['id' => $row->event_uuid, 'action' => $row->action, 'recorded_at_utc' => $this->isoUtc($row->recorded_at), ...$images];
            $rows[] = [...$projected, 'projection_hash' => H::content(['format' => 'accounting.purchase-history-excerpt.v1', ...$projected])];
        }
        return ['data' => $rows, 'meta' => ['next_before' => $next,
            'coverage' => 'published_purchase_review_headers', 'integrity' => 'selected_rows_and_source_copies']];
    }

    private function purchaseExcerptCandidates(\Illuminate\Database\Query\Builder $journal, string $claim): iterable
    {
        $ids = [];
        foreach (['before', 'after'] as $side) {
            $matches = (clone $journal)
                ->where("purchase_{$side}_claim", $claim)->orderByDesc('revision')->limit(self::EXCERPT_SCAN_LIMIT + 1)
                ->get(['revision', 'event_uuid']);
            foreach ($matches as $match) {
                $ids[$match->revision] = $match->event_uuid;
            }
        }
        krsort($ids, SORT_NUMERIC);
        foreach (array_chunk(array_slice($ids, 0, self::EXCERPT_SCAN_LIMIT + 1), self::EXCERPT_SIZE) as $batch) {
            yield from (clone $journal)->whereIn('event_uuid', $batch)->orderByDesc('revision')->get();
        }
    }

    private function purchaseExcerptImages(object $row, \Illuminate\Database\Query\Builder $journal, array $decision, array $proof): ?array
    {
        $this->assertExcerptRow($row);
        $body = json_decode($row->body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        $ownBefore = false;
        if ($this->ownPurchaseReview($body->purchase_reviews->before, $decision, $proof, (string) $row->native_id)) {
            $imageHash = H::content($body->before);
            $priorRevision = (int) $row->revision - 1;
            if ($priorRevision === (int) $proof['revision']) {
                $ownBefore = hash_equals($proof['image_hash'], $imageHash);
            } else {
                $prior = (clone $journal)->where('revision', $priorRevision)->first();
                if ($prior && $prior->stream_sequence < $row->stream_sequence) {
                    $this->assertExcerptRow($prior);
                    $previous = json_decode($prior->body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
                    $ownBefore = $this->ownPurchaseReview($previous->purchase_reviews->after, $decision, $proof, (string) $row->native_id)
                        && hash_equals(H::content($previous->after), $imageHash);
                }
            }
        }
        $ownAfter = $this->ownPurchaseReview($body->purchase_reviews->after, $decision, $proof, (string) $row->native_id);
        if (!$ownBefore && !$ownAfter) { return null; }
        return [
            'before' => $this->purchaseExcerptImage($body->before, $ownBefore),
            'after' => $this->purchaseExcerptImage($body->after, $ownAfter),
        ];
    }

    private function ownPurchaseReview(?object $reference, array $decision, array $proof, string $nativeId): bool
    {
        if ($reference === null || $reference->claim_event_id !== $decision['id']) { return false; }
        if ($reference->purchase_id !== $nativeId || $reference->purchase_external_id !== $proof['native_external_id'] ||
            $reference->reviewed_revision !== $proof['revision'] || $reference->claim_event_hash !== $decision['integrity_hash']) {
            throw $this->integrity();
        }
        return true;
    }

    private function purchaseExcerptImage(?object $image, bool $own): array
    {
        if ($image === null) { return ['state' => 'absent']; }
        if (!$own) { return ['state' => 'redacted']; }
        return [
            'state' => 'observed', 'document_type' => $image->document_type_id ?? null, 'series' => $image->series ?? null,
            'number' => $image->number ?? null, 'issue_date' => $image->date_of_issue ?? null, 'source_state' => $image->state_type_id ?? null,
            'currency' => $image->currency_type_id ?? null,
            'amounts' => NativeSalesChange::capturedAmounts($image, ['total_value', 'total_igv', 'total_taxes', 'total', 'exchange_rate_sale']),
        ];
    }

    private function assertExcerptRow(object $row): void
    {
        $sequence = (int) $row->stream_sequence;
        if ($sequence < 1) { throw $this->integrity(); }
        $previous = $sequence === 1 ? null : DB::table(self::INBOX)->where('epoch', $row->epoch)
            ->where('stream_sequence', $sequence - 1)->value('stream_hash');
        if ($sequence > 1 && !is_string($previous)) { throw $this->integrity(); }
        $source = DB::table(self::OUTBOX)->where('event_uuid', $row->event_uuid)->first();
        $this->assertPublishedCopy($row, $source, $row->epoch, $previous);
    }

    /** Inspect a coherent epoch without changing evidence or authorizing a historical restore. */
    public function verify(string $expectedEpoch, ?array $anchor = null): array
    {
        $this->root();
        $result = DB::readSnapshot(fn() => $this->verifiedSnapshot($expectedEpoch, $anchor));
        unset($result['binding']);
        return $result + ['treasury_context_captured' =>
            $result['capture_profile_version'] >= NativeChangeContract::TREASURY_CONTEXT_VERSION,
            'fiscal_tax_changes_captured' => $result['capture_profile_version'] === NativeChangeContract::FISCAL_TAX_CONTEXT_VERSION];
    }

    public function verifiedSnapshot(string $expectedEpoch, ?array $anchor = null): array
    {
        DB::assertReadSnapshot();
        $control = $this->activeControl($expectedEpoch, false);
        $profile = $this->contract->installedProfile();
        $transition = $this->requireBinding($control, $this->identity(), $profile['hash']);
        $state = DB::table(self::PUBLISH)->where('epoch', $control->epoch)->first();
        if (!$state) { throw $this->integrity(); }
        $rebinding = NativeSourceTenant::captureRebinding($control);
        return [...$this->inspectEpoch($control->epoch, $state, $anchor),
            ...($transition === null ? [] : ['profile_transition' => $transition]),
            ...($rebinding === null ? [] : ['binding_receipt_sha256' => NativeSourceTenant::receiptHash((array) $rebinding)]),
            'capture_profile_version' => $profile['version'], 'binding' => [
            'server_uuid' => $rebinding?->original_server_uuid ?? $control->server_uuid,
            'tenant_hash' => $rebinding?->original_tenant_hash ?? $control->tenant_hash,
            'contract_hash' => $control->contract_hash, 'activated_at' => $control->activated_at,
        ]];
    }

    public function verifyRecoverySnapshot(string $epoch, array $anchor, array $earlier = []): array
    {
        DB::assertReadSnapshot();
        $control = $this->activeControl($epoch, false);
        $profile = $this->contract->installedProfile();
        $transition = $this->requireContract($control, $profile['hash']);
        $state = DB::table(self::PUBLISH)->where('epoch', $epoch)->first();
        if (!$state) { throw $this->integrity(); }
        $empty = $anchor === ['sequence' => 0, 'hash' => null];
        $result = $this->inspectEpoch($epoch, $state, $empty ? null : $anchor);
        if ($result['sequence'] !== $anchor['sequence']) {
            throw new ApiProblem('NATIVE_STREAM_CHECKPOINT_MISMATCH', 'El cursor recuperado difiere del último punto de control externo.', 409);
        }
        foreach ($earlier as $checkpoint) {
            if ($checkpoint !== $anchor) { $this->checkpoint($epoch, $checkpoint); }
        }
        $identity = $this->identity();
        $matches = $this->bindingMatches($control, $identity);
        $rebinding = NativeSourceTenant::captureRebinding($control);
        $opening = null;
        if ($profile['version'] === NativeChangeContract::FISCAL_TAX_CONTEXT_VERSION) {
            $boundary = [...$result, 'capture_profile_version' => $profile['version'], 'binding' => [
                'server_uuid' => $rebinding?->original_server_uuid ?? $control->server_uuid,
                'tenant_hash' => $rebinding?->original_tenant_hash ?? $control->tenant_hash,
                'contract_hash' => $control->contract_hash, 'activated_at' => $control->activated_at,
            ]];
            $opening = app(NativeIgtfPublicationBoundary::class)->verifyRetentionOpeningForRecovery($boundary);
        }
        $purchaseRemovals = app(NativePurchasePaymentRemoval::class)->recoveryControls($epoch);
        return [...$result, ...($transition === null ? [] : ['profile_transition' => $transition]),
            ...($opening === null ? [] : ['retention_opening_recovery' => $opening]),
            ...($purchaseRemovals === null ? [] : ['purchase_payment_removal_recovery' => $purchaseRemovals]),
            'external_checkpoint_matched' => true, 'binding_matches' => $matches,
            ...($rebinding === null ? [] : ['binding_receipt_sha256' => NativeSourceTenant::receiptHash((array) $rebinding)]),
            ...($matches ? [] : ['binding_change' => [
                'retained' => ['server_uuid' => $control->server_uuid, 'tenant_hash' => $control->tenant_hash],
                'restored' => $identity,
                'retained_contract_hash' => $control->contract_hash,
                'installed_contract_hash' => $transition['to_hash'] ?? $control->contract_hash,
            ]])];
    }

    public function verifyInactiveSnapshot(): void
    {
        DB::assertReadSnapshot();
        $this->contract->fingerprint();
        $control = DB::table(self::CONTROL)->where('id', 1)->first();
        if (!$control || $control->epoch !== null || $control->server_uuid !== null || $control->tenant_hash !== null ||
            $control->contract_hash !== null || $control->activated_at !== null) { throw $this->integrity(); }
        foreach ([self::PUBLISH, self::OUTBOX, self::INBOX, self::PENDING, self::HEADS] as $table) {
            if (DB::table($table)->exists()) { throw $this->integrity(); }
        }
    }

    public function publishedPurchaseReviewContexts(string $epoch, int $through): iterable
    {
        DB::assertReadSnapshot();
        yield from DB::table(self::INBOX)->where('epoch', $epoch)->where('stream_sequence', '<=', $through)
            ->where('contract_version', NativeChangeContract::PURCHASE_REVIEW_VERSION)
            ->lazyById(8, 'stream_sequence');
    }

    private function purchasePaymentEvidenceQuery(string $epoch, array $filters): \Illuminate\Database\Query\Builder
    {
        $inbox = self::INBOX;
        $owned = fn(string $side) => "$inbox.purchase_{$side}_claim";
        $date = fn(string $side) => DB::raw("($inbox.body #>> '{{$side},date_of_payment}')");
        $claims = PurchaseClaimEvent::query()->selectRaw('id::text')->toBase();
        $range = [$filters['from'], $filters['to']];
        $hasRemovalEvidence = DB::getSchemaBuilder()->hasTable(NativePurchasePaymentRemoval::TABLE);
        return DB::table($inbox)->where("$inbox.epoch", $epoch)
            ->where("$inbox.contract_version", NativeChangeContract::PURCHASE_REVIEW_VERSION)
            ->where(fn($query) => $query->where(fn($payment) => $payment->where("$inbox.resource_table", 'purchase_payments')
                    ->where(fn($sides) => $sides->where(fn($before) => $before->whereIn($owned('before'), $claims)
                        ->where(fn($scope) => $scope->whereBetween($date('before'), $range)
                            ->orWhere(fn($deleted) => $deleted->where("$inbox.action", 'delete')
                                ->where(function ($reversal) use ($inbox, $range, $hasRemovalEvidence) {
                                    $reversal->whereExists(function ($treasury) use ($inbox, $range) {
                                        $treasury->selectRaw('1')->from("$inbox as movement")
                                            ->whereColumn('movement.epoch', "$inbox.epoch")
                                            ->where('movement.resource_table', 'global_payments')
                                            ->where('movement.action', 'update')
                                            ->whereRaw("movement.body #>> '{after,payment_type}' = ?", [\Modules\Accounting\Support\NativePaymentMovement::TYPES['purchases']])
                                            ->whereRaw("(movement.body #>> '{after,payment_id}') = $inbox.native_id::text")
                                            ->whereRaw("(movement.body ->> 'treasury_xid') = ($inbox.body ->> 'treasury_xid')")
                                            ->whereBetween(DB::raw("left(movement.body #>> '{after,treasury_context,reversal,date}', 10)"), $range);
                                    });
                                    if ($hasRemovalEvidence) {
                                        $reversal->orWhereExists(fn($removal) => $removal->selectRaw('1')
                                            ->from(NativePurchasePaymentRemoval::TABLE . ' as removal')
                                            ->whereColumn('removal.event_uuid', "$inbox.event_uuid")
                                            ->whereBetween('removal.effective_date', $range));
                                    }
                                }))))
                        ->orWhere(fn($after) => $after->whereBetween($date('after'), $range)->whereIn($owned('after'), $claims))))
                ->orWhere(fn($parent) => $parent->where("$inbox.resource_table", 'purchases')
                    ->where("$inbox.action", 'delete')
                    ->whereIn($owned('before'), $claims)
                    ->whereRaw($this->nonemptyCascade("$inbox.body", 'purchase_payments'))));
    }

    public function publishedPurchasePaymentReplay(string $epoch, int $after, int $through): iterable
    {
        DB::assertReadSnapshot();
        yield from DB::table(self::INBOX . ' as i')->join(self::OUTBOX . ' as e', 'e.event_uuid', '=', 'i.event_uuid')
            ->where('i.epoch', $epoch)->whereBetween('i.stream_sequence', [$after + 1, $through])
            ->where(fn($query) => $query->where('i.resource_table', 'purchase_payments')
                ->orWhere(fn($parent) => $parent->where('i.resource_table', 'purchases')->where('i.action', 'delete')
                    ->whereRaw($this->nonemptyCascade('i.body', 'purchase_payments'))))
            ->select('i.*', 'e.id as capture_order')->lazyById(8, 'i.stream_sequence', 'stream_sequence');
    }

    public function hasPublishedPurchasePayments(string $epoch, array $filters): bool
    {
        DB::assertReadSnapshot();
        return $this->purchasePaymentEvidenceQuery($epoch, $filters)->exists();
    }

    public function publishedPurchasePayments(string $epoch, int $through, array $filters): iterable
    {
        DB::assertReadSnapshot();
        $inbox = self::INBOX;
        yield from $this->purchasePaymentEvidenceQuery($epoch, $filters)
            ->join(self::OUTBOX . ' as source', 'source.event_uuid', '=', "$inbox.event_uuid")
            ->where("$inbox.stream_sequence", '<=', $through)
            ->select("$inbox.*", 'source.id as capture_order')
            ->lazyById(8, "$inbox.stream_sequence", 'stream_sequence');
    }

    public function purchasePaymentBefore(string $epoch, string $id, int|string $captureOrder): ?object
    {
        DB::assertReadSnapshot();
        // A pending revision must break continuity. Include the retained outbox
        // and return the last capture even when its published copy is absent.
        return DB::table(self::OUTBOX . ' as source')
            ->leftJoin(self::INBOX . ' as published', 'published.event_uuid', '=', 'source.event_uuid')
            ->where('source.epoch', $epoch)->where('source.resource_table', 'purchase_payments')
            ->where('source.native_id', $id)->where('source.id', '<', $captureOrder)
            ->orderByDesc('source.revision')->first(['source.*', 'published.stream_sequence']);
    }

    public function interveningPurchaseDeletion(string $epoch, string $id, int|string $after, int|string $before): bool
    {
        DB::assertReadSnapshot();
        return DB::table(self::OUTBOX)->where('epoch', $epoch)->where('resource_table', 'purchases')
            ->where('native_id', $id)->where('action', 'delete')->where('id', '>', $after)->where('id', '<', $before)
            ->exists();
    }

    public function enabledEpoch(): ?string
    {
        DB::assertReadSnapshot();
        return DB::getSchemaBuilder()->hasTable(self::CONTROL)
            ? DB::table(self::CONTROL)->where('id', 1)->value('epoch')
            : null;
    }

    /** An INSERT cannot reuse an external identity previously seen for this row. */
    public function ambiguousSaleGenerations(string $epoch, ?int $nativeId = null): array
    {
        DB::assertReadSnapshot();
        $inserted = "lower(e.body #>> '{after,external_id}')";
        $before = "lower(prior.body #>> '{before,external_id}')";
        $after = "lower(prior.body #>> '{after,external_id}')";
        return DB::table(self::OUTBOX . ' as e')->where('e.epoch', $epoch)->where('e.resource_table', 'documents')
            ->where('e.action', 'insert')->when($nativeId !== null, fn($query) => $query->where('e.native_id', $nativeId))
            ->whereRaw("json_typeof(e.body #> '{after,external_id}') = 'string'")
            ->whereExists(fn($q) => $q->selectRaw('1')->from(self::OUTBOX . ' as prior')
                ->whereColumn('prior.epoch', 'e.epoch')->whereColumn('prior.resource_table', 'e.resource_table')
                ->whereColumn('prior.native_id', 'e.native_id')->whereColumn('prior.revision', '<', 'e.revision')
                ->whereRaw("($before = $inserted OR $after = $inserted)"))
            ->selectRaw("DISTINCT CONCAT(e.native_id, ':', encode(sha256(convert_to($inserted, 'UTF8')), 'hex')) AS identity")
            ->pluck('identity')->mapWithKeys(fn($key) => [$key => true])->all();
    }

    /** Used inside the same view as verifiedSnapshot and the sealed baseline. */
    public function publishedSales(string $epoch, int $afterSequence, int $throughSequence): iterable
    {
        DB::assertReadSnapshot();
        yield from DB::table(self::INBOX)->where('epoch', $epoch)->where('resource_table', 'documents')
            ->where('stream_sequence', '>', $afterSequence)->where('stream_sequence', '<=', $throughSequence)
            ->lazyById(16, 'stream_sequence');
    }

    /** Select the last published revision at an already verified boundary. */
    public function publishedMovementImages(string $epoch, int $through, array $movementIds): array
    {
        DB::assertReadSnapshot();
        if ($movementIds === []) { return []; }
        return DB::table(self::INBOX)->where('epoch', $epoch)->where('resource_table', 'global_payments')
            ->where('stream_sequence', '<=', $through)->whereIn('native_id', $movementIds)
            ->selectRaw('DISTINCT ON (native_id) native_id, event_uuid, stream_sequence, action, body')
            ->orderBy('native_id')->orderByDesc('revision')->get()->keyBy('native_id')->all();
    }

    /** A document event supplies the old parent and its cascaded children in one body. */
    public function publishedSalesPaymentCascades(string $epoch, int $throughSequence): iterable
    {
        DB::assertReadSnapshot();
        yield from $this->salesPaymentCascades($epoch)->join(self::OUTBOX . ' as source', 'source.event_uuid', '=', self::INBOX . '.event_uuid')
            ->where(self::INBOX . '.stream_sequence', '<=', $throughSequence)
            ->select(self::INBOX . '.*', 'source.id as capture_order')->lazyById(4, self::INBOX . '.stream_sequence', 'stream_sequence');
    }

    public function hasPublishedSalesPaymentCascades(string $epoch): bool
    {
        DB::assertReadSnapshot();
        return $this->salesPaymentCascades($epoch)->exists();
    }

    public function observedCascadeParentChange(string $epoch, string $nativeId, int|string $captureOrder): bool
    {
        DB::assertReadSnapshot();
        // Inspect the retained outbox so a pending publication cannot hide a changed issuer or identity.
        return DB::table(self::OUTBOX)->where('epoch', $epoch)->where('resource_table', 'documents')
            ->where('native_id', $nativeId)->where('id', '<', $captureOrder)->where('action', 'update')
            ->where(function ($query) {
                foreach (['issuer_number', 'external_id'] as $field) {
                    $query->orWhereRaw("(body #>> '{before,{$field}}') IS DISTINCT FROM (body #>> '{after,{$field}}')");
                }
            })->exists();
    }

    public function salesParentChangedAfterPayment(string $epoch, string $nativeId, string $paymentEvent): bool
    {
        DB::assertReadSnapshot();
        $order = DB::table(self::OUTBOX)->where('epoch', $epoch)->where('event_uuid', $paymentEvent)
            ->where('resource_table', 'document_payments')->value('id');
        return $order === null || DB::table(self::OUTBOX)->where('epoch', $epoch)->where('resource_table', 'documents')
            ->where('native_id', $nativeId)->where('id', '>', $order)->exists();
    }

    public function paymentRevisionsBeforeCascade(string $epoch, string $nativeId, int|string $captureOrder): iterable
    {
        DB::assertReadSnapshot();
        yield from DB::table(self::OUTBOX . ' as e')->leftJoin(self::INBOX . ' as i', 'i.event_uuid', '=', 'e.event_uuid')
            ->where('e.epoch', $epoch)->where('e.resource_table', 'document_payments')
            ->where('e.native_id', $nativeId)->where('e.id', '<', $captureOrder)
            ->select('e.*', 'i.stream_sequence')->lazyById(8, 'e.revision', 'revision');
    }

    /** Group the verified published revisions by native ID, including older payment dates. */
    public function publishedSalesPaymentChanges(string $epoch, int $through): iterable
    {
        DB::assertReadSnapshot();
        $query = DB::table(self::INBOX)->where('epoch', $epoch)->where('resource_table', 'document_payments')
            ->where('contract_version', NativeChangeContract::PAYMENT_CONTEXT_VERSION)->where('stream_sequence', '<=', $through)
            ->orderBy('native_id')->orderBy('revision')->limit(16);
        $last = null;
        do {
            $page = clone $query;
            if ($last) {
                $page->where(fn($next) => $next->where('native_id', '>', $last->native_id)
                    ->orWhere(fn($same) => $same->where('native_id', $last->native_id)->where('revision', '>', $last->revision)));
            }
            $rows = $page->get();
            yield from $rows;
            $last = $rows->last();
        } while ($rows->count() === 16);
    }

    /** Both native payment rows and parent cascades belong to the same verified prefix. */
    public function publishedSalesPaymentReplay(string $epoch, int $after, int $through): iterable
    {
        DB::assertReadSnapshot();
        yield from DB::table(self::INBOX . ' as i')->join(self::OUTBOX . ' as e', 'e.event_uuid', '=', 'i.event_uuid')
            ->where('i.epoch', $epoch)->where('i.stream_sequence', '<=', $through)
            ->where(fn($query) => $query
                ->where(fn($payments) => $payments->where('i.resource_table', 'document_payments')->where('i.stream_sequence', '>', $after))
                ->orWhere(fn($documents) => $documents->where('i.resource_table', 'documents')->where('i.action', 'delete')
                    ->whereRaw($this->nonemptyCascade('i.body', 'document_payments'))))
            ->select('i.*', 'e.id as capture_order')->lazyById(8, 'i.stream_sequence', 'stream_sequence');
    }

    public function hasPublishedSalesPaymentChanges(string $epoch): bool
    {
        DB::assertReadSnapshot();
        return DB::table(self::INBOX)->where('epoch', $epoch)->where('resource_table', 'document_payments')
            ->where('contract_version', NativeChangeContract::PAYMENT_CONTEXT_VERSION)->exists();
    }

    /** Return the unique movement change paired with a payment insertion or removal. */
    public function treasuryMovementOnPaymentChange(object $receipt, int $through, string $xid, string $kind): ?object
    {
        DB::assertReadSnapshot();
        $resource = ['sales' => 'document_payments', 'purchases' => 'purchase_payments'][$kind] ?? null;
        if ($receipt->resource_table !== $resource || !in_array($receipt->action, ['insert', 'delete'], true)) { return null; }
        $type = \Modules\Accounting\Support\NativePaymentMovement::TYPES[$kind];
        $events = DB::table(self::OUTBOX . ' as e')->leftJoin(self::INBOX . ' as i', 'i.event_uuid', '=', 'e.event_uuid')
            ->where('e.epoch', $receipt->epoch)
            ->whereRaw("(e.body::json ->> 'treasury_xid') = ?", [$xid])
            ->where(fn($query) => $query
                ->where(fn($p) => $p->where('e.resource_table', $resource)->where('e.native_id', $receipt->native_id))
                ->orWhere(fn($m) => $m->where('e.resource_table', 'global_payments')->where(function ($images) use ($receipt, $type) {
                    foreach (['before', 'after'] as $side) {
                        $images->orWhereRaw("(e.body::json #>> '{{$side},payment_type}') = ? AND (e.body::json #>> '{{$side},payment_id}') = ?",
                            [$type, (string) $receipt->native_id]);
                    }
                })))
            ->orderBy('e.id')->limit(3)->get(['e.*', 'i.stream_sequence']);
        if ($events->count() !== 2) { return null; }
        $inserting = $receipt->action === 'insert';
        if ($events[$inserting ? 0 : 1]->event_uuid !== $receipt->event_uuid) { return null; }
        $movement = $events[$inserting ? 1 : 0];
        if ($movement->resource_table !== 'global_payments' || $movement->action !== ($inserting ? 'insert' : 'update')
            || (int) $movement->contract_version !== NativeChangeContract::TREASURY_CONTEXT_VERSION
            || $movement->stream_sequence === null || (int) $movement->stream_sequence > $through) {
            return null;
        }
        return $movement;
    }

    public function salesTreasuryUnchangedAtReversal(object $reversal, array $proof): bool
    {
        DB::assertReadSnapshot();
        $events = DB::table(self::OUTBOX)->where('epoch', $reversal->epoch);
        $original = (clone $events)->where('event_uuid', $proof['event_id'])->first(['id']);
        $payment = (clone $events)->where('event_uuid', $reversal->event_uuid)->first(['id', 'body']);
        if (!$original || !$payment || (int) $original->id >= (int) $payment->id) { return false; }
        $xid = json_decode($payment->body, false, 512, JSON_THROW_ON_ERROR)->treasury_xid ?? null;
        if ($xid === null) { return false; }

        return !$events->where('resource_table', 'global_payments')->where('id', '>', $original->id)
            ->where(fn($query) => $query->where('id', '<=', $payment->id)->orWhereRaw("(body::json ->> 'treasury_xid') = ?", [$xid]))
            ->where(function ($query) use ($proof, $reversal) {
                $query->where('native_id', $proof['movement_id']);
                foreach (['before', 'after'] as $side) {
                    $query->orWhereRaw("(body::json #>> '{{$side},payment_type}') = ? AND (body::json #>> '{{$side},payment_id}') = ?",
                        [\Modules\Accounting\Support\NativePaymentMovement::TYPES['sales'], (string) $reversal->native_id]);
                }
            })->exists();
    }

    private function salesPaymentCascades(string $epoch): mixed
    {
        return DB::table(self::INBOX)->where(self::INBOX . '.epoch', $epoch)
            ->where(self::INBOX . '.resource_table', 'documents')->where(self::INBOX . '.action', 'delete')
            ->whereRaw($this->nonemptyCascade(self::INBOX.'.body', 'document_payments'));
    }

    private function nonemptyCascade(string $body, string $resource): string
    {
        $value = "($body #> '{cascaded_children,{$resource}}')";
        return "CASE WHEN json_typeof($value) = 'array' THEN json_array_length($value) > 0 ELSE false END";
    }

    private function inspectEpoch(string $epoch, object $state, ?array $anchor): array
    {
        $this->checkpoint($epoch, $anchor);
        foreach ([self::HEADS, self::OUTBOX, self::INBOX, self::PENDING, self::PUBLISH] as $table) {
            if (DB::table($table)->where('epoch', '<>', $epoch)->exists()) { throw $this->integrity(); }
        }
        $sequence = 0;
        $previous = null;
        DB::table(self::INBOX)->where('epoch', $epoch)->chunkById(16, function ($rows) use ($epoch, &$sequence, &$previous) {
            $copies = DB::table(self::OUTBOX)->whereIn('event_uuid', $rows->pluck('event_uuid'))->get()->keyBy('event_uuid');
            foreach ($rows as $row) {
                if ((int) $row->stream_sequence !== ++$sequence) { throw $this->integrity(); }
                $this->assertPublishedCopy($row, $copies->get($row->event_uuid), $epoch, $previous);
                $previous = $row->stream_hash;
            }
        }, 'stream_sequence');
        if ($sequence !== (int) $state->cursor || $previous !== $state->last_hash ||
            $sequence !== DB::table(self::INBOX)->where('epoch', $epoch)->count()) { throw $this->integrity(); }

        $pending = 0;
        DB::table(self::OUTBOX . ' as e')
            ->leftJoin(self::PENDING . ' as p', fn($join) => $join->on('p.outbox_id', '=', 'e.id')->on('p.epoch', '=', 'e.epoch'))
            ->leftJoin(self::INBOX . ' as i', 'i.event_uuid', '=', 'e.event_uuid')
            ->where('e.epoch', $epoch)->select(['e.*', 'p.outbox_id as pending_id', 'i.stream_sequence as delivery'])
            ->chunkById(16, function ($rows) use (&$pending) {
                foreach ($rows as $row) {
                    if (($row->pending_id === null) === ($row->delivery === null)) { throw $this->integrity(); }
                    if ($row->pending_id !== null) {
                        $this->event($row);
                        $pending++;
                    }
                }
            }, 'e.id', 'id');
        if ($pending !== DB::table(self::PENDING)->where('epoch', $epoch)->count()) { throw $this->integrity(); }

        // Distinct count plus positive minimum and matching maximum prove
        // a consecutive revision range even after a damaged schema restore.
        $revisions = DB::table(self::OUTBOX)->where('epoch', $epoch)
            ->selectRaw('resource_table, native_id, COUNT(*) AS row_count, COUNT(DISTINCT revision) AS distinct_count, MIN(revision) AS least_revision, MAX(revision) AS latest_revision')
            ->groupBy('resource_table', 'native_id');
        $invalidHeads = DB::table(self::HEADS . ' as h')->leftJoinSub($revisions, 'r', fn($join) => $join
            ->on('r.resource_table', '=', 'h.resource_table')->on('r.native_id', '=', 'h.native_id'))
            ->where('h.epoch', $epoch)->whereRaw('(r.row_count IS NULL OR r.least_revision <> 1 OR r.latest_revision <> h.revision OR r.row_count <> h.revision OR r.distinct_count <> r.row_count)')->exists();
        $missingHeads = DB::table(self::OUTBOX . ' as e')->leftJoin(self::HEADS . ' as h', fn($join) => $join
            ->on('h.epoch', '=', 'e.epoch')->on('h.resource_table', '=', 'e.resource_table')->on('h.native_id', '=', 'e.native_id'))
            ->where('e.epoch', $epoch)->whereNull('h.native_id')->exists();
        $revision = DB::getDriverName() === 'pgsql' ? 'i.revision' : 'CAST(i.revision AS SIGNED)';
        $outOfOrder = DB::table(self::INBOX . ' as i')->leftJoin(self::INBOX . ' as prior', function ($join) use ($revision) {
            $join->on('prior.epoch', '=', 'i.epoch')->on('prior.resource_table', '=', 'i.resource_table')
                ->on('prior.native_id', '=', 'i.native_id')->whereRaw("prior.revision = $revision - 1");
        })->where('i.epoch', $epoch)->where('i.revision', '>', 1)
            ->where(fn($q) => $q->whereNull('prior.stream_sequence')->orWhereColumn('prior.stream_sequence', '>=', 'i.stream_sequence'))->exists();
        if ($invalidHeads || $missingHeads || $outOfOrder) { throw $this->integrity(); }
        return ['epoch' => $epoch, 'sequence' => $sequence, 'stream_hash' => $previous, 'pending' => $pending,
            'verification_scope' => 'retained_epoch_snapshot', 'external_checkpoint_matched' => $anchor !== null];
    }

    public function publish(int $limit = self::MAX_BATCH, ?string $expectedEpoch = null, ?array $anchor = null, ?callable $beforeCommit = null, ?string $expectedTransition = null, ?string $expectedBindingReceipt = null): array
    {
        $this->root();
        if ($limit < 1 || $limit > self::MAX_BATCH) {
            throw new ApiProblem('NATIVE_STREAM_BATCH_SIZE', 'Publica entre 1 y 100 eventos por transacción.');
        }
        if ($beforeCommit !== null && $anchor === null) { throw $this->integrity(); }
        return DB::transaction(function () use ($limit, $expectedEpoch, $anchor, $beforeCommit, $expectedTransition, $expectedBindingReceipt) {
            $control = $this->activeControl($expectedEpoch, true);
            $state = DB::table(self::PUBLISH)->where('epoch', $control->epoch)->lockForUpdate()->first();
            if (!$state) { throw $this->integrity(); }
            // This is the first consistent view of source evidence. A waiting
            // publisher must see the previously committed publisher's work.
            $transition = $this->requireBinding($control, $this->identity(), $this->contract->fingerprint());
            if ($beforeCommit !== null && ($transition['receipt_hash'] ?? null) !== $expectedTransition) {
                throw new ApiProblem('NATIVE_STREAM_TRANSITION_MISMATCH', 'El recibo de tesorería difiere del registro externo de publicación.', 409);
            }
            if ($beforeCommit !== null) {
                $rebinding = NativeSourceTenant::captureRebinding($control);
                $actualBindingReceipt = $rebinding === null ? null : NativeSourceTenant::receiptHash((array) $rebinding);
                if ($actualBindingReceipt !== $expectedBindingReceipt) {
                    throw new ApiProblem('NATIVE_STREAM_BINDING_RECEIPT', 'El recibo de recuperación difiere del diario externo.', 409);
                }
            }
            $sequence = (int) $state->cursor;
            $previous = $state->last_hash;
            if ($anchor !== null) {
                $this->inspectEpoch($control->epoch, $state, $anchor);
                if ($beforeCommit !== null && $sequence !== $anchor['sequence']) {
                    throw new ApiProblem('NATIVE_STREAM_CHECKPOINT_MISMATCH', 'El cursor publicado difiere del último punto de control externo.', 409);
                }
            }
            $tail = DB::table(self::INBOX)->where('epoch', $control->epoch)->orderByDesc('stream_sequence')->first();
            if ($sequence !== (int) ($tail->stream_sequence ?? 0) || $previous !== ($tail->stream_hash ?? null) ||
                ($tail && ($this->eventHash($this->event($tail)) !== $tail->event_hash ||
                    $this->streamHash($control->epoch, $sequence, $tail->event_hash, $tail->previous_hash) !== $previous))) {
                throw $this->integrity();
            }
            // The pending set preserves a lower ID which commits after a
            // higher ID already entered the inbox.
            $rows = DB::table(self::PENDING . ' as p')->join(self::OUTBOX . ' as e', 'e.id', '=', 'p.outbox_id')
                ->where('p.epoch', $control->epoch)->orderBy('p.outbox_id')->limit($limit)->get(['e.*']);
            $published = 0;
            $bytes = 0;
            foreach ($rows as $row) {
                $event = $this->event($row);
                $bytes += strlen($event['body']);
                if ($bytes > 4 * 1024 * 1024) { break; }
                if ($event['epoch'] !== $control->epoch || $sequence === PHP_INT_MAX) { throw $this->integrity(); }
                $lastRevision = DB::table(self::INBOX)->where('epoch', $event['epoch'])->where('resource_table', $event['resource_table'])
                    ->where('native_id', $event['native_id'])->orderByDesc('revision')->value('revision');
                if ((int) $event['revision'] !== (int) $lastRevision + 1) { throw $this->integrity(); }
                $hash = $this->eventHash($event);
                $streamHash = $this->streamHash($control->epoch, ++$sequence, $hash, $previous);
                DB::table(self::INBOX)->insert([...$event, 'stream_sequence' => $sequence,
                    'event_hash' => $hash, 'previous_hash' => $previous, 'stream_hash' => $streamHash]);
                if (DB::table(self::PENDING)->where('epoch', $control->epoch)->where('outbox_id', $row->id)->delete() !== 1) {
                    throw $this->integrity();
                }
                $previous = $streamHash;
                $published++;
            }
            if ($published) {
                DB::table(self::PUBLISH)->where('epoch', $control->epoch)->update(['cursor' => $sequence, 'last_hash' => $previous]);
            }
            if ($published && $beforeCommit !== null) {
                $beforeCommit(['sequence' => $sequence, 'hash' => $previous]);
            }
            return ['epoch' => $control->epoch, 'published' => $published, 'sequence' => $sequence,
                'stream_hash' => $previous, 'verification_scope' => $anchor === null ? 'verified_tail_and_new_events' : 'verified_retained_epoch_and_new_events',
                'external_checkpoint_matched' => $anchor !== null];
        }, $beforeCommit === null ? 5 : 1);
    }
}
