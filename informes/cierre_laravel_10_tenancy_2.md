# Cierre de Laravel 10 y Tenancy 2 en SAB

Rama `codex/cierre-laravel10-tenancy2` en worktree aislado.

| Revisión | SHA Git | SHA-256 de fuentes del arnés |
| --- | --- | --- |
| Línea base | `96fe0310ec4c202e4ec8246491823d81a4620f3b` | `d54abc8cce6879dbca61209cb204aefad1c9b9aa1a7efd8a6a8198ebb76548aa` |
| Código verificado | `62a7817e090baca6a0a4a01ce33b3a2bfa6cfa47` | `f4dbce76550ef67ac2e44db9d8aaf557ee90e16545f4a00da14dbf4402608cde` |

## Verificación dirigida

- Instalación central y reanudación con un administrador y el plan `Ilimitado`. Login central HTTP 200 con vistas compiladas y Redis PONG. Sondeo `php tests/Infrastructure/postgres_compose_probe.php`. [sab-infra-710a487d56da.json](evidencias/postgresql_17_implementacion/resultados/sab-infra-710a487d56da.json)
- Alta desde panel y API, compensación, aislamiento y cambio de contexto del worker. La prueba integral verificó la reversión ante un fallo de activación. `php scripts/test_postgresql.php --skip-build --suite=install` pasó 19 pruebas y 2.346 aserciones. [sab-pgtest-591cec163636.xml](evidencias/postgresql_17_implementacion/resultados/sab-pgtest-591cec163636.xml)
- Recuperación desde un clúster temporal a otro. Se cotejaron 48 tablas centrales y 350 por empresa, adjuntos, permisos y secuencias. Los dos logins tenant con vistas compiladas y las solicitudes API con el token propio dieron 200. Los tokens cruzados dieron 401. Sondeo `php tests/Infrastructure/postgres_compose_probe.php --recovery`. [sab-infra-fed1d9ca101e.json](evidencias/postgresql_17_implementacion/resultados/sab-infra-fed1d9ca101e.json)
- Artisan arrancó con la instalación aislada `composer install --no-dev`. Pasaron `package:discover` y `view:cache`, que compiló 939 plantillas.

La línea base reprodujo el error de instalación por esperar dos planes, el error de recuperación por fijar `plan_id=1` y el fallo de `view:cache` al recorrer una ruta opcional inexistente. Los primeros sondeos también revelaron que el montaje de `.env` fallaba en un worktree limpio. El ensayo posterior de recuperación detectó que Artisan necesitaba ser propietario de la raíz de los archivos compartidos para aplicar sus permisos.

## Batería PostgreSQL sin Contabilidad

Se usaron los assets versionados y los tres archivos de `tests/Fixtures/PostgreSQL` del commit de partida en ambas corridas. Ese commit ya incluía los tres insumos. El blob de rendimiento coincide con `5520f5e8a` y los contratos vigentes de esquema y casts difieren de los históricos.

Comando para la aceptación manual:

```bash
php scripts/test_postgresql.php --skip-build --without-accounting
```

Para el diagnóstico se quitó del entorno de Codex la variable `GIT_CONFIG_COUNT` con `env -u GIT_CONFIG_COUNT`. La línea base heredó esa variable. Sus verificaciones de navegador y diff fueron bloqueadas por el error `missing config value GIT_CONFIG_VALUE_0`. Se repitió la comprobación de facturación sobre el SHA inicial en un worktree temporal. Reprodujo el mismo `TypeError: this.isPaymentCurrencyBlocked is not a function` y confirmó el hash de fuentes de la línea base. [Reproducción de facturación en el SHA inicial](evidencias/postgresql_17_implementacion/resultados/sab-pgtest-a8b1e69ed2e2-facturacion-navegador-repro.json).

| Corrida | Pruebas PHP | Aserciones | Errores | Fallos | Salida |
| --- | ---: | ---: | ---: | ---: | ---: |
| Línea base | 2755 | 77117 | 51 | 19 | 1 |
| Diagnóstico | 2755 | 77128 | 51 | 18 | 1 |

Contabilidad excluyó 153 casos PHP en la línea base y 153 en diagnóstico. El JSON lista los identificadores. Se ejecutaron las fases de rendimiento HTTP, reportes y POS con el perfil que incluye los casos de documentos USD. El arnés aplica sus exclusiones fijas `browser-fixture` y `accounting-attachments`.

- Línea base: [sab-pgtest-a8b1e69ed2e2.json](evidencias/postgresql_17_implementacion/resultados/sab-pgtest-a8b1e69ed2e2.json), [sab-pgtest-a8b1e69ed2e2.xml](evidencias/postgresql_17_implementacion/resultados/sab-pgtest-a8b1e69ed2e2.xml), [sab-pgtest-a8b1e69ed2e2-fuentes.json](evidencias/postgresql_17_implementacion/resultados/sab-pgtest-a8b1e69ed2e2-fuentes.json).
- Diagnóstico: [sab-pgtest-cf7ed2d80bfd.json](evidencias/postgresql_17_implementacion/resultados/sab-pgtest-cf7ed2d80bfd.json), [sab-pgtest-cf7ed2d80bfd.xml](evidencias/postgresql_17_implementacion/resultados/sab-pgtest-cf7ed2d80bfd.xml), [sab-pgtest-cf7ed2d80bfd-fuentes.json](evidencias/postgresql_17_implementacion/resultados/sab-pgtest-cf7ed2d80bfd-fuentes.json).

## Hallazgos para seguimiento

Los 69 resultados de PHP con error o fallo coinciden por caso con la línea base. El POS superó el presupuesto en la línea base y pasó en el diagnóstico. En JavaScript se ejecutaron 1.395 pruebas y se repitieron los mismos nueve fallos. Todas las fases del diagnóstico se ejecutaron.

Para reproducir un caso PHPUnit, ejecutar `php scripts/test_postgresql.php --skip-build -- --filter "Clase::método"` con la clase y el método de la fila. El nombre de cada conjunto de datos permite localizar el resultado específico en el JUnit del diagnóstico. Para rendimiento, ejecutar `php scripts/test_postgresql.php --skip-build --suite=performance` y consultar también los JSON `rendimiento-*` de la corrida.

| Caso PHPUnit | Resultado y mensaje | Mismo caso en línea base |
| --- | --- | --- |
| `Tests\Unit\PostgresPerformanceTest::test_http_and_sales_report_p95_matches_the_postgresql_tenancy2_reference` | failure. El p95 supera el presupuesto de rendimiento. El JUnit contiene las mediciones por carga. | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_postgresql_schema_preserves_all_columns_nullability_defaults_and_identity_contracts` | failure. companies (tests/Unit/FiscalEmissionSchemaTest.php:268) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_igtf_settings_and_invoice_preserve_eight_decimal_rate` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Support/SpePersistenceCases.php:42) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_automatic_intermediation_matches_evaluation_quote_preview_and_initial_persistence` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Support/SpePersistenceCases.php:101) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_invoice_total_tendered_includes_igtf_and_preserves_the_actual_eight_twenty_change` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Support/SpePersistenceCases.php:387) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_inclusive_forty_dollars_preserve_exact_tax_and_cash_in_a_mixed_invoice` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Support/SpePersistenceCases.php:437) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_payment_quote_matches_persisted_invoice_and_rejects_stale_tax` | failure. Failed asserting that an array has the key 'quoted_tax_amount'. (tests/Support/SpePersistenceCases.php:515) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_retired_igtf_exception_is_rejected_across_entrypoints_without_partial_writes` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Support/IgtfRetirementPersistenceCases.php:20) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_iva_fiscal_ves_is_independent_from_usd_settlement_rate` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Support/IvaRetentionPersistenceCases.php:478) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_islr_different_rates_declared_authority_and_net_capability` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Support/IslrRetentionPersistenceCases.php:345) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_local_calculation_detects_new_igtf_configuration_from_another_connection` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Support/PaymentClassificationPersistenceCases.php:143) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_automatic_subscription_invoice_has_no_unverified_cash_receipt with data set "digital"` | failure. Failed asserting that two strings are identical. (tests/Support/PaymentClassificationPersistenceCases.php:1740) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_automatic_subscription_invoice_has_no_unverified_cash_receipt with data set "forma libre"` | failure. Failed asserting that two strings are identical. (tests/Support/PaymentClassificationPersistenceCases.php:1740) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_hotel_guest_report_scopes_users_and_preserves_original_document_amounts` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Support/PaymentClassificationPersistenceCases.php:4182) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_tip_report_preserves_exact_amount_and_filters_document_branch` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Support/PaymentClassificationPersistenceCases.php:4411) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_sales_reports_explain_rounding_without_mutating_document_snapshots` | error. Attempt to read property "textContent" on null (tests/Support/PaymentClassificationPersistenceCases.php:4661) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_pos_cash_documents_report_uses_cash_links_filters_and_exact_exports` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Support/PaymentClassificationPersistenceCases.php:4768) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_document_list_totals_use_supported_types_exact_fractions_and_separate_currencies` | error. Illuminate\Database\QueryException: SQLSTATE[23514]: Check violation: 7 ERROR:  new row for relation "documents" violates check constraint "documents_currency_ves_check" (tests/Support/PaymentClassificationPersistenceCases.php:4867) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_document_sales_kpis_preserve_fractions_large_values_and_snapshot` | error. Illuminate\Database\QueryException: SQLSTATE[23514]: Check violation: 7 ERROR:  new row for relation "documents" violates check constraint "documents_currency_ves_check" (tests/Support/PaymentClassificationPersistenceCases.php:4970) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_dashboard_sales_kpi_uses_exact_snapshot_and_exchange_rate` | error. Illuminate\Database\QueryException: SQLSTATE[23514]: Check violation: 7 ERROR:  new row for relation "documents" violates check constraint "documents_currency_ves_check" (tests/Support/PaymentClassificationPersistenceCases.php:5059) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_customer_report_keeps_notes_currencies_and_filters_in_list_and_excel` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Support/PaymentClassificationPersistenceCases.php:5153) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_sale_note_report_projects_fractional_amounts_in_pages_pdf_and_excel` | error. Illuminate\Database\QueryException: SQLSTATE[23514]: Check violation: 7 ERROR:  new row for relation "sale_notes" violates check constraint "sale_notes_currency_ves_check" (tests/Support/PaymentClassificationPersistenceCases.php:5260) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_quotation_report_uses_exact_snapshot_and_zeroes_voids_in_all_outputs` | error. Illuminate\Database\QueryException: SQLSTATE[23514]: Check violation: 7 ERROR:  new row for relation "quotations" violates check constraint "quotations_currency_ves_check" (tests/Support/PaymentClassificationPersistenceCases.php:5320) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_order_consolidated_allocates_header_and_keeps_exact_usd_prices` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Support/PaymentClassificationPersistenceCases.php:7198) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_user_commission_uses_exact_profit_and_marks_cost_as_estimated` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Support/PaymentClassificationPersistenceCases.php:7388) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_detailed_profit_preserves_currency_exact_costs_and_exports` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Support/PaymentClassificationPersistenceCases.php:9715) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_sales_commission_separates_currencies_exactly_and_never_invents_fixed_currency` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Support/PaymentClassificationPersistenceCases.php:9802) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_pending_commission_keeps_currency_period_reversals_and_unknown_fixed_amount` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Support/PaymentClassificationPersistenceCases.php:9943) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_usd_invoice_installments_discount_ves_bank_receipt` | failure. Failed asserting that an array has the key 'payment_destination_id'. (tests/Support/PaymentClassificationPersistenceCases.php:11409) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_saved_credit_installments_preserve_cross_currency_receipt_through_conversion_and_pdf` | failure. invoice (tests/Support/PaymentClassificationPersistenceCases.php:11886) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_credit_invoice_from_sale_note_reuses_cross_currency_receipt_and_keeps_balance` | failure. Failed asserting that '<html>\n (tests/Support/PaymentClassificationPersistenceCases.php:12193) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_sale_note_mixed_currency_change_and_unrepresentable_change` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Support/PaymentClassificationPersistenceCases.php:12731) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_invoice_dollar_change_can_leave_cash_and_a_bolivar_bank_account` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Support/PaymentClassificationPersistenceCases.php:12907) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_invoice_mobile_payment_change_is_an_outflow_of_its_bank_account` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Support/PaymentClassificationPersistenceCases.php:12946) | Sí |
| `Tests\Unit\FiscalEmissionSchemaTest::test_invoice_default_cash_change_leaves_the_open_general_cash_register` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Support/PaymentClassificationPersistenceCases.php:12981) | Sí |
| `Tests\Unit\ClassifiedCreditPostgresTest::test_cash_credit_accumulator_keeps_original_fractions_before_display_rounding` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Unit/ClassifiedCreditPostgresTest.php:38) | Sí |
| `Tests\Unit\DashboardKpiPostgresTest::test_daily_points_preserve_the_original_fraction_and_a_separate_raw_total` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Unit/DashboardKpiPostgresTest.php:46) | Sí |
| `Tests\Unit\DashboardKpiPostgresTest::test_growth_totals_sum_fractions_before_the_monthly_projection` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Unit/DashboardKpiPostgresTest.php:46) | Sí |
| `Tests\Unit\DashboardPaymentMethodsPostgresTest::test_payment_categories_sum_original_fractions_before_the_total_is_rounded` | error. Illuminate\Database\QueryException: SQLSTATE[23514]: Check violation: 7 ERROR:  new row for relation "documents" violates check constraint "documents_currency_ves_check" (tests/Unit/DashboardPaymentMethodsPostgresTest.php:41) | Sí |
| `Tests\Unit\DashboardPaymentMethodsPostgresTest::test_notes_share_the_applied_amount_basis_and_exclude_changed_or_voided_parents` | error. Illuminate\Database\QueryException: SQLSTATE[23514]: Check violation: 7 ERROR:  new row for relation "sale_notes" violates check constraint "sale_notes_currency_ves_check" (tests/Unit/DashboardPaymentMethodsPostgresTest.php:147) | Sí |
| `Tests\Unit\DashboardRankingsPostgresTest::test_customer_ranking_converts_credit_notes_at_their_historical_rate` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Unit/DashboardRankingsPostgresTest.php:61) | Sí |
| `Tests\Unit\DashboardRankingsPostgresTest::test_small_periodic_sales_remain_positive_in_both_rankings` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Unit/DashboardRankingsPostgresTest.php:61) | Sí |
| `Tests\Unit\DashboardSalesPostgresTest::test_range_converts_the_original_fraction_before_the_final_rounding` | error. Illuminate\Database\QueryException: SQLSTATE[23514]: Check violation: 7 ERROR:  new row for relation "documents" violates check constraint "documents_currency_ves_check" (tests/Unit/DashboardSalesPostgresTest.php:42) | Sí |
| `Tests\Unit\DashboardSalesPostgresTest::test_sale_note_globals_use_the_original_fraction_and_historical_rate` | error. Illuminate\Database\QueryException: SQLSTATE[23514]: Check violation: 7 ERROR:  new row for relation "sale_notes" violates check constraint "sale_notes_currency_ves_check" (tests/Unit/DashboardSalesPostgresTest.php:42) | Sí |
| `Tests\Unit\DashboardSalesPostgresTest::test_net_sales_add_debits_subtract_credits_and_preserve_the_document_type_scope` | error. Illuminate\Database\QueryException: SQLSTATE[23514]: Check violation: 7 ERROR:  new row for relation "documents" violates check constraint "documents_currency_ves_check" (tests/Unit/DashboardSalesPostgresTest.php:42) | Sí |
| `Tests\Unit\DashboardSalesPostgresTest::test_invalid_usd_rate_rolls_back_the_read_without_reusing_a_failed_snapshot` | error. Illuminate\Database\QueryException: SQLSTATE[23514]: Check violation: 7 ERROR:  new row for relation "documents" violates check constraint "documents_currency_ves_check" (tests/Unit/DashboardSalesPostgresTest.php:42) | Sí |
| `Tests\Unit\DashboardSalesPostgresTest::test_materialized_chart_and_range_keep_fractions_across_multiple_batches` | error. Illuminate\Database\QueryException: SQLSTATE[23514]: Check violation: 7 ERROR:  new row for relation "documents" violates check constraint "documents_currency_ves_check" (tests/Unit/DashboardSalesPostgresTest.php:42) | Sí |
| `Tests\Unit\DashboardSalesPostgresTest::test_historical_rate_fraction_cannot_be_silently_rounded_to_eight_places` | error. Illuminate\Database\QueryException: SQLSTATE[23514]: Check violation: 7 ERROR:  new row for relation "documents" violates check constraint "documents_currency_ves_check" (tests/Unit/DashboardSalesPostgresTest.php:42) | Sí |
| `Tests\Unit\DashboardSeriesPostgresTest::test_weekday_chart_converts_the_original_usd_fraction_without_rounding_it_to_zero` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Unit/DashboardSeriesPostgresTest.php:48) | Sí |
| `Tests\Unit\DashboardSeriesPostgresTest::test_cash_flow_keeps_raw_period_totals_separate_from_rounded_daily_points` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Unit/DashboardSeriesPostgresTest.php:48) | Sí |
| `Tests\Unit\DashboardUtilityPostgresTest::test_utility_uses_the_original_usd_line_fraction_before_final_presentation` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Unit/DashboardUtilityPostgresTest.php:42) | Sí |
| `Tests\Unit\DashboardUtilityPostgresTest::test_utility_converts_current_catalog_cost_and_adds_expenses_before_rounding` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Unit/DashboardUtilityPostgresTest.php:42) | Sí |
| `Tests\Unit\DashboardUtilityPostgresTest::test_global_kpis_keep_the_original_sales_average_utility_and_settled_receivable` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Unit/DashboardUtilityPostgresTest.php:42) | Sí |
| `Tests\Unit\DashboardUtilityPostgresTest::test_month_goal_uses_the_unrounded_goal_sales_and_daily_forecast` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Unit/DashboardUtilityPostgresTest.php:42) | Sí |
| `Tests\Unit\DashboardUtilityPostgresTest::test_six_month_global_trend_keeps_empty_months_and_original_last_month_fraction` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Unit/DashboardUtilityPostgresTest.php:42) | Sí |
| `Tests\Unit\DashboardUtilityPostgresTest::test_zero_disabled_goal_keeps_its_sales_and_forecast_without_dividing_by_zero` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Unit/DashboardUtilityPostgresTest.php:42) | Sí |
| `Tests\Unit\ExactPostgresContinuationTest::test_tender_credit_check_and_reversal_use_the_same_postgresql_fractions` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Unit/ExactPostgresContinuationTest.php:71) | Sí |
| `Tests\Unit\ExactRateCastTest::test_stored_rate_cast_preserves_eight_decimal_digits_without_a_connection with data set "App\Models\Tenant\SaleNote::exchange_rate_sale"` | failure. Failed asserting that two strings are identical. (tests/Unit/ExactRateCastTest.php:31) | Sí |
| `Tests\Unit\ExactRateCastTest::test_stored_rate_cast_preserves_eight_decimal_digits_without_a_connection with data set "Modules\FullSuscription\Models\Tenant\SuscriptionPlan::exchange_rate_sale"` | failure. Failed asserting that two strings are identical. (tests/Unit/ExactRateCastTest.php:31) | Sí |
| `Tests\Unit\ExactRateCastTest::test_stored_rate_cast_preserves_eight_decimal_digits_without_a_connection with data set "Modules\FullSuscription\Models\Tenant\UserRelSuscriptionPlan::exchange_rate_sale"` | failure. Failed asserting that two strings are identical. (tests/Unit/ExactRateCastTest.php:31) | Sí |
| `Tests\Unit\ExactRateCastTest::test_stored_rate_cast_preserves_eight_decimal_digits_without_a_connection with data set "Modules\Order\Models\OrderNote::exchange_rate_sale"` | failure. Failed asserting that two strings are identical. (tests/Unit/ExactRateCastTest.php:31) | Sí |
| `Tests\Unit\ExactRateCastTest::test_stored_rate_cast_preserves_eight_decimal_digits_without_a_connection with data set "Modules\Suscription\Models\Tenant\SuscriptionPlan::exchange_rate_sale"` | failure. Failed asserting that two strings are identical. (tests/Unit/ExactRateCastTest.php:31) | Sí |
| `Tests\Unit\ExactRateCastTest::test_stored_rate_cast_preserves_eight_decimal_digits_without_a_connection with data set "Modules\Suscription\Models\Tenant\UserRelSuscriptionPlan::exchange_rate_sale"` | failure. Failed asserting that two strings are identical. (tests/Unit/ExactRateCastTest.php:31) | Sí |
| `Tests\Unit\InvoiceOtherTaxesPostgresTest::test_invoice_edit_preserves_omitted_other_tax_details_and_revalues_them_at_the_new_rate` | error. Illuminate\Validation\ValidationException: La moneda del documento debe ser bolívares (VES). (tests/Unit/InvoiceOtherTaxesPostgresTest.php:97) | Sí |
| `Tests\Unit\PrepaymentConsumersPostgresTest::test_invoice_rejects_a_local_advance_for_another_customer_or_currency with data set #1` | failure. Failed asserting that an array has the key 'prepayments'. (tests/Unit/PrepaymentConsumersPostgresTest.php:82) | Sí |
| `Tests\Unit\PrepaymentSelectionPostgresTest::test_invoice_selector_filters_by_buyer_currency_branch_and_environment` | error. Illuminate\Database\QueryException: SQLSTATE[23514]: Check violation: 7 ERROR:  new row for relation "documents" violates check constraint "documents_currency_ves_check" (tests/Unit/PrepaymentSelectionPostgresTest.php:158) | Sí |
| `Tests\Unit\VenezuelaCurrencyTest::pos_defaults_to_ves_and_alternates_only_with_usd` | failure. index.vue (tests/Unit/VenezuelaCurrencyTest.php:79) | Sí |
| `Tests\Unit\VenezuelaSourceContractTest::new_record_forms_default_to_venezuela_and_ves` | failure. /var/www/sab/resources/js/views/tenant/pos/index.vue (tests/Unit/VenezuelaSourceContractTest.php:57) | Sí |
| `Tests\Unit\VenezuelaSourceContractTest::pos_keeps_payment_visible_and_document_selection_safe` | failure. Failed asserting that '<template>\n (tests/Unit/VenezuelaSourceContractTest.php:156) | Sí |

Para reproducir un caso JavaScript, usar `node --test --test-name-pattern "<título>" tests/<archivo>` con el título y la ubicación mostrados. El TAP conserva el mensaje y la traza completos.

| Caso JavaScript | Ubicación y mensaje | En línea base |
| --- | --- | --- |
| POS multiple payments accept only classified receipt methods and retain all entered payments | `tests/js/default-receipt-methods.test.cjs:252:1`. this.isCurrentPaymentDraft is not a function | Sí |
| a new VES payment link requires a positive decimal in the supported range | `tests/js/invoice-payment-link-total.test.cjs:33:1`. paymentMethods.validateDataPayment is not a function | Sí |
| reopening POS payments restores entered receipts instead of suggesting the gross total | `tests/js/iva-retention-ui.test.cjs:12:1`. testCodeFailure | Sí |
| order conversion submits a normalized copy without losing credit installments or mutating the draft | `tests/js/order-invoice-receipts.test.cjs:43:1`. confirmInvoiceSourcePrice is not defined | Sí |
| order conversion submits the currency and blocks unverified historical receipt IDs | `tests/js/order-invoice-receipts.test.cjs:170:1`. confirmInvoiceSourcePrice is not defined | Sí |
| fast_payment_garage validates manual invoice receipts before projecting the amount | `tests/js/pos-manual-receipt-precision.test.cjs:10:5`. El importe fue `0.01` y la prueba esperaba `0.005`. | Sí |
| technical service conversion submits an existing receipt without changing its data | `tests/js/technical-service-invoice-receipts.test.cjs:95:1`. confirmInvoiceSourcePrice is not defined | Sí |
| technical service sends credit installments and keeps them in the draft when switching to cash | `tests/js/technical-service-invoice-receipts.test.cjs:111:1`. confirmInvoiceSourcePrice is not defined | Sí |
| technical service without prior receipts submits the received currency and source rate | `tests/js/technical-service-invoice-receipts.test.cjs:122:1`. confirmInvoiceSourcePrice is not defined | Sí |

| Verificación | Línea base | Diagnóstico | Reproducción o evidencia |
| --- | ---: | ---: | --- |
| sql | 0 | 0 | `php scripts/audit_postgresql.php` |
| sintaxis | 0 | 0 | `php scripts/lint_postgresql.php (en el contenedor PHP de pruebas)` |
| javascript | 1 | 1 | `node --test tests/js/*.test.cjs`. 1.386 pasaron y 9 fallaron en ambas corridas. [sab-pgtest-cf7ed2d80bfd-javascript.log](evidencias/postgresql_17_implementacion/resultados/sab-pgtest-cf7ed2d80bfd-javascript.log) |
| navegador | 1 | 0 | `python3 scripts/verify_storefront_bundle.py --output <nuevo.json>` |
| dashboard-navegador | 1 | 0 | `python3 scripts/verify_dashboard_bundle.py --fixture <fixture-dashboard.json> --output <nuevo.json>` |
| facturacion-navegador | 1 | 1 | `python3 scripts/verify_invoice_decimal_bundle.py --output <nuevo.json>`. TypeError: this.isPaymentCurrencyBlocked is not a function [sab-pgtest-cf7ed2d80bfd-facturacion-navegador.log](evidencias/postgresql_17_implementacion/resultados/sab-pgtest-cf7ed2d80bfd-facturacion-navegador.log) |
| exactitud-facturacion-php | 1 | 1 | `php scripts/audit_exact_calculations.php --check --scope=billing`. 5.446 candidatos pendientes y 5.192 errores de registro en facturación. El alcance y el listado de errores coinciden con la línea base. [sab-pgtest-cf7ed2d80bfd-exactitud-facturacion-php.log](evidencias/postgresql_17_implementacion/resultados/sab-pgtest-cf7ed2d80bfd-exactitud-facturacion-php.log) |
| exactitud-facturacion-javascript | 1 | 1 | `node scripts/audit_exact_calculations.cjs --check --scope=billing`. 3.828 candidatos pendientes y 3.692 errores de registro en facturación. El JSON es idéntico al de la línea base. [sab-pgtest-cf7ed2d80bfd-exactitud-facturacion-javascript.log](evidencias/postgresql_17_implementacion/resultados/sab-pgtest-cf7ed2d80bfd-exactitud-facturacion-javascript.log) |
| diff | 128 | 0 | `git diff --check` |
| diff-index | 128 | 0 | `git diff --cached --check` |

Los hallazgos de la batería se dejan para una tarea aparte. La aceptación definitiva queda pendiente de la corrida manual.

El arnés confirmó la limpieza de la línea base y del diagnóstico. Los sondeos dirigidos también confirmaron la limpieza. Se comprobó que los contenedores, las redes y los volúmenes de estas corridas se retiraron.

### Decisión sobre el rendimiento del reporte de ventas

El usuario aceptó el p95 observado de 794,44 ms para el reporte de ventas de una empresa con 10.000 documentos en la corrida dirigida `sab-pgtest-a762fb4a19af`. El umbral automático de referencia sigue en 663,91 ms. El comparador registró el caso fuera de presupuesto y el usuario lo dio por cerrado para esta entrega. La decisión se limita a esa medición. [Medición dirigida de HTTP y reportes](evidencias/postgresql_17_implementacion/resultados/rendimiento-sab-pgtest-a762fb4a19af-http-reportes.json)

### Seguimiento de las correcciones

Las correcciones se versionaron en `71a2ea4fe`. En ejecuciones dirigidas pasaron 68 de los 69 casos PHP que habían fallado y los nueve casos JavaScript del diagnóstico. El caso PHP restante corresponde a rendimiento. La medición con dos empresas también registró valores fuera de presupuesto en la repetición dirigida y queda consignada por separado de la aceptación anterior. [Resultados con dos empresas](evidencias/postgresql_17_implementacion/resultados/rendimiento-sab-pgtest-a762fb4a19af-dos-tenants.json)

La verificación de Garage en Chrome se realiza en otra rama. Las auditorías de exactitud quedaron aplazadas por indicación del usuario, con 3.815 candidatos PHP y 2.495 JavaScript pendientes en su última medición. La batería definitiva queda a cargo del usuario mediante `php scripts/test_postgresql.php --skip-build --without-accounting`.

### Corrida final solicitada en `develop` — 2026-11-28

El usuario solicitó integrar esta rama en `develop` y ejecutar la batería final al terminar. La rama `codex/cierre-laravel10-tenancy2` se integró en `develop`; la ejecución se hizo desde el commit `f9d1ed80fcca7b8841e1be7611db1d393c647b9d` con:

```bash
php scripts/test_postgresql.php --skip-build --without-accounting
```

El run ID fue `sab-pgtest-84fda576508b`, con PostgreSQL 17.11. El arnés terminó con código 1 y `source_unchanged: true`. La aceptación global no pasó por la fase de rendimiento y las dos auditorías de exactitud. El informe de máquina indica `cleanup_ok: true`; eliminó el contenedor, la red y el volumen temporales.

**Pruebas funcionales.** Pasaron 416 pruebas fiscales (34.409 aserciones) y 2.355 pruebas generales (57.536 aserciones). Contabilidad quedó excluida de la selección PHP. SQL, sintaxis PHP (4.100 archivos), JavaScript (1.428 pruebas), los tres chequeos de navegador (`navegador`, `dashboard-navegador` y `facturacion-navegador`) y `diff`/`diff-index` pasaron. Los avisos deprecados indicados abajo no cambiaron el resultado de las pruebas que los emitieron.

**Rendimiento.** Fallaron las dos pruebas PHPUnit de rendimiento, con ocho comparaciones sobre el presupuesto p95:

| Carga | Referencia p95 | Medición p95 | Presupuesto |
| --- | ---: | ---: | ---: |
| 1.000, reporte de ventas, una empresa | 417,91 ms | 1.277,26 ms | 517,91 ms |
| 10.000, documentos HTTP, una empresa | 527,43 ms | 1.379,29 ms | 632,92 ms |
| 10.000, reporte de ventas, una empresa | 553,26 ms | 1.294,59 ms | 663,91 ms |
| 1.000, catálogo POS | 410,17 ms | 710,05 ms | 510,17 ms |
| 10.000, catálogo POS | 270,90 ms | 677,06 ms | 370,90 ms |
| Empresa A, 1.000, documentos HTTP | 896,68 ms | 1.797,59 ms | 1.076,01 ms |
| Empresa A, 10.000, reporte de ventas | 1.134,46 ms | 1.493,89 ms | 1.361,35 ms |
| Empresa B, 1.000, documentos HTTP | 873,28 ms | 1.730,49 ms | 1.047,93 ms |

Esto documenta el resultado de esta corrida, sin alterar la decisión previa del usuario sobre la medición dirigida de 794,44 ms. Evidencia: [HTTP y reportes](evidencias/postgresql_17_implementacion/resultados/rendimiento-sab-pgtest-84fda576508b-http-reportes.json), [POS](evidencias/postgresql_17_implementacion/resultados/rendimiento-sab-pgtest-84fda576508b-pos.json) y [dos empresas](evidencias/postgresql_17_implementacion/resultados/rendimiento-sab-pgtest-84fda576508b-dos-tenants.json).

**Auditorías de exactitud en alcance `billing`.** PHP encontró 1.919 candidatos pendientes de 6.724 y 1.919 errores de registro clasificados como `invalid_or_stale_review`; JavaScript encontró 1.038 pendientes de 4.757 y 1.038 errores de registro de la misma clase. Ambas salidas registran cero errores de análisis y cero fuentes sin cobertura. Estos pendientes están dentro del alcance de facturación; la corrida no aprueba las auditorías. Se dejan documentados para atenderlos en una tarea aparte.

**Avisos deprecados.** Durante casos funcionales que pasaron, PHP 8.2 reportó `strlen(null)` en `app/CoreFacturalo/Facturalo.php:485` y `trim(null)` en `app/CoreFacturalo/Requests/Inputs/DocumentUpdateInput.php:172` y `modules/FullSuscription/Services/SuscriptionDocumentService.php:217`.

Las evidencias completas están en `evidencias/postgresql_17_implementacion/resultados/`: [resumen JSON de la corrida](evidencias/postgresql_17_implementacion/resultados/sab-pgtest-84fda576508b.json), [JUnit](evidencias/postgresql_17_implementacion/resultados/sab-pgtest-84fda576508b.xml), [auditoría PHP](evidencias/postgresql_17_implementacion/resultados/sab-pgtest-84fda576508b-exactitud-facturacion-php.log), [auditoría JavaScript](evidencias/postgresql_17_implementacion/resultados/sab-pgtest-84fda576508b-exactitud-facturacion-javascript.log) y los registros por fase. La batería se ejecutó con `--skip-build`; validó el bundle existente y no compiló assets.

## Repetición de las pruebas de rendimiento en develop

Se ejecutó tres veces `php scripts/test_postgresql.php --skip-build --suite=performance` sobre `dd1053d91` con PostgreSQL 17.11 y PHP 8.2.35. Se mantuvieron la referencia, los presupuestos, los límites Docker y la concurrencia. Cada escenario midió 30 solicitudes después de tres calentamientos.

| Ruta | Empresa concurrente | Documentos | Límite p95 (ms) | Corrida original | Repetición 1 | Repetición 2 | Repetición 3 | Con corrección 1 | Con corrección 2 |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Listado de documentos | — | 1000 | 786,99 | 713,40 | **877,27** | 390,18 | 309,30 | 414,22 | **1663,90** |
| Reporte de ventas | — | 1000 | 517,91 | **1277,26** | 459,57 | 424,64 | 314,07 | 362,71 | **1337,07** |
| Listado de documentos | — | 10000 | 632,92 | **1379,29** | **893,70** | 443,31 | 619,07 | 334,75 | **743,09** |
| Reporte de ventas | — | 10000 | 663,91 | **1294,59** | **1544,25** | 389,41 | 593,70 | 284,82 | 380,36 |
| Listado de documentos | a | 1000 | 1076,01 | **1797,59** | 474,09 | 441,55 | 526,30 | 350,78 | 796,82 |
| Reporte de ventas | a | 1000 | 1534,61 | 1518,98 | 464,31 | 573,95 | 723,78 | 279,36 | 871,54 |
| Listado de documentos | a | 10000 | 1934,95 | 1729,45 | 436,89 | 380,90 | 1673,95 | 427,62 | 1586,19 |
| Reporte de ventas | a | 10000 | 1361,35 | **1493,89** | 336,14 | 410,70 | **2071,08** | 893,82 | 587,71 |
| Listado de documentos | b | 1000 | 1047,93 | **1730,49** | 465,06 | 447,83 | 503,29 | 473,35 | 784,27 |
| Reporte de ventas | b | 1000 | 1609,68 | 1508,05 | 468,33 | 633,81 | 691,10 | 278,11 | 866,10 |
| Listado de documentos | b | 10000 | 1780,36 | 1681,29 | 442,04 | 376,97 | 1660,62 | 447,28 | 1572,50 |
| Reporte de ventas | b | 10000 | 1526,76 | 1459,80 | 328,03 | 396,17 | **2109,65** | 860,44 | 584,52 |
| Catálogo POS | — | 1000 | 510,17 | **710,05** | 233,91 | 258,92 | **1740,19** | **1301,73** | 238,22 |
| Catálogo POS | — | 10000 | 370,90 | **677,06** | 232,37 | 273,64 | **1739,30** | 363,78 | 233,13 |

En negrita, las mediciones que superaron el presupuesto. Los JUnit y los JSON con las 14 comparaciones se guardaron bajo estos identificadores:

- Repetición 1, 11/14 comparaciones dentro del presupuesto. [JUnit](evidencias/postgresql_17_implementacion/resultados/sab-pgtest-0b2c0842de4a-performance.xml), [documentos y ventas](evidencias/postgresql_17_implementacion/resultados/rendimiento-sab-pgtest-0b2c0842de4a-http-reportes.json), [dos empresas](evidencias/postgresql_17_implementacion/resultados/rendimiento-sab-pgtest-0b2c0842de4a-dos-tenants.json) y [POS](evidencias/postgresql_17_implementacion/resultados/rendimiento-sab-pgtest-0b2c0842de4a-pos.json).
- Repetición 2, 14/14 comparaciones dentro del presupuesto. [JUnit](evidencias/postgresql_17_implementacion/resultados/sab-pgtest-67864779a828-performance.xml), [documentos y ventas](evidencias/postgresql_17_implementacion/resultados/rendimiento-sab-pgtest-67864779a828-http-reportes.json), [dos empresas](evidencias/postgresql_17_implementacion/resultados/rendimiento-sab-pgtest-67864779a828-dos-tenants.json) y [POS](evidencias/postgresql_17_implementacion/resultados/rendimiento-sab-pgtest-67864779a828-pos.json).
- Repetición 3, 10/14 comparaciones dentro del presupuesto. [JUnit](evidencias/postgresql_17_implementacion/resultados/sab-pgtest-df494823841e-performance.xml), [documentos y ventas](evidencias/postgresql_17_implementacion/resultados/rendimiento-sab-pgtest-df494823841e-http-reportes.json), [dos empresas](evidencias/postgresql_17_implementacion/resultados/rendimiento-sab-pgtest-df494823841e-dos-tenants.json) y [POS](evidencias/postgresql_17_implementacion/resultados/rendimiento-sab-pgtest-df494823841e-pos.json).

La tercera repetición coincidió con una carga del host de 16,83 y presión de CPU de 53,02 % en 60 segundos, en una máquina con ocho CPU lógicas. POS con 10.000 documentos registró 28 consultas en las tres repeticiones. Su p95 HTTP pasó de 273,60 ms en la segunda a 1.739,30 ms en la tercera y el p95 de arranque pasó de 183,8 a 1.188,8 ms. La presión observada y el cambio entre corridas del mismo código son evidencia de variabilidad del entorno. Estas mediciones no atribuyen el retraso a una consulta particular.

### Corrección del reporte de ventas

El [perfil SQL con una empresa](evidencias/postgresql_17_implementacion/resultados/rendimiento-sab-pgtest-321ce908f6e7-http-reportes.json) encontró 20 consultas de existencia de notas registradas y 20 consultas de emisión por cada página de 20 documentos. Laravel volvía a convertir todos los modelos al preparar los metadatos del paginador y ejecutaba el accesor de editabilidad. Se corrigió la respuesta del reporte para generar los metadatos sin volver a serializar los modelos, conservando el tamaño de página, el intervalo y los enlaces. Se detuvo la corrida de perfil después de guardar los datos de una empresa.

Pasaron cuatro regresiones dirigidas con 110 aserciones para paginación e importes exactos del reporte, listado de documentos, precios del catálogo POS y aislamiento PostgreSQL. La regresión del reporte también verificó que la paginación no emite las consultas de notas y emisión. El perfil confirmó que el costo eliminado correspondía a llamadas repetidas, por lo que no se añadió un índice.

La primera corrida posterior al cambio aprobó 13 de 14 comparaciones. El reporte pasó de 70 a 30 consultas con una empresa y de 71 a 31 con dos. Los hashes de la respuesta del reporte con una empresa coinciden con la segunda repetición previa al cambio. Los p95 con una empresa fueron 362,71 y 284,82 ms. El único fallo fue POS con 1.000 documentos, a 1.301,73 ms frente al límite de 510,17 ms. El arranque de esa carga alcanzó 894,92 ms. [JUnit](evidencias/postgresql_17_implementacion/resultados/sab-pgtest-a222abbea487-performance.xml), [documentos y ventas](evidencias/postgresql_17_implementacion/resultados/rendimiento-sab-pgtest-a222abbea487-http-reportes.json), [dos empresas](evidencias/postgresql_17_implementacion/resultados/rendimiento-sab-pgtest-a222abbea487-dos-tenants.json) y [POS](evidencias/postgresql_17_implementacion/resultados/rendimiento-sab-pgtest-a222abbea487-pos.json).

La segunda corrida posterior al cambio aprobó 11 de 14 comparaciones. POS y las ocho cargas con dos empresas pasaron. En una empresa quedaron fuera del presupuesto el listado de 1.000 y 10.000 documentos y el reporte de 1.000. El reporte mantuvo la reducción de 40 consultas por página. [JUnit](evidencias/postgresql_17_implementacion/resultados/sab-pgtest-e6e147b8947d-performance.xml), [documentos y ventas](evidencias/postgresql_17_implementacion/resultados/rendimiento-sab-pgtest-e6e147b8947d-http-reportes.json), [dos empresas](evidencias/postgresql_17_implementacion/resultados/rendimiento-sab-pgtest-e6e147b8947d-dos-tenants.json) y [POS](evidencias/postgresql_17_implementacion/resultados/rendimiento-sab-pgtest-e6e147b8947d-pos.json).

La aceptación sigue pendiente de dos corridas consecutivas con las 14 comparaciones dentro del presupuesto, en un host con carga estable. La evidencia de esta sección corresponde a rendimiento. Las auditorías de exactitud y Contabilidad se tratan por separado.
