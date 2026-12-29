"""Tablas de resultados con tres pares de igual concurrencia y mismo lote."""
import json, sys, statistics, csv, shutil
from pathlib import Path

folder=Path(sys.argv[1]).resolve()
out=Path(__file__).resolve().parent/'evidence'
out.mkdir(exist_ok=True)
rows,stats=json.loads((folder/'results.json').read_text())
if len(rows)!=144 or len(stats)!=6:
    raise RuntimeError('Faltan rondas')
def median(values):
    return statistics.median(list(values))

def write(name,records):
    with (out/name).open('w',newline='') as stream:
        writer=csv.DictWriter(stream,fieldnames=list(records[0]))
        writer.writeheader()
        writer.writerows(records)

write('runs.csv',rows)
write('storage.csv',stats)
plans={}
for f in sorted(folder.glob('*.json')):
    if f.name=='results.json': continue
    plans[f.stem]=json.loads(f.read_text())[0]
(out/'plans.json').write_text(json.dumps(plans,indent=1)+'\n')
if len(plans)!=48: raise ValueError('Planes incompletos')
for name in ['base','fecha']:
    for rep in [1,2,3]:
        shutil.copyfile(folder/f'{name}_{rep}_checks.txt',out/f'{name}_{rep}_checks.txt')
records=[]
for flow in dict.fromkeys(row['flow'] for row in rows):
    for c in [1,5,20]:
        group=[row for row in rows if row['flow']==flow and row['clients']==c]
        record={'flujo':flow,'usuarios':c}
        for variant in ['base','fecha']:
            selection=sorted([row for row in group if row['variant']==variant],key=lambda x:x['rep'])
            if [r['rep'] for r in selection]!=[1,2,3]: raise ValueError('Pares incompletos')
            for metric in ['p50','p95','p99','tps','wal']:
                record[variant+'_'+metric]=median(r[metric] for r in selection)
            record[variant+'_primera_us']=median(v for r in selection for v in r['first_us'])
        ratios=[b['p95']/a['p95'] for a,b in zip(*[sorted([r for r in group if r['variant']==v],key=lambda r:r['rep']) for v in ['base','fecha']])]
        record['delta_pct']=round(100*(record['fecha_p95']/record['base_p95']-1),2)
        record['pares_peores_5']=sum(x>1.05 for x in ratios)
        record['regresion']=record['fecha_p95']>record['base_p95']*1.05 and record['pares_peores_5']>=2
        records.append(record)
        print(flow,c,record['base_p95'],record['fecha_p95'],record['delta_pct'],record['pares_peores_5'])
write('summary.csv',records)
print(stats)
print('Errores',sum(r['errors'] for r in rows),'esperas máx.',max(r['lock_waiters'] for r in rows))
