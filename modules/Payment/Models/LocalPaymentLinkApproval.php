<?php

namespace Modules\Payment\Models;

use App\Support\Exact\Decimal as D;
use Illuminate\Http\Request;

/** Local QA provider. A browser flag is never evidence that money was received. */
final class LocalPaymentLinkApproval
{
    public static function enabled(Request $request, string $uuid): bool
    {
        if ($request->getHost() !== 'benahia.localhost' || !auth()->user()?->isAdmin() || !auth()->user()->establishment_id) return false;

        // The server must explicitly enable a single QA link for a short period.
        $path = storage_path('framework/testing/payment-link.json');
        if (!is_file($path)) return false;
        $grant = json_decode(file_get_contents($path), true);
        return is_array($grant) && ($grant['uuid'] ?? null) === $uuid
            && is_int($grant['expires'] ?? null) && $grant['expires'] > time() && $grant['expires'] <= time() + 3600;
    }

    public static function fingerprint(PaymentLink $link): string
    {
        $rows = $link->payments()->orderBy('id')->lockForUpdate()->get();
        abort_unless($link->fiscal_environment === 'demo'
            && (int) $link->user_id === (int) auth()->id()
            && $rows->isNotEmpty()
            && $rows->every(fn ($row) => $row->status === PaymentLinkPayment::STATUS_PENDING)
            && D::sum($rows->map(fn ($row) => D::readRequired($row, 'total')))->isEqualTo(D::readRequired($link, 'total')),
            409, 'Revise el entorno, titular y abonos del enlace.');

        return hash('sha256', json_encode([
            'host' => request()->getHost(),
            'currency' => 'VES',
            'link' => $link->only(['id', 'uuid', 'person_id', 'user_id', 'payment_link_type_id', 'total', 'updated_at']),
            'payments' => $rows->map->only(['id', 'record_type', 'record_id', 'total']),
        ], JSON_THROW_ON_ERROR));
    }
}
