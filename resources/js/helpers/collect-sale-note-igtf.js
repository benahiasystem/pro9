export async function postInvoiceWithSaleNoteIgtf(vm, url, payload) {
    try {
        return await vm.$http.post(url, payload);
    } catch (error) {
        const data = error.response?.data;
        if (data?.code !== 'SALE_NOTE_IGTF_REQUIRED') throw error;
        const { amount, currency, method, confirmation } = data.collection;
        try {
            await vm.$confirm(
                `Confirme cuando haya recibido ${currency} ${amount} por ${method}. Este cobro corresponde solo al IGTF de los abonos registrados en la nota.`,
                'Cobrar IGTF antes de emitir',
                { confirmButtonText: 'Confirmar cobro y emitir', cancelButtonText: 'Volver', type: 'warning' }
            );
        } catch (cancelled) {
            return null;
        }
        try {
            return await vm.$http.post(url, { ...payload, sale_note_igtf_confirmation: confirmation });
        } catch (retryError) {
            const retryData = retryError.response?.data;
            if (retryData?.code === 'SALE_NOTE_IGTF_REQUIRED') {
                retryData.message = 'Cambió el cálculo o la caja. Revise el efectivo recibido antes de volver a confirmar.';
            }
            throw retryError;
        }
    }
}
