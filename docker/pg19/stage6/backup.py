"""Etapa 6 exclusivamente en el PostgreSQL privado de A y B. Sin archivos planos en disco."""
import hashlib,io,json,os,sys,secrets,time,tarfile,subprocess,re
from pathlib import Path
from cryptography.hazmat.primitives.ciphers.aead import AESGCM
from datetime import datetime, timezone

here=Path(__file__).resolve().parent
sys.path.insert(0,str(here.parent/'stage5'))
from lab import docker,private,root,sources,guard,sql,call
mount=Path('/media/benahia/kinston')
php='sab19-dev-php-1'
image='sab19-dev-php:19'
storage='sab19-dev_storage'

def digest(data):
    return hashlib.sha256(data).hexdigest()

def run(args,data=b''):
    return subprocess.run(docker+args,input=data,check=True,stdout=subprocess.PIPE).stdout

def check_disk():
    dev=mount.stat().st_dev
    if (not mount.is_mount() or dev==private.stat().st_dev
        or 'SA400S37120G' not in Path(f'/sys/dev/block/{os.major(dev)}:{os.minor(dev)}/device/model').read_text().upper()):
        raise RuntimeError('Disco de destino incorrecto')

def files(volume,db):
    path={'sab19_central':'app/public','sab19_a':'app/tenancy/tenants/sab19_a','sab19_b':'app/tenancy/tenants/sab19_b'}[db]
    return run(['run','--rm','--network=none','--read-only','--entrypoint','tar',
        '-v',volume+':/storage:ro',image,'-C','/storage','-cf','-',path])

def catalog(blob):
    result={}
    with tarfile.open(fileobj=io.BytesIO(blob)) as archive:
        for entry in archive:
            if not (entry.isdir() or entry.isfile()) or '..' in Path(entry.name).parts or entry.name.startswith('/'):
                raise RuntimeError('Adjunto inválido')
            result[entry.name]=[entry.uid,entry.gid,entry.mode,digest(archive.extractfile(entry).read()) if entry.isfile() else None]
    return result

def fingerprint(query,db):
    payload=query(db,r"""
    BEGIN READ ONLY;
    SET LOCAL timezone='UTC';
    SELECT format('select %L,count(*),encode(sha256(convert_to(coalesce(string_agg(x,chr(10) order by x collate "C"),''''),''UTF8'')),''hex'') from (select row_to_json(t)::text x from %I.%I t) r',nspname||'.'||relname,nspname,relname)
    FROM pg_class JOIN pg_namespace ON relnamespace=pg_namespace.oid
    WHERE relkind='r' AND nspname NOT LIKE 'pg_%' AND nspname<>'information_schema' ORDER BY 1
    \gexec
    SELECT format('select %L,last_value,is_called from %I.%I',nspname||'.'||relname,nspname,relname)
    FROM pg_class JOIN pg_namespace ON relnamespace=pg_namespace.oid
    WHERE relkind='S' AND nspname='public' ORDER BY 1
    \gexec
    COMMIT;""")
    return dict(line.split('|',1) for line in payload.splitlines())

def schema(execpg,db):
    data=execpg(['pg_dump','-s','-C','--restrict-key=StageSixLocal19','-d',db])
    return digest(b'\n'.join(line for line in data.splitlines() if not line.startswith(b'--')))

def roles(execpg):
    return re.sub(rb'(?m)^\\(un)?restrict .*$',b'',execpg(['pg_dumpall','--roles-only']))

def capture():
    guard()
    check_disk()
    if sql('postgres',"select string_agg(datname,',' order by datname) from pg_database where not datistemplate")!='postgres,sab19_a,sab19_b,sab19_central':
        raise RuntimeError('Bases inesperadas')
    if run(['inspect',php,'--format','{{range .Mounts}}{{if eq .Destination "/var/www/sab/storage"}}{{.Name}}{{end}}{{end}}']).decode().strip()!=storage:
        raise RuntimeError('Origen de archivos incorrecto')
    session='sab19-'+time.strftime('%Y%m%d-%H%M%S')+'-'+secrets.token_hex(4)
    keys=Path.home()/'.local/share/sab19-keys'
    keys.mkdir(parents=True,exist_ok=True,mode=0o700)
    if keys.is_symlink() or keys.stat().st_mode & 0o077: raise RuntimeError('Directorio de claves inseguro')
    key=AESGCM.generate_key(bit_length=256)
    with (keys/(session+'.key')).open('xb') as stream:
        stream.write(key)
        stream.flush()
        os.fsync(stream.fileno())
    dest=private/'six'/session
    dest.mkdir()
    print(session,flush=True)
    def save(name,content):
        nonce=secrets.token_bytes(12)
        blob=nonce+AESGCM(key).encrypt(nonce,content,(session+'/'+name).encode())
        with (dest/(name+'.gcm')).open('xb') as f:
            f.write(blob)
            f.flush()
            os.fsync(f.fileno())
        return digest(blob)
    start=time.monotonic()
    run(['pause',php])
    try:
        def idle():
            if sql('postgres',"""select count(*) from pg_stat_activity where pid<>pg_backend_pid()
            and backend_type='client backend' and datname in ('sab19_a','sab19_b','sab19_central')""")!='0':
                raise RuntimeError('Sesiones activas')
        idle()
        meta={'batch':session,'utc':datetime.now(timezone.utc).isoformat(),'databases':{}}
        save('roles',roles(call))
        for db in sources:
            extended=int(sql(db,'select count(*) from pg_statistic_ext'))
            archive=call(['pg_dump','-Fc','-C','-d',db]+(['--statistics'] if extended else ['--no-statistics']))
            directory=files(storage,db)
            meta['databases'][db]={'tables_sequences':fingerprint(sql,db),'schema':schema(call,db),
                'files':catalog(directory),'extended':extended,'dump_sha256':digest(archive)}
            save(db,archive)
            save(db+'.tar',directory)
            print(db,len(archive),extended,len(catalog(directory)),flush=True)
        idle()
        save('inventory',json.dumps(meta,sort_keys=True).encode())
    finally:
        run(['unpause',php])
    print('Pausa en segundos',round(time.monotonic()-start,2),flush=True)
    manifest=''.join(digest(f.read_bytes())+'  '+f.name+'\n' for f in sorted(dest.glob('*.gcm')))
    (dest/'SHA256SUMS').write_text(manifest)
    check_disk()
    remote=mount/session
    remote.mkdir(mode=0o700)
    for f in sorted(dest.iterdir()):
        with (remote/f.name).open('xb') as target:
            target.write(f.read_bytes())
            target.flush()
            os.fsync(target.fileno())
        if digest(f.read_bytes())!=digest((remote/f.name).read_bytes()): raise RuntimeError('Copia diferente')
    print('Dos copias verificadas',len(list(dest.glob('*.gcm'))),digest(manifest.encode()))

if __name__=='__main__':
    capture()
