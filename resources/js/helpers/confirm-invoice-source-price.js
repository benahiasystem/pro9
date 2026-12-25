// ######## INICIO MONEDA DOCUMENTAL DE VENTAS ########
import {confirmedCollection} from './document-creation'
import {isRecordedReceipt} from './payment-classification'

export async function confirmInvoiceSourcePrice(vm, draft, resolveRate = null) {
    if (typeof window === 'undefined' || !window.salesDocumentsVes || draft.document_type_id !== '01' ||
        !(draft.quotation_id || draft.order_note_id || draft.technical_service_id ||
          draft.sale_note_id || draft.sale_notes_relateds?.length || draft.dispatch_id || draft.dispatches_relateds?.length)) {
        return draft;
    }
    let quote;
    try {
        const response = await vm.$http.post('/documents/source-price-preview', draft);
        quote = response.data.data;
    } catch (error) {
        const validation = Object.values(error.response?.data?.errors ?? {})[0];
        if (resolveRate && error.response?.data?.errors?.exchange_rate_sale?.[0]?.includes('tasa temporal')) {
            try {
                await resolveRate(vm, draft.date_of_issue, false)
                return confirmInvoiceSourcePrice(vm, draft)
            } catch (failure) {
                if (failure !== 'cancel' && failure !== 'close') vm.$message.error(failure.message || 'No se pudo registrar la tasa temporal.')
                return null
            }
        }
        vm.$message.error(validation?.[0] || error.response?.data?.message || 'No se pudo calcular la factura en bolívares.');
        return null;
    }
    if (!quote) return draft;
    if (quote.reference?.warning) {
        vm.$message.warning('BCV no disponible. Se usará la tasa de contingencia de ' + quote.reference.date + ' · Bs. ' + quote.rate)
    }
    try {
        await vm.$confirm(
            `${quote.source_total == null ? '' : `Origen: Bs. ${quote.source_total}. `}Tasa: Bs. ${quote.rate} por USD. Nuevo total antes de IGTF: Bs. ${quote.total}. Abonos: Bs. ${quote.applied}. Saldo: Bs. ${quote.balance}.`,
            'Confirmar el nuevo total',
            {confirmButtonText: 'Confirmar', cancelButtonText: 'Volver'}
        );
    } catch {
        return null;
    }
    if (quote.reference) {
        draft = confirmedCollection(draft, quote.total, quote.rate)
        // A single installment follows the confirmed balance. Never change a recorded receipt.
        if (draft.fee?.length === 1 && draft.payment_condition_id !== '01' && draft.fee[0].currency_type_id === 'VES') {
            draft = {...draft, fee: [{...draft.fee[0], amount: quote.balance}]}
        }
        const payments = (draft.payments || []).map(row => {
            if (isRecordedReceipt(row)) return row
            return {...row, exchange_rate: quote.rate, exchange_rate_date: quote.reference.date, exchange_rate_source: quote.reference.source}
        })
        draft = {...draft, payments}
    }
    return {...draft, source_price_confirmation: quote.confirmation,
        ...(quote.reference ? {exchange_rate_sale: quote.rate, exchange_rate_source: quote.reference.source,
            exchange_rate_date: quote.reference.date} : {})};
}
// ######## FIN MONEDA DOCUMENTAL DE VENTAS ########
