BEGIN;
INSERT INTO cat_currency_types(id,description,active) VALUES ('VES','Local',true);
INSERT INTO cat_unit_types(id,description,active,hka_code) VALUES ('NIU','Unidad',true,'001');
INSERT INTO cat_affectation_igv_types(id,description,active) VALUES ('10','General',true);
INSERT INTO item_types(id,description) VALUES ('01','Producto');
INSERT INTO cat_identity_document_types(id,description,active) VALUES ('6','Sintético',true);
INSERT INTO state_types(id,description) VALUES ('01','Registrado');
INSERT INTO fiscal_environments(id,description) VALUES ('demo','Demo');
INSERT INTO countries(id,description) VALUES ('VE','Venezuela');
INSERT INTO departments(id,description) VALUES ('01','Departamento');
INSERT INTO provinces(id,department_id,description) VALUES ('0001','01','Provincia');
INSERT INTO districts(id,province_id,description) VALUES ('000001','0001','Distrito');
INSERT INTO establishments(description,country_id,department_id,province_id,district_id,address,telephone,code)
VALUES ('Sucursal','VE','01','0001','000001','Simulada','0000000','0001');
INSERT INTO warehouses(establishment_id,description) SELECT 1,'Almacén '||i FROM generate_series(1,4) i;
INSERT INTO users(name,email,password,type) SELECT 'Vendedor '||i,i||'@example.invalid','!','seller' FROM generate_series(1,20) i;
INSERT INTO persons(type,country_id,identity_document_type_id,name,number)
SELECT 'customers','VE','6','Cliente '||i,lpad(i::text,9,'0') FROM generate_series(1,500) i;
INSERT INTO payment_method_types(id,description,currency_type_id) VALUES ('01','Efectivo','VES');
INSERT INTO items(description,internal_id,active,item_type_id,unit_type_id,currency_type_id,sale_unit_price,sale_affectation_igv_type_id,purchase_affectation_igv_type_id,is_set)
SELECT 'Artículo '||lpad(i::text,6,'0'),lpad(i::text,8,'0'),true,'01','NIU','VES',1.000000000001+i%99,'10','10',false FROM generate_series(1,12000) i;
INSERT INTO item_warehouse(item_id,warehouse_id,stock)
SELECT i,w,CASE WHEN (i+w)%16=0 THEN 1.000000000001 ELSE 0 END FROM generate_series(1,12000) i CROSS JOIN generate_series(1,4) w;
INSERT INTO cash(user_id,date_opening,time_opening,state)
SELECT (i-1)%20+1,date '2024-01-01'+(i-1)/20,'08:00',false FROM generate_series(1,14600) i;
INSERT INTO sale_notes(user_id,customer_id,customer,currency_type_id,exchange_rate_sale,total,external_id,establishment_id,establishment,fiscal_environment,state_type_id,prefix,series,number,date_of_issue,time_of_issue)
SELECT (i-1)%20+1,(i-1)%500+1,'{}','VES',42.00123456,(i%100)+0.123456789123,md5(i::text)::uuid::text,1,'{}','demo','01','NV','NV01',i,date '2024-01-01'+(i-1)%730,'12:00' FROM generate_series(1,43800) i;
INSERT INTO sale_note_payments(sale_note_id,date_of_payment,payment_method_type_id,payment,currency_type_id)
SELECT id,date_of_issue,'01',total,'VES' FROM sale_notes ORDER BY id;
INSERT INTO global_payments(payment_type,payment_id,destination_type,destination_id,cash_session_id,fiscal_environment)
SELECT 'App\Models\Tenant\SaleNotePayment',id,'App\Models\Tenant\Cash',1+(id-1)%14600,1+(id-1)%14600,'demo' FROM sale_note_payments ORDER BY id;
INSERT INTO inventory_kardex(item_id,warehouse_id,quantity,inventory_kardexable_type,inventory_kardexable_id,date_of_issue)
SELECT 1+(id-1)%12000,1+(id-1)%4,-1.000000000001,'App\Models\Tenant\SaleNote',id,date_of_issue FROM sale_notes ORDER BY id;
COMMIT;
