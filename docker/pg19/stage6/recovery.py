"""Restaura desde Kingston únicamente en un clúster efímero propio sin interfaces externas."""
from backup import (AESGCM,Path,private,here,mount,guard,check_disk,digest,run,roles,catalog,
                    fingerprint,schema,files,sources,docker,root,image,subprocess,time,json,sys,re,secrets,os)

def recover(batch):
    guard()
    check_disk()
    if not re.fullmatch(r'sab19-\d{8}-\d{6}-[0-9a-f]{8}',batch):
        raise ValueError('Lote inválido')
    start=time.monotonic()
    directory=mount/batch
    key=(Path.home()/'.local/share/sab19-keys'/(batch+'.key')).read_bytes()
    manifest=(directory/'SHA256SUMS').read_bytes()
    if not directory.is_dir() or directory.is_symlink(): raise RuntimeError('Carpeta de respaldo inválida')
    if manifest!=(private/'six'/batch/'SHA256SUMS').read_bytes():
        raise RuntimeError('Manifiesto distinto')
    hashes={name:sha for sha,name in (line.split() for line in manifest.decode().splitlines())}
    def read(name):
        data=(directory/(name+'.gcm')).read_bytes()
        if digest(data)!=hashes[name+'.gcm']: raise RuntimeError('SHA-256 incorrecto')
        return AESGCM(key).decrypt(data[:12],data[12:],(batch+'/'+name).encode())
    info=json.loads(read('inventory'))
    if info['batch']!=batch or set(info['databases'])!=set(sources): raise RuntimeError('Paquete ajeno')
    for db in sources:
        if info['databases'][db]['extended']: raise RuntimeError('Se requieren dos ensayos de estadísticas')
    name='sab19-recovery-'+secrets.token_hex(6)
    print(name,flush=True)
    volume=name+'-storage'
    pg_image=run(['inspect','sab19-dev-postgres-1','--format','{{.Image}}']).decode().strip()
    run(['volume','create','--label','sab19.probe='+name,volume])
    run(['run','-d','--name',name,'--network=none','--shm-size=256m',
        '-e','POSTGRES_DB=postgres','-e','POSTGRES_USER=sab19_admin','-e','POSTGRES_PASSWORD_FILE=/run/secrets/admin',
        '-e','POSTGRES_INITDB_ARGS=--auth-host=scram-sha-256 --auth-local=scram-sha-256 --encoding=UTF8 --locale=C.UTF-8',
        '-v',str(private/'admin')+':/run/secrets/admin:ro',pg_image,'postgres','-c','cluster_name='+name])
    def pg(args,data=b''):
        return run(['exec','-i',name,'sh','-ec',
            'export PGPASSWORD="$(cat /run/secrets/admin)" PGUSER=sab19_admin PGHOST=127.0.0.1\nexec "$@"','pg']+args,data)
    def sql(db,statement):
        return pg(['psql','-XwAtq','-v','ON_ERROR_STOP=1','-d',db],statement.encode()).decode().strip()
    for _ in range(45):
        if run(['exec',name,'sh','-c','pg_isready -q -h 127.0.0.1 -U sab19_admin && echo ok || echo wait']).strip()==b'ok':
            break
        time.sleep(1)
    cid=sql('postgres',"""select system_identifier from pg_control_system() where
        current_setting('server_version_num')::int/10000=19 and
        (select count(*) from pg_database where not datistemplate)=1
        and current_setting('cluster_name')='"""+name+"'")
    if not cid.isdigit() or cid==(private/'system-id').read_text().strip(): raise RuntimeError('Instancia equivocada')
    grants=read('roles')
    if grants.count(b'CREATE ROLE sab19_admin;')!=1: raise ValueError('Rol inesperado')
    sql('postgres',grants.replace(b'CREATE ROLE sab19_admin;',b'').decode())
    if roles(pg)!=grants: raise RuntimeError('Roles o membresías diferentes')
    sql('postgres','REVOKE ALL ON DATABASE postgres,template1 FROM PUBLIC; GRANT CONNECT ON DATABASE postgres TO sab19_provisioner;')
    for db in sources:
        expected=info['databases'][db]
        archive=read(db)
        if digest(archive)!=expected['dump_sha256']: raise ValueError('Archivo diferente')
        pg(['pg_restore','--exit-on-error','--create','-d','postgres'],archive)
        run(['run','--rm','-i','--network=none','--read-only','--entrypoint','tar','-v',volume+':/storage',image,
            '-C','/storage','--numeric-owner','-xpf','-'],read(db+'.tar'))
        if catalog(files(volume,db))!=expected['files']: raise RuntimeError('Archivos diferentes')
        actual=fingerprint(sql,db)
        if actual!=expected['tables_sequences']: raise RuntimeError('Filas o secuencias distintas '+db)
        if schema(pg,db)!=expected['schema']:
            # PG19 vuelve a imprimir el cast del array de varchar en cada literal.
            original=pg(['pg_restore','-s','-C','-f','-'],archive)
            restored=pg(['pg_dump','-s','-C','--restrict-key=StageSixLocal19','-d',db])
            def normalized(data):
                lines=[]
                for line in data.splitlines():
                    if line.startswith((b'--',b'\\restrict ',b'\\unrestrict ')) or not line.strip(): continue
                    if b' CHECK ' in line or b' WHERE ' in line:
                        line=re.sub(rb"\(ARRAY\[((?:'[^']+'::character varying(?:, )?)+)\]\)::text\[\]",
                            lambda m: b'ARRAY['+re.sub(rb"('[^']+'::character varying)",rb"(\1)::text",m[1])+b']',line)
                    lines.append(line)
                return [v for v in lines if not v.startswith(b'ALTER DEFAULT PRIVILEGES')]+sorted(v for v in lines if v.startswith(b'ALTER DEFAULT PRIVILEGES'))
            a,b=normalized(original),normalized(restored)
            if a!=b:
                print("Diferencias de esquema",sum(x!=y for x,y in zip(a,b)))
                raise RuntimeError('Esquema o permisos diferentes '+db+str((len(a),len(b),next((i for i,(x,y) in enumerate(zip(a,b)) if x!=y),None))))
        print(db,'objetos comparados',len(actual),'secuencias',sum('|' not in v.split('|',1)[1] and v.endswith(('|t','|f')) for v in actual.values()),flush=True)
    print('Datos restaurados en segundos',round(time.monotonic()-start,2),flush=True)
    ids=sql('sab19_central',"select json_object_agg(left(fqdn,1),website_id) from hostnames where fqdn in ('a.sab19.localhost','b.sab19.localhost')")
    if set(json.loads(ids))!={'a','b'}: raise RuntimeError('Faltan dominios')
    envpath=private/'six'/(name+'.env')
    values=dict(line.split('=',1) for line in (private/'app.env').read_text().splitlines() if '=' in line)
    values.update(SAB_PROBE_IDS=ids,DB_HOST='127.0.0.1',CACHE_DRIVER='redis',REDIS_HOST='127.0.0.1',QUEUE_CONNECTION='sync',MAIL_MAILER='array')
    redis_image=run(['inspect','sab19-dev-redis-1','--format','{{.Image}}']).decode().strip()
    run(['run','-d','--name',name+'-cache','--network=container:'+name,'--read-only','--tmpfs','/data',
         '--entrypoint','redis-server',redis_image,'--bind','127.0.0.1','--save','','--appendonly','no'])
    values.pop('REDIS_PASSWORD',None)
    with envpath.open('x') as f:
        f.write(''.join(k+'='+v+'\n' for k,v in values.items()))
    try:
        cmd=['run','--rm','-i','--network=container:'+name,'--env-file',str(envpath),'--entrypoint','sh',
            '--read-only','--tmpfs','/tmp','--tmpfs','/var/www/sab/bootstrap/cache','--tmpfs','/var/www/sab/storage/framework',
            '--tmpfs','/var/www/sab/storage/logs','-v',volume+':/var/www/sab/storage',
            '-v',str(here.parent)+':/probe:ro']
        for path in ['app','config','database','modules','resources','routes','bootstrap/app.php','artisan','modules_statuses.json','public']:
            cmd+=['-v',str(root/path)+':/var/www/sab/'+path+':ro']
        outcome=run(cmd+[image,'-ec',"""mkdir -p /tmp/scope
cp /probe/scope.php /probe/request.php /probe/http.php /tmp/scope/
sed 's/host=postgres/host=127.0.0.1/' /probe/jobs.php > /tmp/scope/jobs.php
sab-entrypoint php /tmp/scope/jobs.php
php -S 127.0.0.1:19104 /tmp/scope/http.php > /tmp/server.log 2>&1 &
worker=$!
trap 'kill "$worker"' EXIT
php -r 'for($i=0;$i<50;$i++){if(@fsockopen("127.0.0.1",19104))exit(0);usleep(50000);}exit(1);'
php /tmp/scope/request.php"""])
        print(outcome.decode(),flush=True)
        if outcome.count(b'HTTP 200')!=4 or b'HTTP 404' not in outcome or b'CONNECT 3' not in outcome or b'worker OK' not in outcome or b'restauraci' not in outcome:
            raise RuntimeError('Sondeo incompleto')
    finally:
        envpath.unlink()
    print('Recuperación funcional en segundos',round(time.monotonic()-start,2),flush=True)
    run(['stop',name+'-cache',name])
    print('Destino detenido',name,flush=True)
if __name__=='__main__':
    recover(sys.argv[1])
