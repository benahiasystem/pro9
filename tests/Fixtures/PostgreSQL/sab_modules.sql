-- Disposable browser fixture only. See SabModuleHttpChecks::seed.
insert into module_user(user_id,module_id) select 1,id from modules where id not in(select module_id from module_user where user_id=1);
insert into module_level_user(user_id,module_level_id) select 1,id from module_levels where id not in(select module_level_id from module_level_user where user_id=1);
update business_turns set active=true where value='hotel';
update configuration_ecommerce set quotation_enabled=true;
update items set apply_store=true where id=2;
insert into users(name,email,password,type,email_verified_at,establishment_id) select 'Vendedor QA','seller@example.test',password,'seller',now(),1 from users where id=1;
insert into drivers(license,identity_document_type_id,number,name) values ('TEST','1','12345678','QA');
insert into dispatchers(address,identity_document_type_id,number,name) values ('Laboratorio','1','12345678','QA');
insert into order_forms(id,user_id,external_id,establishment_id,establishment,fiscal_environment,state_type_id,prefix,date_of_issue,time_of_issue,customer_id,customer,observations,transport_mode_type_id,transfer_reason_type_id,date_of_shipping,transshipment_indicator,unit_type_id,packages_number,total_weight,driver_id,dispatcher_id,delivery,origin)
select 1,user_id,gen_random_uuid(),establishment_id,establishment,fiscal_environment,state_type_id,'OF',date_of_issue,time_of_issue,customer_id,customer,'Ensayo','01','04',current_date,false,'KG',1,1,1,1,'{}','{}' from quotations limit 1;
insert into order_form_items(order_form_id,item_id,item,quantity) select 1,item_id,item,quantity from quotation_items;
insert into orders(customer,reference_payment,total,external_id,items,created_at,updated_at) select customer,'efectivo',1,'11111111-1111-4111-8111-111111111111','[]',now(),now() from quotations limit 1;
insert into payment_links(fiscal_environment,payment_link_type_id,total,uuid,user_id) values ('demo','01',1,'22222222-2222-4222-8222-222222222222',1);
insert into order_notes(prefix,user_id,external_id,establishment_id,establishment,fiscal_environment,state_type_id,date_of_issue,time_of_issue,customer_id,customer,currency_type_id,exchange_rate_sale,total)
select 'PED',user_id,gen_random_uuid(),establishment_id,establishment,fiscal_environment,state_type_id,date_of_issue,time_of_issue,customer_id,customer,currency_type_id,exchange_rate_sale,total from quotations;
insert into purchase_quotations(suppliers,user_id,external_id,establishment_id,establishment,fiscal_environment,state_type_id,prefix,date_of_issue,time_of_issue) select '[]',user_id,gen_random_uuid(),establishment_id,establishment,fiscal_environment,state_type_id,'COT',date_of_issue,time_of_issue from quotations;
insert into purchase_quotation_items(purchase_quotation_id,item_id,item,quantity) select 1,item_id,item,quantity from quotation_items;
update persons set type='suppliers' where id=3;
insert into purchases(time_of_issue,supplier,currency_type_id,exchange_rate_sale,total,user_id,external_id,establishment_id,fiscal_environment,state_type_id,group_id,document_type_id,series,number,date_of_issue,supplier_id)
select time_of_issue,customer,currency_type_id,exchange_rate_sale,total,user_id,gen_random_uuid(),establishment_id,fiscal_environment,state_type_id,'01','01','A001','1',date_of_issue,3 from quotations;
insert into order_note_items(order_note_id,item_id,item,quantity,unit_value,affectation_igv_type_id,total_base_igv,percentage_igv,total_igv,total_taxes,price_type_id,unit_price,total_value,total,calculation_snapshot)
select 1,item_id,item,quantity,unit_value,affectation_igv_type_id,total_base_igv,percentage_igv,total_igv,total_taxes,price_type_id,unit_price,total_value,total,calculation_snapshot from quotation_items;
insert into purchase_items(purchase_id,item_id,item,quantity,unit_value,affectation_igv_type_id,total_base_igv,percentage_igv,total_igv,total_taxes,price_type_id,unit_price,total_value,total,calculation_snapshot)
select 1,item_id,item,quantity,unit_value,affectation_igv_type_id,total_base_igv,percentage_igv,total_igv,total_taxes,price_type_id,unit_price,total_value,total,calculation_snapshot from quotation_items;
insert into user_rel_suscription_plans(id,user_id,customer_id,suscription_plan_id,total,currency_type_id,start_date,items,customer,parent_customer) select 1,1,2,1,1,'VES',current_date,'[]',customer,customer from quotations;
insert into suscription_orders(external_id,suscription_id,amount,date_of_issue,date_of_due) values ('QA0001',1,1,current_date,current_date);
create table payment_orders(id bigserial primary key,client_id bigint,created_by text,order_state_id int,uuid uuid,deleted_at timestamp);
insert into payment_orders(client_id,created_by,order_state_id,uuid) values(1,'Autoregistro',1,gen_random_uuid());
update order_forms set created_at=now(), updated_at=now();
update order_notes set created_at=now(), updated_at=now();
update purchases set created_at=now(), updated_at=now();
update purchase_quotations set created_at=now(), updated_at=now();
update payment_links set created_at=now(), updated_at=now();
insert into item_supplies(item_id,individual_item_id) values(1,2),(3,2);
create table multi_users(id bigserial primary key,origin_client_id bigint,origin_user_id bigint,destination_client_id bigint,destination_user_id bigint,deleted_at timestamp);
update clients set number=(select number from companies limit 1);
alter table payment_orders add column date_of_due date default current_date, add column amount numeric(18,2) default 1, add column "order" text default '000001', add column notifications int default 0, add column calculation_snapshot json;
create table payment_order_states(id bigserial primary key, name text);
insert into payment_order_states(name) values('Pendiente');
alter table plans add column whatsapp_messages_limit integer default 20, add column whatsapp_messages_unlimited boolean default false;
alter table clients add column start_billing_cycle date;
-- The first snapshot uses the legacy email key. A note in another customer's order must not grant access.
insert into orders(customer,reference_payment,total,external_id,items,created_at,updated_at)
select json_build_object('correo_electronico','other@example.test','nota',email),'efectivo',1,gen_random_uuid(),'[]',now(),now()
from persons where id=2;
alter table plans add column pricing numeric(18,2) default 10, add column limit_users int default 2,
    add column establishments_unlimited boolean default false, add column establishments_limit int default 1,
    add column sales_unlimited boolean default true, add column sales_limit numeric(18,2) default 0;
