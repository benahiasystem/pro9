<?php

namespace App\Services\Payments;

use App\Models\Tenant\{Document, SaleNote};
use Modules\Sale\Models\{TechnicalService, TechnicalServicePayment};

/** A conversion must carry every receipt recorded on its technical service. */
final class TechnicalServiceReceiptsRequired
{
    public static function assertPresent($serviceId, array $payments): void
    {
        if (!$serviceId) return;
        if ((new TechnicalService())->getConnection()->transactionLevel() === 0) {
            throw new \LogicException('La conversión del servicio técnico requiere una transacción.');
        }

        $service = TechnicalService::withoutEagerLoads()->lockForUpdate()->findOrFail($serviceId);
        $present = [];
        foreach ($payments as $row) {
            $id = $row['source_technical_service_payment_id']
                ?? (!empty($row['technical_service_id']) ? ($row['id'] ?? null) : null);
            if ($id !== null) $present[(string) $id] = true;
        }

        $required = TechnicalServicePayment::withoutEagerLoads()
            ->where('technical_service_id', $service->id)
            ->orderBy('id')->lockForUpdate()->pluck('id');
        foreach ($required as $id) {
            if (!isset($present[(string) $id])) {
                Classification::error('payments', 'La conversión debe conservar todos los cobros registrados del servicio técnico.');
            }
        }
    }

    /** Prevent new source receipts after a service has become a sale document. */
    public static function assertNotConverted(TechnicalService $service): void
    {
        $document = Document::withoutEagerLoads()->where('technical_service_id', $service->id)
            ->whereNotIn('state_type_id', Document::VOIDED_REJECTED_IDS)->lockForUpdate()->exists();
        $note = SaleNote::withoutEagerLoads()->where('technical_service_id', $service->id)
            ->whereNotIn('state_type_id', Document::VOIDED_REJECTED_IDS)->lockForUpdate()->exists();
        if ($document || $note) {
            Classification::error('technical_service_id', 'El servicio ya fue convertido; registre los pagos desde el comprobante relacionado.');
        }
    }
}
