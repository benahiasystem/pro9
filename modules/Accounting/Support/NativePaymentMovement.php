<?php

namespace Modules\Accounting\Support;

use App\Models\Tenant\{BankAccount, Cash, DocumentPayment, PurchasePayment};
use App\Support\Exact\Decimal as D;
use DateTimeImmutable;

/** Observes the recorded destination, independent of today's payment catalog. */
final class NativePaymentMovement
{
    public const TYPES = ['sales' => DocumentPayment::class, 'purchases' => PurchasePayment::class];

    /** This projection is used only after the stream has confirmed the movement and its payment. */
    public static function historicalDestination(object $movement, string $kind, object $payment, ?string $currency): ?array
    {
        $native = json_decode($movement->body, false, 512, JSON_THROW_ON_ERROR)->after;
        $native->report_context = json_encode($native->treasury_context, JSON_THROW_ON_ERROR);
        $proof = self::inspect([$native], $kind, $payment->payment_method_type_id ?? null, $currency, $payment->date_of_payment);
        if ($proof['state'] !== 'active') { return null; }
        return ['movement_id' => $native->id, 'event_id' => $movement->event_uuid,
            'destination_type' => $native->destination_type, 'destination_id' => $native->destination_id];
    }

    public static function validHistoricalDestination(mixed $proof): bool
    {
        return is_array($proof) && count($proof) === 4
            && \Illuminate\Support\Str::isUuid($proof['event_id'] ?? '')
            && is_string($proof['movement_id'] ?? null) && preg_match('/^[1-9][0-9]{0,19}$/D', $proof['movement_id'])
            && is_string($proof['destination_id'] ?? null) && preg_match('/^[1-9][0-9]{0,19}$/D', $proof['destination_id'])
            && in_array($proof['destination_type'] ?? null, [Cash::class, BankAccount::class], true);
    }

    public static function inspect(array $rows, string $kind, mixed $methodId, ?string $currency, string $date): array
    {
        $proof = ['count' => count($rows), 'movement' => null, 'state' => 'unverified'];
        if (count($rows) !== 1) {
            return $proof;
        }
        $row = $rows[0];
        $context = self::context($row->report_context ?? null);
        $method = $context['method'] ?? null;
        $method = is_array($method) && !array_is_list($method)
            ? array_intersect_key($method, array_flip(['catalog', 'id', 'description', 'collection_kind', 'currency_type_id', 'cash_currency_type_id', 'bank_account_id']))
            : null;
        $destination = isset($row->destination_id) ? (string) $row->destination_id : null;
        $reversal = $context['reversal'] ?? null;
        $proof['movement'] = [
            'id' => (string) $row->id, 'destination_type' => $row->destination_type ?? null, 'destination_id' => $destination,
            'version' => $context['version'] ?? null, 'method' => $method, 'currency' => $context['currency_type_id'] ?? null,
            'date' => $context['date'] ?? null, 'direction' => $context['direction'] ?? null, 'reversal' => $reversal,
            'destination_label' => $context['destination_label'] ?? null,
        ];
        if (($context['version'] ?? null) !== 2 || !in_array($currency, ['VES', 'USD'], true) ||
            ($context['currency_type_id'] ?? null) !== $currency || ($context['date'] ?? null) !== $date ||
            ($context['direction'] ?? null) !== ($kind === 'sales' ? 'income' : 'egress') ||
            ($method['catalog'] ?? null) !== 'payment_method_types' || !self::identifier($method['id'] ?? null) ||
            !self::identifier($methodId) || (string) $method['id'] !== (string) $methodId ||
            $destination === null || !preg_match('/^[1-9][0-9]*$/D', $destination)) {
            return $proof;
        }
        // Supplier payments use the document currency. The method's receipt
        // currency only governs receipts, while the cash currency is fixed.
        if ((in_array($kind, ['sales', 'change'], true) && !empty($method['currency_type_id']) && $method['currency_type_id'] !== $currency) ||
            (!empty($method['cash_currency_type_id']) && $method['cash_currency_type_id'] !== $currency)) {
            return $proof;
        }
        $matchesDestination = match ($method['collection_kind'] ?? null) {
            'cash' => $row->destination_type === Cash::class && (string) ($row->cash_session_id ?? '') === $destination,
            'account' => $row->destination_type === BankAccount::class &&
                self::identifier($method['bank_account_id'] ?? null) && (string) $method['bank_account_id'] === $destination,
            default => false,
        };
        if ($matchesDestination) {
            $proof['state'] = $reversal === null ? 'active' : (self::recordedReversal($reversal, $date) ? 'reversed' : 'unverified');
        }
        return $proof;
    }

    private static function context(mixed $raw): ?array
    {
        if (!is_string($raw)) { return null; }
        try {
            $object = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
            return $object instanceof \stdClass ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            return null;
        }
    }

    private static function recordedReversal(mixed $reversal, string $paymentDate): bool
    {
        $date = $reversal['date'] ?? null;
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $date)) {
            return false;
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date);
        return $parsed instanceof DateTimeImmutable && $parsed->format('Y-m-d H:i:s') === $date &&
            substr($date, 0, 10) >= $paymentDate && is_string($reversal['reason'] ?? null) && trim($reversal['reason']) !== '';
    }

    public static function reversalMatches(array $movement, array $amount, array $tax): bool
    {
        $snapshot = $movement['reversal']['amounts'] ?? null;
        if (($snapshot['version'] ?? null) !== D::VERSION || !is_array($snapshot['values'] ?? null)) {
            return false;
        }
        $expected = ['amount' => $amount, 'principal' => D::fraction(D::of($amount)->minus(D::of($tax))), 'tax' => $tax];
        foreach ($expected as $field => $value) {
            $recorded = $snapshot['values'][$field] ?? null;
            if (($recorded['n'] ?? null) !== $value['n'] || ($recorded['d'] ?? null) !== $value['d']) { return false; }
        }
        return true;
    }

    private static function identifier(mixed $value): bool
    {
        return is_int($value) && $value > 0 || is_string($value) && trim($value) !== '';
    }
}
