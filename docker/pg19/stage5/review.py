"""Inventario de catálogos públicos. Solo lecturas en las tres bases instaladas."""
from lab import guard, sources, sql, here
import json, collections, hashlib

guard()
for db in sources:
    result=json.loads(sql(db,'BEGIN READ ONLY;\n'+(here/'inventory.sql').read_text()+'\nCOMMIT;'))
    counts=collections.Counter()
    for name,t in result.items():
        keys=list((t['constraints'] or {}).values())
        cols=t['columns']
        idx=list((t['indexes'] or {}).values())
        counts['tables']+=1
        counts['columns']+=len(cols)
        counts['nullable']+=sum(c['nullable'] for c in cols)
        counts['numeric']+=sum(c['type'].startswith('numeric') for c in cols)
        counts['float']+=sum(c['type'] in ('real','double precision') for c in cols)
        counts['indexes']+=len(idx)
        counts['unique']+=sum(i['unique'] and not i['primary'] for i in idx)
        counts['invalid']+=sum(not i['valid'] for i in idx)
        counts['no_pk']+=int(not any(i['primary'] for i in idx))
        counts['unvalidated']+=sum(not k['validated'] for k in keys)
        counts.update(k['kind'] for k in keys)
        counts.update(k['delete'] for k in keys if k['delete'])
    # Diferencia entre nulos permitidos y valores realmente ausentes.
    missing=sql(db,r"""BEGIN READ ONLY;
    SELECT format('select json_build_array(%L,count(*),ARRAY[%s]) from public.%I',relname,
       string_agg(format('count(*) filter(where %I is null)',attname),',' order by attnum),relname)
    FROM pg_class c JOIN pg_attribute a ON a.attrelid=c.oid
    WHERE relnamespace='public'::regnamespace AND relkind IN ('r','p') AND attnum>0 AND NOT attisdropped
    GROUP BY relname ORDER BY relname
    \gexec
    COMMIT;""")
    schema=json.dumps(result,ensure_ascii=False,sort_keys=True,indent=1)
    for line in missing.splitlines():
        name,rows,nulls=json.loads(line)
        t=result[name]
        t['rows']=rows
        for col,n in zip(t['columns'],nulls,strict=True):
            col['null_count']=n
            counts['null_values']+=n
    print(db,dict(counts),hashlib.sha256(schema.encode()).hexdigest())
    report=json.dumps(result,ensure_ascii=False,indent=1)+'\n'
    if db=='sab19_a':
        tenant_report=report
    if db=='sab19_b' and report==tenant_report:
        report=json.dumps({'same_inventory_as':'sab19_a.json','schema_sha256':hashlib.sha256(schema.encode()).hexdigest()},indent=1)+'\n'
    (here/(db+'.json')).write_text(report)
