const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const { execFileSync } = require('node:child_process');

function loadQzPrinting(context) {
    const source = fs.readFileSync('resources/js/utils/qzTrayPrinting.js', 'utf8')
        .replaceAll('export ', '').replaceAll("import('qz-tray')", '({ default: qzMock })');
    vm.runInNewContext(source, context);
}

test('the tenant layout starts without the legacy global QZ scripts or a public signer', () => {
    const layout = fs.readFileSync('resources/views/tenant/layouts/app.blade.php', 'utf8');
    const scripts = layout.match(/<script\b[^>]*\bsrc=[^>]*>/gi) || [];
    assert.doesNotMatch(scripts.join('\n'), /js\/(?:sign-message|qz-tray|function-qztray)\.js/);
    assert.equal(fs.existsSync('public/js/sign-message.js'), false);
});

test('printer discovery connects on demand and uses the server signature without a global qz', async () => {
    const calls = [];
    let certificate, job;
    const context = {
        qzMock: {
            security: {
                setCertificatePromise: provider => { certificate = provider; },
                setSignatureAlgorithm: algorithm => assert.equal(algorithm, 'SHA512'),
            },
            websocket: {
                isActive: () => false,
                connect: async () => {
                    assert.equal(await new Promise(certificate), 'test-certificate');
                    calls.push('connect');
                },
            },
            printers: {
                find: async (query, signature, timestamp) => {
                    assert.equal(query, undefined);
                    assert.equal(signature, 'test-signature');
                    assert.deepEqual(job, { call: 'printers.find', params: {}, timestamp });
                    calls.push('find');
                    return ['Office'];
                },
            },
        },
    };
    loadQzPrinting(context);
    assert.deepEqual(calls, []);
    const names = await context.listQzPrinters({
        get: async url => {
            calls.push(url);
            return { data: 'test-certificate' };
        },
        post: async (url, { message }) => {
            calls.push(url);
            job = JSON.parse(message);
            return { data: { signature: 'test-signature' } };
        },
    });
    assert.deepEqual(calls, ['/certificates-qztray/digital', 'connect', '/certificates-qztray/sign', 'find']);
    assert.equal(allowed(job), true);
    assert.deepEqual(Array.from(names), ['Office']);
});

async function ticketJob(printer) {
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
            print: async (config, data, signature, timestamp) => {
                assert.equal(signature, 'test');
                assert.equal(timestamp, job.timestamp);
                assert.equal(JSON.stringify(data), JSON.stringify(job.params.data));
            },
        },
    };
    loadQzPrinting(context);
    await context.printQzTicket({
        get: async url => {
            assert.equal(url, 'https://example.test/print/document/123/ticket_58');
            return { data: { type: 'application/pdf' } };
        },
        post: async (url, { message }) => {
            assert.equal(url, '/certificates-qztray/sign');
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

test('Benahia POS accepts luma 160 only on the fixed Roccia58 PDF profile', async () => {
    const job = await ticketJob('Roccia58');
    const [pdf, feed] = job.params.data;
    const raster = pdf.options;
    const sharp = { ...raster, quantization: 'luma', threshold: 160 };
    for (const options of [
        { ...raster, quantization: 'luma' }, { ...raster, threshold: 160 },
        { ...sharp, threshold: '160' }, { ...sharp, threshold: 161 },
        { ...sharp, quantization: 'alpha' }, { ...sharp, pageWidth: 320 },
        { ...sharp, extra: true },
    ]) {
        pdf.options = options;
        assert.equal(allowed(job), false, JSON.stringify(options));
    }
    pdf.options = sharp;
    assert.equal(allowed(job), true);
    job.params.printer.name = 'Office';
    assert.equal(allowed(job), false);
    job.params.printer.name = 'Roccia58';
    feed.data = 'AAAA';
    assert.equal(allowed(job), false);
    job.params.data.pop();
    assert.equal(allowed(job), false);
});

test('other printers retain the existing PDF path', async () => {
    const job = await ticketJob('Office');
    assert.equal(job.params.printer.name, 'Office');
    assert.equal(job.params.data.length, 1);
    assert.equal(job.params.data[0].type, 'pixel');
    assert.equal(allowed(job), true);
});
