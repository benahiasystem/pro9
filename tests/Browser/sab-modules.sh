#!/usr/bin/env bash
# Run from Pro9 on Linux. No host ports, existing .env or persistent database.
set -euo pipefail
test -f docker-compose.postgresql.test.yml
export SAB_TEST_WEB_BUILD
SAB_TEST_WEB_BUILD=$(realpath "${SAB_TEST_WEB_BUILD:-public/build}")
test -s "$SAB_TEST_WEB_BUILD/manifest.json"
if [[ ${1:-} != --pwa && ${1:-} != --pwa-http && ${1:-} != --pwa-pages ]]; then
    test -s "$SAB_TEST_WEB_BUILD/vendor/element-ui/index.js"
fi
export SAB_POSTGRES_RUN_ID="sab-pgtest-$(openssl rand -hex 6)"
export SAB_POSTGRES_PASSWORD="$(openssl rand -hex 24)"
export SAB_QA_CONTAINER="$SAB_POSTGRES_RUN_ID-browser"
lab=$(mktemp -d /tmp/sab-modules-XXXXXXXX)
export SAB_POSTGRES_DATA="$lab/data" SAB_TEST_STORAGE="$lab/storage"
export SAB_TEST_BOOTSTRAP_CACHE="$lab/bootstrap" SAB_POSTGRES_AV_DEFINITIONS="$lab/scanner"
mkdir -p "$lab"/{data,storage/framework/{cache/data,views,sessions},storage/{logs,app},bootstrap,scanner}
touch "$lab/empty"
cat >"$lab/override.yml" <<YAML
services:
  php:
    volumes:
      - ./:/var/www/sab:ro
      - $lab/empty:/var/www/sab/.env:ro
      - ${SAB_TEST_WEB_BUILD}:/var/www/sab/public/build:ro
YAML
compose_test() {
    docker compose --env-file /dev/null -p "$SAB_POSTGRES_RUN_ID" -f docker-compose.postgresql.test.yml -f "$lab/override.yml" "$@"
}
cleanup_lab() {
    if [[ ${fixture:-} =~ ^/tmp/sab-browser-[a-f0-9]{12}$ ]]; then
        docker exec "$SAB_QA_CONTAINER" rm -f "$fixture/alive" || true
        timeout 30 docker wait "$SAB_QA_CONTAINER" >/dev/null || true
    fi
    if docker inspect "$SAB_QA_CONTAINER" >/dev/null 2>&1; then docker logs "$SAB_QA_CONTAINER" >&2; fi
    docker rm -f "$SAB_QA_CONTAINER" >/dev/null 2>&1 || true
    compose_test down --volumes --timeout 10 >&2
    docker run --rm --network none --entrypoint sh -v "$lab:/lab:rw" sab-postgres-php-test:17.11 -c 'find /lab -mindepth 1 -delete'
    rmdir "$lab"
}
trap cleanup_lab EXIT
compose_test up -d --wait postgres >&2
if [[ ${1:-} == --regression ]]; then
    compose_test run --rm --no-deps php php -d memory_limit=768M vendor/bin/phpunit --do-not-cache-result --filter 'test_administration_does_not_implicitly_authorize_posting|test_live_permissions_are_scoped_to_the_active_company|test_company_scope_prevents_reading_another_book|test_composite_foreign_key_prevents_cross_company_account' modules/Accounting/Tests/CoreIntegrationTest.php
    compose_test run --rm --no-deps php php -d memory_limit=768M vendor/bin/phpunit --do-not-cache-result --filter 'ExactProductPricesTest|TenantUserProviderTest|TenantRouteRegistrationContractTest|TenantConnectionBootstrapContractTest|RequireTenantAccessTest|MarketplacePostgresTest|WhatsAppDraftPricingTest|WhatsAppInvoiceSummaryPostgresTest|MultiUserAccessSecurityTest|CompanyMtcRemovalTest|HotelCheckoutPostgresTest|HotelOperationKeysPostgresTest|DeliveryOrderNamingContractTest|test_extra_services_reads_its_public_configuration_from_postgresql'
    compose_test run --rm --no-deps -e SAB_BROWSER_FIXTURE=1 -e SAB_PWA_HTTP_CHECKS=1 -e SAB_BROWSER_REPORTS=1 -e SAB_BROWSER_STOREFRONT_PRICES=1 -e SAB_BROWSER_LIST_TOTALS=1 php php -d memory_limit=768M vendor/bin/phpunit --do-not-cache-result tests/Unit/BrowserFreeFormFixtureTest.php
    compose_test run --rm --no-deps -e APP_URL_BASE=localhost -e PREFIX_URL=qa-central -e ENABLE_MARKETPLACE=1 -e SAB_MODULE_HTTP_CHECKS=1 php php -d memory_limit=768M vendor/bin/phpunit --do-not-cache-result --filter test_sab_module_central_pages_on_temporary_installation tests/Unit/PostgresImplementationTest.php
    exit
fi
if [[ ${1:-} == --pwa-http ]]; then
    compose_test run --rm --no-deps -e SAB_BROWSER_FIXTURE=1 -e SAB_PWA_HTTP_CHECKS=1 -e SAB_BROWSER_REPORTS=1 -e SAB_BROWSER_STOREFRONT_PRICES=1 -e SAB_BROWSER_LIST_TOTALS=1 php \
        php -d memory_limit=768M vendor/bin/phpunit --do-not-cache-result tests/Unit/BrowserFreeFormFixtureTest.php
    exit
fi
if [[ ${1:-} == --http ]]; then
    compose_test run --rm --no-deps -e SAB_BROWSER_FIXTURE=1 -e SAB_MODULE_HTTP_CHECKS=1 php \
        php -d memory_limit=768M vendor/bin/phpunit --do-not-cache-result tests/Unit/BrowserFreeFormFixtureTest.php
    exit
fi
mode=(-e SAB_BROWSER_LOAN="${SAB_BROWSER_LOAN:-0}" -e SAB_MACHINE_TEST="${SAB_MACHINE_TEST:-0}" -e SAB_MODULE_HTTP_CHECKS=1 -e SAB_MODULE_BROWSER=1)
if [[ ${1:-} == --pwa || ${1:-} == --pwa-pages ]]; then
    mode=(-e SAB_MACHINE_TEST="${SAB_MACHINE_TEST:-0}" -e SAB_MODULE_HTTP_CHECKS=1 -e SAB_MODULE_BROWSER=1 -e SAB_PWA_BROWSER=1 -e SAB_BROWSER_CONSIGNED="${SAB_BROWSER_CONSIGNED:-0}" -e SAB_BROWSER_SUMMARY="${SAB_BROWSER_SUMMARY:-0}")
fi
compose_test run -d --no-deps --name "$SAB_QA_CONTAINER" -e CENTRIFUGO_TOKEN_HMAC_SECRET_KEY="$(openssl rand -hex 32)" -e SAB_BROWSER_FIXTURE=1 \
    "${mode[@]}" php php -d memory_limit=768M \
    vendor/bin/phpunit --do-not-cache-result tests/Unit/BrowserFreeFormFixtureTest.php >&2
for attempt in {1..300}; do
    fixture=$(docker logs "$SAB_QA_CONTAINER" | awk '/^BROWSER_FIXTURE /{print $3}')
    [[ $fixture =~ ^/tmp/sab-browser-[a-f0-9]{12}$ ]] && break
    [[ $(docker inspect -f '{{.State.Running}}' "$SAB_QA_CONTAINER") == true ]] || exit 1
    sleep 2
done
[[ $fixture =~ ^/tmp/sab-browser-[a-f0-9]{12}$ ]]
docker exec -d -e SAB_EXACT_HTTP_FIXTURE="$fixture/fixture.json" -e PHP_CLI_SERVER_WORKERS=3 \
    -e APP_URL_BASE=localhost -e PREFIX_URL=qa-central "$SAB_QA_CONTAINER" \
    php -d opcache.enable_cli=1 -S 0.0.0.0:8997 -t public tests/Support/exact_http_router.php
if [[ ${1:-} == --pwa-pages ]]; then
    shift
    python3 tests/Browser/sab-pwa-pages.py "$@"
    exit
fi
if [[ ${1:-} == --pwa ]]; then
    node tests/Browser/sab-pwa.cjs
    exit
fi
node tests/Browser/sab-modules.cjs "${1:-.}" "${2:-2}"
