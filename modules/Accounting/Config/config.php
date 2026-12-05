<?php

return ['name' => 'Accounting', 'release' => env('ACCOUNTING_RELEASE', '0.1.0-dev'), 'demo' => (bool) env('ACCOUNTING_DEMO_MODE', false), 'isolated_tests' => (bool) env('ACCOUNTING_ISOLATED_INSTANCE', false), 'offline_hours' => 72, 'workspace_max_bytes' => 100 * 1024 * 1024, 'mfa_minutes' => 15, 'private_storage' => storage_path('app/accounting/private'), 'frontend_path' => '/contabilidad/',
    'mfa_required' => (bool) env('ACCOUNTING_MFA_REQUIRED', true),
    'login_mfa_required' => (bool) env('ACCOUNTING_LOGIN_MFA_REQUIRED', true),
    'workspace_backup_scope_key' => env('ACCOUNTING_WORKSPACE_BACKUP_SCOPE_KEY'),
    'archive_recovery' => [
        'public_key' => env('ACCOUNTING_ARCHIVE_RECOVERY_PUBLIC_KEY'),
        'destination' => env('ACCOUNTING_ARCHIVE_RECOVERY_DESTINATION'),
    ],
    'capture_recovery' => ['public_key' => env('ACCOUNTING_CAPTURE_RECOVERY_PUBLIC_KEY')],
    'workspace_signing_seed_file' => env('ACCOUNTING_WORKSPACE_SIGNING_SEED_FILE', storage_path('app/accounting/keys/workspace-ed25519.seed')),
    'reconciliation_schedule' => ['enabled' => (bool) env('ACCOUNTING_RECONCILIATION_SCHEDULES_ENABLED', false)],
    'native_change_schedule' => [
        'enabled' => (bool) env('ACCOUNTING_NATIVE_CHANGE_SCHEDULE_ENABLED', false),
        'targets' => env('ACCOUNTING_NATIVE_CHANGE_SCHEDULE_TARGETS', '[]'),
        'checkpoints' => env('ACCOUNTING_NATIVE_CHANGE_CHECKPOINT_DIR', storage_path('app/accounting/native-publication')),
    ],
    'attachments' => ['scanner_endpoint' => env('ACCOUNTING_ATTACHMENT_SCANNER', ''), 'signature_hours' => 168, 'max_bytes' => 5 * 1024 * 1024]];
