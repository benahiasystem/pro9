<?php

namespace Modules\Accounting\Services;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;

/** The schedule accepts explicit tenant bindings and anchors kept outside the tenant database. */
final class NativeChangeScheduleRegistration
{
    private \WeakMap $registered;

    public function __construct()
    {
        $this->registered = new \WeakMap();
    }

    private function entries(): array
    {
        $config = config('accounting.native_change_schedule.targets', '[]');
        if (is_string($config)) {
            $config = json_decode($config, true);
        }
        if (!is_array($config) || !array_is_list($config) || count($config) > 25) {
            throw new \InvalidArgumentException('La configuración de publicación de cambios nativos no es válida.');
        }
        $entries = [];
        foreach ($config as $row) {
            $hostname = is_array($row) ? ($row['hostname'] ?? null) : null;
            $epoch = is_array($row) ? ($row['epoch'] ?? null) : null;
            $sequence = is_array($row) ? ($row['sequence'] ?? null) : null;
            $hash = is_array($row) ? ($row['hash'] ?? null) : null;
            $limit = is_array($row) ? ($row['limit'] ?? NativeChangeStream::MAX_BATCH) : null;
            if (!is_string($hostname) || strlen($hostname) > 253 ||
                !preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/D', $hostname) ||
                !is_string($epoch) || strtolower($epoch) !== $epoch || !Str::isUuid($epoch) ||
                !is_int($sequence) || $sequence < 1 || !is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash) ||
                !is_int($limit) || $limit < 1 || $limit > NativeChangeStream::MAX_BATCH ||
                isset($entries[$hostname]) || array_diff(array_keys($row), ['hostname', 'epoch', 'sequence', 'hash', 'limit'])) {
                throw new \InvalidArgumentException('La configuración de un destino de cambios nativos no es válida.');
            }
            $entries[$hostname] = compact('epoch', 'sequence', 'hash', 'limit');
        }
        return $entries;
    }

    public function register(Schedule $schedule): void
    {
        if (!config('accounting.native_change_schedule.enabled', false) || isset($this->registered[$schedule])) { return; }
        try {
            $entries = $this->entries();
        } catch (\InvalidArgumentException) {
            Log::error('NATIVE_STREAM_SCHEDULE_CONFIG · La programación de cambios nativos no se registró.');
            return;
        }
        foreach ($entries as $hostname => $entry) {
            $name = 'accounting-native-changes-' . hash('sha256', $hostname);
            $schedule->command('accounting:native-changes', [
                'publish',
                '--automatic',
                '--hostname' => $hostname,
                '--epoch' => $entry['epoch'],
                '--checkpoint-sequence' => $entry['sequence'],
                '--checkpoint-hash' => $entry['hash'],
                '--limit' => $entry['limit'],
            ])->everyMinute()->withoutOverlapping(15)->name($name)->onFailure(static function () use ($name) {
                Log::error('NATIVE_STREAM_SCHEDULE_FAILED · La publicación de cambios requiere revisión.', ['job' => $name]);
            });
        }
        $this->registered[$schedule] = true;
    }
}
