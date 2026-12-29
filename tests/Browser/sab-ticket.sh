#!/usr/bin/env bash
# Ubuntu. No jobs are submitted to CUPS, including when a printer is connected.
set -euo pipefail
test -f public/sab-pwa/sw.js
test -f vendor/autoload.php
node -e "require.resolve('playwright-core')"
lab=$(mktemp -d /tmp/sab-ticket-XXXXXXXX)
echo "Laboratorio $lab"
mkdir -p "$lab"/{storage/framework/{cache/data,sessions,views},storage/logs,bootstrap,export}
touch "$lab/empty"
docker run --rm --network none --user "$(id -u):$(id -g)" \
    -v "$PWD:/var/www/sab:ro" -w /var/www/sab \
    -v "$lab/empty:/var/www/sab/.env:ro" -v "$lab/storage:/var/www/sab/storage" \
    -v "$lab/bootstrap:/var/www/sab/bootstrap/cache" -v "$lab/export:/out" \
    -e APP_ENV=testing -e APP_KEY="base64:$(openssl rand -base64 32)" \
    -e SAB_EXACT_PDF_OUTPUT_DIR=/out -e SAB_PDF_FIXTURE_PATH=/out/invoice.pdf \
    sab-postgres-php-test:17.11 php -d memory_limit=768M vendor/bin/phpunit --do-not-cache-result \
    --filter 'ExactReportTicketRenderingTest|CurrentPdfRenderingTest|ExactJsonBoundaryTest|MpdfTemporaryDirectoryTest'
node --test tests/js/{qz-ticket-printing.test.cjs,sab-pwa.test.mjs}
node tests/Browser/sab-ticket.cjs "$lab/export"
php tests/Browser/sab-ticket.php > "$lab/prueba.pdf"
if [[ ${1:-} == --roccia ]]; then
    curl --noproxy '*' -fsS http://localhost:631/printers/Roccia58-PDF.ppd -o "$lab/roccia.ppd"
    cupsfilter -p "$lab/roccia.ppd" -e -m printer/Roccia58-PDF \
        -o PageSize=X48MMY65MM -o orientation-requested=3 -o print-scaling=fit \
        -o CutMedia=None -o CashDrawer1Setting=None -o CashDrawer2Setting=None \
        "$lab/prueba.pdf" > "$lab/roccia.bin"
    test -s "$lab/roccia.bin"
fi
echo "PDF y resultados temporales en $lab"
