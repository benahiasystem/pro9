<?php

namespace Modules\Accounting\Services;

use Illuminate\Support\Str;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Support\NativeSourceTenant;

/** A local journal outside the tenant DB. One scheduler host owns a target. */
final class NativeChangeCheckpoint
{
    public function __construct(private NativeChangeStream $stream)
    {
    }

    private function unavailable(): ApiProblem
    {
        return new ApiProblem('NATIVE_STREAM_EXTERNAL_STATE', 'El registro externo no está disponible o necesita revisión antes de publicar.', 409);
    }

    private function valid(mixed $anchor): bool
    {
        return is_array($anchor) && count($anchor) === 2 && is_int($anchor['sequence'] ?? null) &&
            $anchor['sequence'] > 0 && is_string($anchor['hash'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $anchor['hash']);
    }

    private function path(string $hostname, string $epoch, bool $initialize): string
    {
        $directory = config('accounting.native_change_schedule.checkpoints');
        if (!is_string($directory) || !str_starts_with($directory, '/') ||
            !Str::isUuid($epoch)) { throw $this->unavailable(); }
        if ($initialize && !is_dir($directory)) { @mkdir($directory, 0700, true); }
        if (!is_dir($directory)) { throw $this->unavailable(); }
        if (is_link($directory) || (fileperms($directory) & 0077) !== 0) { throw $this->unavailable(); }
        $path = rtrim($directory, '/') . '/' . hash('sha256', $hostname . "\0" . $epoch);
        if (is_link($path . '.lock') || is_link($path . '.json')) { throw $this->unavailable(); }
        return $path;
    }

    private function locked(string $hostname, string $epoch, callable $operation): array
    {
        $path = $this->path($hostname, $epoch, true);
        $locks = [];
        try {
            foreach ([$this->lockPath($path, $epoch), $path . '.lock'] as $lockPath) {
                $lock = @fopen($lockPath, 'c+b');
                if (!$lock) { throw $this->unavailable(); }
                $locks[] = $lock;
                if (!@chmod($lockPath, 0600) || !flock($lock, LOCK_EX | LOCK_NB)) { throw $this->unavailable(); }
            }
            return $operation($path . '.json');
        } finally {
            foreach (array_reverse($locks) as $lock) { fclose($lock); }
        }
    }

    private function lockPath(string $path, string $epoch): string
    {
        $lock = dirname($path) . '/' . hash('sha256', 'native-epoch:' . $epoch) . '.lock';
        if (is_link($lock)) { throw $this->unavailable(); }
        return $lock;
    }

    private function requireJournalHostname(string $hostname, string $epoch, array $aliases): void
    {
        foreach ($aliases as $alias) {
            if ($alias !== $hostname && file_exists($this->path($alias, $epoch, false) . '.json')) {
                throw new ApiProblem('NATIVE_STREAM_JOURNAL_HOSTNAME', 'Usa el dominio registrado en el diario de esta época.', 409);
            }
        }
    }

    private function load(string $path, string $hostname, string $epoch, array $seed): array
    {
        if (!$this->valid($seed) || !is_file($path) || (fileperms($path) & 0077) !== 0) { throw $this->unavailable(); }
        $raw = @file_get_contents($path, false, null, 0, 4097);
        $state = $raw !== false && strlen($raw) <= 4096 ? json_decode($raw, true) : null;
        if (!is_array($state) || ($state['version'] ?? null) !== 1 || ($state['hostname'] ?? null) !== $hostname ||
            ($state['epoch'] ?? null) !== $epoch || ($state['seed'] ?? null) !== $seed ||
            !$this->valid($state['committed'] ?? null) || $state['committed']['sequence'] < $seed['sequence'] ||
            ($state['committed']['sequence'] === $seed['sequence'] && $state['committed']['hash'] !== $seed['hash']) ||
            !array_key_exists('pending', $state)) { throw $this->unavailable(); }

        if ($state['pending'] !== null && (!$this->valid($state['pending']) ||
            $state['pending']['sequence'] <= $state['committed']['sequence'] ||
            $state['pending']['sequence'] - $state['committed']['sequence'] > NativeChangeStream::MAX_BATCH)) {
            throw $this->unavailable();
        }
        $transition = $state['profile_transition_hash'] ?? null;
        if ($transition !== null && (!is_string($transition) || !preg_match('/^[a-f0-9]{64}$/D', $transition))) {
            throw $this->unavailable();
        }
        if (array_key_exists('binding_intent', $state)) {
            $intent = $state['binding_intent'];
            if (!is_array($intent) || array_keys($intent) !== ['review_sha256', 'authorization_sha256', 'source_fence_sha256']) {
                throw $this->unavailable();
            }
            foreach ($intent as $hash) {
                if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)) { throw $this->unavailable(); }
            }
        }
        foreach (['binding_receipt_sha256', 'binding_pending_receipt_sha256'] as $field) {
            if (isset($state[$field]) && (!is_string($state[$field]) || !preg_match('/^[a-f0-9]{64}$/D', $state[$field]))) {
                throw $this->unavailable();
            }
        }
        if (isset($state['binding_pending_receipt_sha256']) && !isset($state['binding_intent'])) {
            throw $this->unavailable();
        }
        return $state;
    }

    public function recordBindingIntent(string $hostname, string $epoch, array $seed,
        string $expectedControls, string $authorizationPath): array
    {
        return $this->locked($hostname, $epoch, function ($path) use ($hostname, $epoch, $seed, $expectedControls, $authorizationPath) {
            $state = $this->load($path, $hostname, $epoch, $seed);
            if ($state['pending'] !== null) { throw $this->unavailable(); }
            $intent = $this->authorizedBindingIntent($hostname, $epoch, $seed, $expectedControls, $authorizationPath, $state);
            if (isset($state['binding_intent']) && $state['binding_intent'] !== $intent) {
                $previous = $state['binding_intent'];
                if ($previous['review_sha256'] !== $intent['review_sha256'] ||
                    $previous['source_fence_sha256'] !== $intent['source_fence_sha256']) {
                    throw $this->unavailable();
                }
                // The restored database still has the preceding binding,
                // since a renewed authorization requires a new live review.
                unset($state['binding_pending_receipt_sha256']);
            }
            $state['binding_intent'] = $intent;
            $this->save($path, $state);
            return $intent;
        });
    }

    public function applyBindingIntent(string $hostname, string $epoch, array $seed,
        string $expectedControls, string $authorizationPath): array
    {
        return $this->locked($hostname, $epoch, function ($path) use ($hostname, $epoch, $seed, $expectedControls, $authorizationPath) {
            $state = $this->load($path, $hostname, $epoch, $seed);
            $intent = $state['binding_intent'] ?? null;
            $completed = $state['binding_receipt_sha256'] ?? null;
            $expectedReceipt = $intent === null ? $completed : ($state['binding_pending_receipt_sha256'] ?? null);
            if (($intent === null && $completed === null) || ($intent !== null && $state['pending'] !== null)) {
                throw $this->unavailable();
            }
            $receipt = $this->stream->applyRestoredBinding($epoch, function (?object $existing, bool $alreadyBound) use (
                $hostname, $epoch, $seed, $expectedControls, $authorizationPath, $state, $intent, $completed
            ) {
                if ($intent === null) {
                    if (!$alreadyBound || $existing === null || NativeSourceTenant::receiptHash((array) $existing) !== $completed) {
                        throw $this->unavailable();
                    }
                    return [];
                }
                $verified = $alreadyBound && $existing !== null
                    ? array_intersect_key((array) $existing, $intent)
                    : $this->authorizedBindingIntent($hostname, $epoch, $seed, $expectedControls, $authorizationPath, $state);
                if ($verified !== $intent) { throw $this->unavailable(); }
                return $intent;
            }, function (array $candidate) use ($path, &$state, $expectedReceipt) {
                $hash = NativeSourceTenant::receiptHash($candidate);
                if ($expectedReceipt !== null && $hash !== $expectedReceipt) { throw $this->unavailable(); }
                if ($expectedReceipt === null) {
                    $state['binding_pending_receipt_sha256'] = $hash;
                    $this->save($path, $state);
                }
            });
            if ($intent !== null) {
                $state['binding_receipt_sha256'] = NativeSourceTenant::receiptHash($receipt);
                unset($state['binding_intent'], $state['binding_pending_receipt_sha256']);
                $this->save($path, $state);
            }
            return $receipt + ['receipt_sha256' => $state['binding_receipt_sha256']];
        });
    }

    private function authorizedBindingIntent(string $hostname, string $epoch, array $seed, string $expectedControls,
        string $authorizationPath, array $state): array
    {
        $result = app(RecoveryReadiness::class)->verifyWithScheduledCheckpoint(
            $hostname, $epoch, $state['committed'], $seed,
            $state['profile_transition_hash'] ?? null, $state['binding_receipt_sha256'] ?? null, $expectedControls
        );
        $review = $result['capture_binding_review'] ?? null;
        $authorization = $review === null ? null : app(\Modules\Accounting\Support\CaptureRecoveryAuthorization::class)
            ->read($authorizationPath, $review);
        if ($authorization === null) {
            throw new ApiProblem('NATIVE_STREAM_BINDING_AUTHORIZATION', 'La autorización no corresponde al destino restaurado y verificado.', 409);
        }
        return ['review_sha256' => $authorization['review_sha256'],
            'authorization_sha256' => $authorization['authorization_sha256'],
            'source_fence_sha256' => $authorization['source_fence_sha256']];
    }

    private function requireNoBindingIntent(array $state): void
    {
        if (isset($state['binding_intent'])) {
            throw new ApiProblem('NATIVE_STREAM_BINDING_INTENT_PENDING', 'El registro externo conserva una autorización de recuperación pendiente.', 409);
        }
    }

    private function verifyTransition(array $state, array $result): void
    {
        if (($state['profile_transition_hash'] ?? null) !== ($result['profile_transition']['receipt_hash'] ?? null)) {
            throw new ApiProblem('NATIVE_STREAM_TRANSITION_MISMATCH', 'El recibo de tesorería difiere del registro externo de publicación.', 409);
        }
    }

    private function verifyBindingReceipt(array $state, array $result): void
    {
        if (($state['binding_receipt_sha256'] ?? null) !== ($result['binding_receipt_sha256'] ?? null)) {
            throw new ApiProblem('NATIVE_STREAM_BINDING_RECEIPT', 'El recibo de recuperación difiere del diario externo.', 409);
        }
    }

    public function publishManually(string $hostname, string $epoch, ?array $anchor, int $limit, array $aliases = []): array
    {
        return $this->locked($hostname, $epoch, function ($path) use ($hostname, $epoch, $anchor, $limit, $aliases) {
            $this->requireJournalHostname($hostname, $epoch, $aliases);
            if (file_exists($path)) {
                throw new ApiProblem('NATIVE_STREAM_PUBLICATION_SCHEDULED', 'Publica con el diario externo de esta época.', 409);
            }
            return $this->stream->publish($limit, $epoch, $anchor);
        });
    }

    public function upgradeTreasuryManually(string $hostname, string $epoch, array $anchor, array $aliases = []): array
    {
        return $this->locked($hostname, $epoch, function ($path) use ($hostname, $epoch, $anchor, $aliases) {
            $this->requireJournalHostname($hostname, $epoch, $aliases);
            if (file_exists($path)) {
                throw new ApiProblem('NATIVE_STREAM_TRANSITION_SCHEDULED', 'Usa el diario externo de publicación para cambiar el perfil de esta época.', 409);
            }
            return $this->stream->upgradeTreasury($epoch, $anchor);
        });
    }

    public function upgradeTreasury(string $hostname, string $epoch, array $seed): array
    {
        return $this->locked($hostname, $epoch, function ($path) use ($hostname, $epoch, $seed) {
            $state = $this->load($path, $hostname, $epoch, $seed);
            $this->requireNoBindingIntent($state);
            if ($state['pending'] !== null) { throw $this->unavailable(); }
            return $this->stream->upgradeTreasury($epoch, $state['committed'], function ($receipt) use ($path, $state) {
                $stored = $state['profile_transition_hash'] ?? null;
                if ($stored !== null && $stored !== $receipt['receipt_hash']) { throw $this->unavailable(); }
                $state['profile_transition_hash'] = $receipt['receipt_hash'];
                $this->save($path, $state);
            });
        });
    }

    public function verifyRecovery(string $hostname, string $epoch, array $seed): array
    {
        $path = $this->path($hostname, $epoch, false);
        $lockPath = $path . '.lock';
        if (!is_file($lockPath) || (fileperms($lockPath) & 0077) !== 0) { throw $this->unavailable(); }
        $lock = @fopen($lockPath, 'rb');
        if (!$lock) { throw $this->unavailable(); }
        try {
            if (!flock($lock, LOCK_SH | LOCK_NB)) { throw $this->unavailable(); }
            $state = $this->load($path . '.json', $hostname, $epoch, $seed);
            $anchor = $state['pending'] ?? $state['committed'];
            $earlier = $state['pending'] === null ? [$seed] : [$seed, $state['committed']];
            $result = $this->stream->verifyRecoverySnapshot($epoch, $anchor, $earlier);
            $this->verifyTransition($state, $result);
            if ($result['binding_matches']) { $this->requireNoBindingIntent($state); }
            $this->verifyBindingReceipt($state, $result);
            return [...$result, 'committed_checkpoint' => $state['committed'], 'pending_checkpoint' => $state['pending']];
        } finally {
            fclose($lock);
        }
    }

    private function save(string $path, array $state): void
    {
        $temporary = $path . '.' . Str::uuid() . '.tmp';
        $file = @fopen($temporary, 'xb');
        if (!$file) { throw $this->unavailable(); }
        $directory = null;
        try {
            $body = json_encode($state, JSON_THROW_ON_ERROR) . "\n";
            if (!@chmod($temporary, 0600) || fwrite($file, $body) !== strlen($body) || !fflush($file) || !fsync($file) ||
                !@rename($temporary, $path)) { throw $this->unavailable(); }
            $directory = @fopen(dirname($path), 'rb');
            if (!$directory || !@fsync($directory)) { throw $this->unavailable(); }
        } finally {
            fclose($file);
            if (is_resource($directory)) { fclose($directory); }
            if (file_exists($temporary)) { @unlink($temporary); }
        }
    }

    public function arm(string $hostname, string $epoch, array $seed, array $aliases = []): array
    {
        return $this->locked($hostname, $epoch, function ($path) use ($hostname, $epoch, $seed, $aliases) {
            $this->requireJournalHostname($hostname, $epoch, $aliases);
            if (!$this->valid($seed) || file_exists($path)) { throw $this->unavailable(); }
            $verified = $this->stream->verify($epoch, $seed);
            if ($verified['sequence'] !== $seed['sequence'] || isset($verified['binding_receipt_sha256'])) {
                throw $this->unavailable();
            }
            $this->save($path, ['version' => 1, 'hostname' => $hostname, 'epoch' => $epoch, 'seed' => $seed,
                'committed' => $seed, 'pending' => null,
                'profile_transition_hash' => $verified['profile_transition']['receipt_hash'] ?? null]);
            return ['epoch' => $epoch, 'armed' => true, ...$seed];
        });
    }

    public function run(string $hostname, string $epoch, array $seed, int $limit): array
    {
        return $this->locked($hostname, $epoch, function ($path) use ($hostname, $epoch, $seed, $limit) {
            $state = $this->load($path, $hostname, $epoch, $seed);
            $this->requireNoBindingIntent($state);

            if ($state['pending'] !== null) {
                // A previous database commit must be visible before clearing
                // its durable intent. A rollback and a restore are ambiguous.
                $verified = $this->stream->verify($epoch, $state['pending']);
                $this->verifyTransition($state, $verified);
                $this->verifyBindingReceipt($state, $verified);
                $state['committed'] = $state['pending'];
                $state['pending'] = null;
                $this->save($path, $state);
            }

            $result = $this->stream->publish($limit, $epoch, $state['committed'], function ($next) use ($path, &$state) {
                $state['pending'] = $next;
                $this->save($path, $state);
            }, $state['profile_transition_hash'] ?? null, $state['binding_receipt_sha256'] ?? null);
            if ($state['pending'] !== null) {
                $state['committed'] = $state['pending'];
                $state['pending'] = null;
                $this->save($path, $state);
            }
            return $result;
        });
    }
}
