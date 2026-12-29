-- Solo en la copia de ensayo con catálogos sintéticos. La transacción nunca se publica.
BEGIN;
DO $guard$
BEGIN
 IF current_database() !~ '^sab19_perf_[a-f0-9]{12}_tenant$' OR current_setting('cluster_name')<>'sab19-dev'
 THEN RAISE EXCEPTION 'Destino fuera del laboratorio'; END IF;
END $guard$;
UPDATE sale_notes SET date_of_issue='2024-02-29',total=0.333333333333,exchange_rate_sale=0.00000001,
 calculation_snapshot='{"version":1,"inputs":{},"values":{"total":{"n":"1","d":"3"}}}' WHERE id=1;
UPDATE sale_notes SET total=999999999999999999.999999999999,exchange_rate_sale=9999999999.99999999,
 date_of_issue='2024-12-31',time_of_issue='23:59:59' WHERE id=2;
DO $audit$
BEGIN
 IF NOT EXISTS(SELECT FROM sale_notes WHERE id=2 AND total=999999999999999999.999999999999 AND exchange_rate_sale=9999999999.99999999
 AND date_of_issue+time_of_issue+interval '1 second'=timestamp '2025-01-01') THEN RAISE EXCEPTION 'Límite'; END IF;
 BEGIN
   UPDATE sale_notes SET total=1000000000000000000 WHERE id=2;
   RAISE EXCEPTION 'Aceptó desbordamiento';
 EXCEPTION WHEN numeric_value_out_of_range THEN NULL; END;
 BEGIN
   UPDATE sale_notes SET number=4 WHERE id=3;
   RAISE EXCEPTION 'Aceptó número duplicado';
 EXCEPTION WHEN unique_violation THEN NULL; END;
 BEGIN
   DELETE FROM sale_notes WHERE id=3;
   IF EXISTS(SELECT FROM sale_note_payments WHERE sale_note_id=3) THEN RAISE EXCEPTION 'Cobro huérfano'; END IF;
   RAISE SQLSTATE 'Z1234';
 EXCEPTION WHEN SQLSTATE 'Z1234' THEN NULL; END;
 IF NOT EXISTS(SELECT FROM sale_note_payments WHERE sale_note_id=3) THEN RAISE EXCEPTION 'Reversión'; END IF;
END $audit$;
UPDATE sale_notes SET number=null WHERE id IN (3,4);
UPDATE persons SET number='000000001' WHERE id=2;
SELECT json_build_object('total',total::text,'calculation_snapshot',calculation_snapshot,
 'rate',exchange_rate_sale::text,'date',date_of_issue,'code',(SELECT internal_id FROM items WHERE id=1),
 'numbers_null',(SELECT count(*) FROM sale_notes WHERE number IS NULL),
 'repeated',(SELECT count(*) FROM persons WHERE number='000000001'),
 'extra_scale',0.1234567891236::numeric(30,12)::text)
FROM sale_notes WHERE id=1;
ROLLBACK;
