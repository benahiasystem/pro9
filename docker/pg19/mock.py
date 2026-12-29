"""Datos ficticios para las dos altas locales validadas. No importa registros de otros entornos."""
import sys
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parent/'stage5'))
from lab import guard,sql
guard()
for x,num in [('a',1),('b',2)]:
    db='sab19_'+x
    if sql(db,"select name from companies")!='Empresa Sintética '+x.upper():
        raise RuntimeError('Empresa inesperada')
    sql(db,f"""
    BEGIN;
    SET LOCAL ROLE {db};
    DO $$ BEGIN IF (SELECT email FROM users WHERE id=1) IS DISTINCT FROM 'empresa-{x}@sab19.localhost' THEN RAISE EXCEPTION 'Administrador inesperado'; END IF; END $$;
    INSERT INTO exchange_rates(date,date_original,sale,sale_original,purchase,purchase_original,created_at,updated_at)
        VALUES(current_date,current_date,40,40,40,40,now(),now()) ON CONFLICT DO NOTHING;
    INSERT INTO item_warehouse(item_id,warehouse_id,stock,created_at,updated_at)
        SELECT id,1,stock,now(),now() FROM items i WHERE internal_id IN ('MOCK-ITEM-VES-001','MOCK-SERV-VES-001')
        AND NOT EXISTS (SELECT FROM item_warehouse w WHERE w.item_id=i.id AND warehouse_id=1);
    INSERT INTO persons(type,country_id,identity_document_type_id,number,name,address,created_at,updated_at)
        SELECT 'suppliers','VE','6','90000100{num}','Proveedor sintético {x.upper()}','Caracas',now(),now()
        WHERE NOT EXISTS (SELECT FROM persons WHERE type='suppliers');
    INSERT INTO module_levels(module_id,value,description)
        SELECT id,'bank_loan','Créditos bancarios' FROM modules WHERE value='finance'
        AND NOT EXISTS(SELECT FROM module_levels WHERE value='bank_loan');
    INSERT INTO module_user(user_id,module_id)
        SELECT 1,id FROM modules WHERE value IN ('production_app','webhooks')
        AND id NOT IN (SELECT module_id FROM module_user WHERE user_id=1);
    INSERT INTO module_level_user(user_id,module_level_id)
        SELECT 1,id FROM module_levels WHERE value='bank_loan'
        AND id NOT IN (SELECT module_level_id FROM module_level_user WHERE user_id=1);
    UPDATE business_turns SET active=true WHERE value='hotel';
    UPDATE configuration_ecommerce SET quotation_enabled=true;
    UPDATE items SET apply_store=true WHERE internal_id='MOCK-ITEM-VES-001';
    COMMIT;""")
    print(db,'datos de prueba verificados')
