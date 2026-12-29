"""Solo sab19-dev. Esquemas sin datos, archivos de ensayo en el directorio privado."""
import json, os, secrets, subprocess, time
from pathlib import Path

os.umask(0o077)
here = Path(__file__).resolve().parent
root = here.parents[2]
os.chdir(root)
private = root.parent/'.sab19-dev'
docker = ['docker','--host','unix:///var/run/docker.sock']
pg = docker+['exec','-i','sab19-dev-postgres-1','sh','-ec',
    'export PGPASSWORD="$(cat /run/secrets/admin)" PGUSER=sab19_admin PGHOST=127.0.0.1\nexec "$@"','pg']
sources = ['sab19_central','sab19_a','sab19_b']

def call(args,data=b''):
    return subprocess.run(pg+args,input=data,stdout=subprocess.PIPE,check=True).stdout

def sql(db,statement):
    return call(['psql','-XwAtq','-v','ON_ERROR_STOP=1','-d',db],statement.encode()).decode().strip()

def guard():
    subprocess.run(['scripts/sab19-local','check'],check=True)
    identity = (private/'system-id').read_text().strip()
    if sql('postgres',"select system_identifier from pg_control_system() where current_setting('cluster_name')='sab19-dev' and current_setting('server_version_num')::int/10000=19") != identity or not identity.isdigit():
        raise RuntimeError('Clúster incorrecto')
    if sql('sab19_central',"select string_agg(uuid,',' order by uuid) from websites")!='sab19_a,sab19_b':
        raise RuntimeError('Empresas inesperadas')

class Lab:
    def __init__(self):
        guard()
        self.name = 'sab19_perf_'+secrets.token_hex(6)
        self.path = private/self.name
        self.path.mkdir()
        self.owned = {}
        self.times = {}

    def create(self,source,suffix):
        name = self.name+'_'+suffix
        if source not in sources or suffix not in ('central','tenant','restore'):
            raise ValueError(source)
        call(['createdb','-T','template0',name])
        self.owned[name] = sql(name,'select oid from pg_database where datname=current_database()')
        return name

    def restore(self,name,dump):
        start=time.monotonic_ns()
        call(['pg_restore','-x','-O','--exit-on-error','-d',name],dump)
        return (time.monotonic_ns()-start)//1000000

    def prepare(self):
        for source,suffix in [('sab19_central','central'),('sab19_a','tenant')]:
            db=self.create(source,suffix)
            archive=call(['pg_dump','-Fc','-s','-x','-O','-d',source])
            self.restore(db,archive)
            if suffix=='central':
                self.central=db
                sql(db,"""insert into websites(uuid) values ('sab19_a'),('sab19_b');
                    insert into hostnames(fqdn,website_id) select right(uuid,1)||'.sab19.localhost',id from websites;""")
            else:
                self.tenant=db
                sql(db,(here/'seed.sql').read_text())
            sql(db,'ANALYZE')

    def remove(self,db):
        if sql('postgres',f"select oid from pg_database where datname='{db}'") != self.owned[db]:
            raise RuntimeError('Destino diferente')
        call(['dropdb',db])
        del self.owned[db]

    def close(self):
        for db in list(self.owned):
            self.remove(db)
