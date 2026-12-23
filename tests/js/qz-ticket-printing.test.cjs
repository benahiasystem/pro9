const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const { execFileSync } = require('node:child_process');

async function ticketJob(printer) {
    const source = fs.readFileSync('resources/js/utils/qzTrayPrinting.js', 'utf8')
        .replaceAll('export ', '').replaceAll("import('qz-tray')", '({ default: qzMock })');
    let job;
    const context = {
        URL, setTimeout, clearTimeout,
        window: { location: new URL('https://example.test/documents') },
        FileReader: class {
            readAsDataURL() { this.result = 'data:application/pdf;base64,JVBERi0xLjQK'; this.onload(); }
        },
        qzMock: {
            websocket: { isActive: () => true },
            configs: { create: (name, opts) => ({
                getPrinter: () => ({ name }), getOptions: () => ({ copies: 1, ...opts }),
            }) },
            print: async (config, data) => assert.equal(JSON.stringify(data), JSON.stringify(job.params.data)),
        },
    };
    vm.runInNewContext(source, context);
    await context.printQzTicket({
        get: async url => {
            assert.equal(url, 'https://example.test/print/document/123/ticket_58');
            return { data: { type: 'application/pdf' } };
        },
        post: async (url, { message }) => {
            job = JSON.parse(message);
            return { data: { signature: 'test' } };
        },
    }, '/print/document/123/ticket_58', printer);
    return job;
}

function allowed(job) {
    const code = String.raw`require 'vendor/autoload.php';
        $controller = new App\Http\Controllers\Tenant\CertificateQzTrayController();
        $method = new ReflectionMethod($controller, 'isAllowedMessage');
        echo json_encode($method->invoke($controller, json_decode(stream_get_contents(STDIN), true)));`;
    return JSON.parse(execFileSync('php', ['-r', code], { input: JSON.stringify(job) }));
}

test('Roccia58 uses fixed-width raster and accepts only the fixed paper feed', async () => {
    const job = await ticketJob('Roccia58-PDF');
    assert.equal(job.params.printer.name, 'Roccia58');
    assert.equal(job.params.options.density, 203);
    const [pdf, feed] = job.params.data;
    assert.deepEqual(pdf.options, { language: 'ESCPOS', imageEncoding: 'gs_v_0', pageWidth: 384 });
    assert.equal(allowed(job), true);
    pdf.options.pageWidth = 512;
    assert.equal(allowed(job), false);
    pdf.options.pageWidth = 384;
    feed.data = 'AAAA';
    assert.equal(allowed(job), false);
});

test('other printers retain the existing PDF path', async () => {
    const job = await ticketJob('Office');
    assert.equal(job.params.printer.name, 'Office');
    assert.equal(job.params.data.length, 1);
    assert.equal(job.params.data[0].type, 'pixel');
    assert.equal(allowed(job), true);
});
