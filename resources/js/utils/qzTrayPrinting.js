const preferenceKey = 'sab.ticket-printer';
let connection;

export function getTicketPrinter() {
    try {
        return JSON.parse(localStorage.getItem(preferenceKey)) || { provider: 'buho', name: '' };
    } catch {
        return { provider: 'buho', name: '' };
    }
}

export function setTicketPrinter(preference) {
    localStorage.setItem(preferenceKey, JSON.stringify(preference));
}

async function connect(qz, http) {
    if (qz.websocket.isActive()) return;
    if (!connection) {
        connection = (async () => {
            const { data: certificate } = await http.get('/certificates-qztray/digital', {
                responseType: 'text',
                timeout: 10000,
            });
            qz.security.setCertificatePromise(resolve => resolve(certificate));
            qz.security.setSignatureAlgorithm('SHA512');
            await qz.websocket.connect();
        })().finally(() => {
            connection = null;
        });
    }
    await connection;
}

async function signQzCall(http, call, params, timestamp) {
    const message = JSON.stringify({ call, params, timestamp });
    const response = await http.post('/certificates-qztray/sign', { message }, { timeout: 15000 });
    return response.data.signature;
}

export async function listQzPrinters(http) {
    const { default: qz } = await import('qz-tray');
    await connect(qz, http);
    const timestamp = Date.now();
    const signature = await signQzCall(http, 'printers.find', {}, timestamp);
    const result = await qz.printers.find(undefined, signature, timestamp);
    return [].concat(result || []);
}

export async function printQzTicket(http, url, printer) {
    if (!printer) throw new Error('Configure el nombre de la impresora en la pestaña Impresión.');

    const ticket = new URL(url, window.location.href);
    if (ticket.origin !== window.location.origin) throw new Error('La dirección del ticket debe pertenecer a SAB.');
    if (/\/(?:print\/document|sale-notes\/print)\/[^/]+\/ticket$/.test(ticket.pathname)) {
        ticket.pathname += '_58';
    }
    const { data: pdf } = await http.get(ticket.href, { responseType: 'blob', timeout: 20000 });
    if (pdf.type !== 'application/pdf') throw new Error('SAB no devolvió un ticket PDF.');

    const base64 = await new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(reader.result.split(',', 2)[1]);
        reader.onerror = () => reject(new Error('No se pudo leer el ticket PDF.'));
        reader.readAsDataURL(pdf);
    });
    const { default: qz } = await import('qz-tray');
    await connect(qz, http);

    const printOptions = { jobName: 'Ticket SAB' };
    if (printer === 'Roccia58-PDF') {
        printOptions.units = 'mm';
        printOptions.margins = { left: 5, right: 5, top: 0, bottom: 0 };
    }
    const config = qz.configs.create(printer, printOptions);
    const data = [{ type: 'pixel', format: 'pdf', flavor: 'base64', data: base64 }];
    const timestamp = Date.now();
    const params = { printer: config.getPrinter(), options: config.getOptions(), data };
    const signature = await signQzCall(http, 'print', params, timestamp);
    let timer;
    try {
        await Promise.race([
            qz.print(config, data, signature, timestamp),
            new Promise((resolve, reject) => {
                timer = setTimeout(() => reject(new Error('QZ Tray no confirmó el envío. Revise la cola antes de reintentar.')), 30000);
            }),
        ]);
    } finally {
        clearTimeout(timer);
    }
}
