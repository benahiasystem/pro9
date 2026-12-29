"""Mediciones SQL, sin peticiones externas ni conexiones a la pila anterior."""
from lab import Lab, here, sql, pg, call
from collections import defaultdict
import tempfile, json, math, subprocess, time

flows = {
 'dominio': "SELECT h.*,w.uuid FROM hostnames h JOIN websites w ON w.id=h.website_id WHERE h.fqdn='a.sab19.localhost' AND h.deleted_at IS NULL AND w.deleted_at IS NULL",
 'catalogo': "SELECT id,description,sale_unit_price FROM items WHERE active AND internal_id=lpad(:i::text,8,'0') LIMIT 20",
 'pos': """SELECT i.id,i.description,i.sale_unit_price FROM items i WHERE active AND unit_type_id<>'SERV'
     AND EXISTS (SELECT 1 FROM item_warehouse w WHERE w.item_id=i.id AND w.warehouse_id=:w)
     ORDER BY description LIMIT 50""",
 'cobros': 'SELECT * FROM sale_note_payments WHERE sale_note_id=:n',
 'inventario': """SELECT * FROM item_warehouse w WHERE w.warehouse_id=:w AND w.stock>0
     AND EXISTS (SELECT 1 FROM items i WHERE i.id=w.item_id AND NOT i.is_set AND i.unit_type_id<>'SERV')
     ORDER BY item_id LIMIT 50""",
 'reporte': """SELECT currency_type_id,sum(total),count(*) FROM sale_notes
     WHERE date_of_issue BETWEEN date '2024-01-01'+CAST(:d AS integer) AND date '2024-01-07'+CAST(:d AS integer)
     AND state_type_id IN ('01','03','05') GROUP BY currency_type_id""",
 'cierre': 'SELECT * FROM global_payments WHERE cash_session_id=:s AND id>0 ORDER BY id LIMIT 250',
 'escritura': """INSERT INTO sale_notes(user_id,customer_id,customer,currency_type_id,exchange_rate_sale,total,external_id,
     establishment_id,establishment,fiscal_environment,state_type_id,prefix,series,number,date_of_issue,time_of_issue)
     VALUES (1,1,'{}','VES',42.00123456,0.123456789123,md5('extra'||:x::text)::uuid::text,
     1,'{}','demo','01','NV','NV02',:x,date '2025-01-01','12:00')"""
}
params = {'i':12000,'w':4,'n':43800,'d':722,'s':14600}
variants = {'base':'', 'fecha':'CREATE INDEX perf_fecha ON sale_notes(date_of_issue)'}
samples = 40

def measure(l,db,label,flow,c,rep):
    # Una transacción inicial por cliente. La semilla y los parámetros son comunes a los dos diseños.
    name=f'{label}_{flow}_{c}_{rep}'
    query=flows[flow]
    script = ''.join(f'\\set {k} random(1,{n})\n' for k,n in params.items() if ':'+k in query)
    if flow=='escritura':
        script+='\\set x :client_id * 1000 + :seq + 1\n\\set seq :seq + 1\n'
    script+=query+';\n'
    output_file=tempfile.TemporaryFile()
    proc=subprocess.Popen(pg+['sh','-ec',"""cd "$(mktemp -d /tmp/pg19lab.XXXXXXXX)"
trap 'rm -- ./pgbench_log.*; rmdir "$PWD"' EXIT
pgbench -n -M prepared -D seq=0 -f - --exit-on-abort -l --random-seed=1905 -c "$1" -j "$2" -t "$3" -d "$4" >&2
cat pgbench_log.*""",'bench',str(c),str(min(5,c)),str(samples+1),db],stdin=subprocess.PIPE,stdout=output_file,stderr=subprocess.PIPE)
    proc.stdin.write(script.encode())
    proc.stdin.close()
    proc.stdin=None
    locks=0
    while proc.poll() is None:
        locks=max(locks,int(sql('postgres',f"select count(*) from pg_stat_activity where datname='{db}' and wait_event_type='Lock'")))
        time.sleep(.02)
    _,err=proc.communicate()
    output_file.seek(0)
    output=output_file.read()
    output_file.close()
    (l.path/(name+'.log')).write_bytes(err)
    if proc.returncode:
        raise RuntimeError(err.decode()[:600])
    data=[line.split() for line in output.decode().splitlines()]
    if len(data)!=c*(samples+1) or any(not row[2].isdigit() for row in data):
        raise ValueError('Transacciones incompletas')
    initial=min(int(row[1]) for row in data)
    first=[int(row[2]) for row in data if int(row[1])==initial]
    warm=sorted(int(row[2]) for row in data if int(row[1])>initial)
    if len(first)!=c or len(warm)!=samples*c: raise ValueError('Primeras consultas incompletas')
    start=min(int(row[4])*1000000+int(row[5])-int(row[2]) for row in data if int(row[1])>initial)
    end=max(int(row[4])*1000000+int(row[5]) for row in data)
    return dict(variant=label,flow=flow,clients=c,rep=rep,first_us=first,
        p50=warm[math.ceil(.50*len(warm))-1],p95=warm[math.ceil(.95*len(warm))-1],p99=warm[math.ceil(.99*len(warm))-1],
        tps=round(len(warm)*1000000/(end-start),2),lock_waiters=locks,errors=0)

def verify(db,extra):
    return sql(db,f"""select count(*),sum(total),min(exchange_rate_sale),max(exchange_rate_sale),
    count(*) filter(where total<>case when series='NV01' then number%100+0.123456789123 else 0.123456789123 end
    or exchange_rate_sale<>42.00123456 or date_of_issue<>case when series='NV01' then date '2024-01-01'+(number-1)%730 else date '2025-01-01' end),
    (select count(*) from sale_note_payments p join sale_notes n on n.id=p.sale_note_id where payment<>n.total),
    (select count(*) from items where internal_id<>lpad(id::text,8,'0')),
    (select count(*) from inventory_kardex where quantity<>-1.000000000001),
    (select count(*) from pg_index where not indisvalid),
    (select count(*) from pg_constraint where not convalidated),
    (select count(*) from sale_note_payments),
    (select count(*) from inventory_kardex)
    from sale_notes having count(*)=43800+{extra}""")

def run(l):
    print(l.path,flush=True)
    l.prepare()
    results=[]
    db=l.tenant
    base=verify(db,0)
    if not base or base.split('|')[4:]!=['0']*6+['43800','43800']:
        raise ValueError(base)
    original=call(['pg_dump','-Fc','-x','-O','-d',db])
    l.remove(db)
    metrics=[]
    for rep in range(1,4):
        for label in (['base','fecha'] if rep%2 else ['fecha','base']):
            db=l.create('sab19_a','tenant')
            l.restore(db,original)
            if variants[label]: sql(db,variants[label])
            sql(db,'VACUUM (ANALYZE)')
            if verify(db,0)!=base: raise RuntimeError('Lote diferente')
            print(rep,label,flush=True)
            for flow,query in flows.items():
                target=l.central if flow=='dominio' else db
                for c in [1,5,20]:
                    if flow=='escritura':
                        sql(db,"DELETE FROM sale_notes WHERE series='NV02'; ALTER SEQUENCE sale_notes_id_seq RESTART WITH 43801")
                    before=sql(target,'select pg_current_wal_insert_lsn()')
                    row=measure(l,target,label,flow,c,rep)
                    row['wal']=int(sql(target,f"select pg_wal_lsn_diff(pg_current_wal_insert_lsn(),'{before}')"))
                    results.append(row)
                    if flow=='escritura':
                        check=verify(db,c*(samples+1))
                        if not check or check.split('|')[4:] != base.split('|')[4:]: raise ValueError(check)
                for k,n in params.items(): query=query.replace(':'+k,str(max(1,n//2)))
                query=query.replace(':x','999999')
                plan=sql(target,'BEGIN; EXPLAIN (ANALYZE,BUFFERS,WAL,FORMAT JSON) '+query+'; ROLLBACK;')
                (l.path/f'{label}_{rep}_{flow}.json').write_text(plan)
            (l.path/f'{label}_{rep}_checks.txt').write_text(base+'\n'+check+'\n')
            sizes=sql(db,"""select pg_database_size(current_database()),pg_total_relation_size('sale_notes'),
                coalesce(pg_relation_size(to_regclass('perf_fecha')),0),tup_inserted,tup_updated,tup_deleted,deadlocks
                from pg_stat_database where datname=current_database()""")
            dump=call(['pg_dump','-Fc','-O','-x','-d',db])
            dest=l.create('sab19_a','restore')
            elapsed=l.restore(dest,dump)
            if verify(dest,820)!=verify(db,820): raise RuntimeError('Contenido restaurado distinto')
            metrics.append(dict(variant=label,rep=rep,sizes=sizes,dump=len(dump),restore_ms=elapsed))
            l.remove(dest)
            l.remove(db)
            (l.path/'results.json').write_text(json.dumps([results,metrics],indent=2))

if __name__=='__main__':
    lab=Lab()
    try:
        run(lab)
    finally:
        lab.close()
