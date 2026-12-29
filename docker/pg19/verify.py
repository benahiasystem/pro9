"""Etapa 4. Repetir solo en la instalación aislada A/B ya aprovisionada."""
import json
import os
import re
from pathlib import Path
import subprocess
import time

here = Path(__file__).resolve().parent
root = here.parents[1]
os.chdir(root)
docker = ['docker','--host','unix:///var/run/docker.sock','exec','-i']
php = docker + ['-u','www-data','sab19-dev-php-1']
pg = docker + ['sab19-dev-postgres-1','sh','-c',
    'export PGPASSWORD="$(cat /run/secrets/admin)"\nexec psql -XwAt -h 127.0.0.1 -U sab19_admin -v ON_ERROR_STOP=1 "$@"','psql']

def read(command):
    return subprocess.check_output(command,text=True).strip()

subprocess.run(['scripts/sab19-local','check'],check=True)
identity = (root.parent/'.sab19-dev/system-id').read_text().strip()
if not identity.isdigit() or read(pg+['-d','postgres','-c','select system_identifier from pg_control_system()']) != identity:
    raise SystemExit('Clúster incorrecto')
for company,role in [('central','runtime'),('a','a'),('b','b')]:
    owner = 'sab19_owner' if company=='central' else 'sab19_'+company+'_owner'
    subprocess.run(pg+['-d','sab19_'+company,'-v','owner='+owner,'-v','runtime=sab19_'+role],
                   input=(here/'audit.sql').read_bytes(),check=True)
ids = json.loads(read(pg+['-d','sab19_central','-c',
    "select json_object_agg(left(fqdn,1),website_id) from hostnames where fqdn in ('a.sab19.localhost','b.sab19.localhost')"]))
if set(ids)!={'a','b'} or len(set(ids.values()))!=2:
    raise SystemExit('Dominios incorrectos')
tmp = read(php+['mktemp','-d','/tmp/sab19-XXXXXXXX'])
if not re.fullmatch(r'/tmp/sab19-[a-zA-Z0-9]{8}',tmp):
    raise SystemExit('Ruta temporal inesperada')
files = ['scope.php','jobs.php','http.php','request.php']
try:
    for name in files:
        subprocess.run(php+['sh','-c','cat > "$1"','sh',tmp+'/'+name],input=(here/name).read_bytes(),check=True)
    subprocess.run(php+['php',tmp+'/jobs.php'],check=True)
    server = subprocess.Popen(php+['sh','-c','echo $$ > "$1/pid"\nexec php -S 127.0.0.1:19104 "$1/http.php"','sh',tmp],
                              stdin=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    try:
        for attempt in range(20):
            if server.poll() is not None:
                raise RuntimeError('Servidor privado detenido')
            if subprocess.run(php+['php','-r',"exit(@fsockopen('127.0.0.1',19104) ? 0 : 1);"]).returncode==0:
                break
            time.sleep(.2)
        subprocess.run(php+['env','SAB_PROBE_IDS='+json.dumps(ids),'php',tmp+'/request.php'],check=True)
    finally:
        if server.poll() is None:
            subprocess.run(php+['sh','-c','kill -TERM "$(cat "$1/pid")"','sh',tmp],check=True)
        server.wait(timeout=10)
finally:
    subprocess.run(php+['php','-r','foreach (array_slice($argv,2) as $file) { $p=$argv[1]."/".$file; if(is_file($p)) unlink($p); } rmdir($argv[1]);',tmp,*files,'pid'],check=True)
