"""Create empty DB slots, never client records. Only on the private fresh development cluster."""
from pathlib import Path
import sys, subprocess, re, os
os.umask(0o077)
sys.path.insert(0,str(Path(__file__).resolve().parent/'stage5'))
from lab import root, private, docker, sql
subprocess.run(['scripts/sab19-local','verify-cluster'],check=True)
identity=(private/'system-id').read_text().strip()
if not identity.isdigit() or sql('postgres',"select system_identifier from pg_control_system() where current_setting('cluster_name')='sab19-dev'")!=identity:
    sys.exit('Identidad incorrecta')
env=dict(l.split('=',1) for l in (private/'app.env').read_text().splitlines() if '=' in l)
def db(name,password):
    if not re.fullmatch('[a-f0-9]{64}',password):raise ValueError('Clave inválida')
    return f"CREATE ROLE {name} LOGIN PASSWORD '{password}';"
sql('postgres',db('sab19_owner',env['DB_MIGRATOR_PASSWORD'])+db('sab19_runtime',env['DB_PASSWORD'])+"""
CREATE ROLE sab19_provisioner NOLOGIN;
CREATE DATABASE sab19_central OWNER sab19_owner TEMPLATE template0;
REVOKE ALL ON DATABASE sab19_central FROM PUBLIC;
GRANT CONNECT ON DATABASE sab19_central TO sab19_runtime;
""")
sql('sab19_central',"""REVOKE ALL ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO sab19_runtime;
ALTER DEFAULT PRIVILEGES FOR ROLE sab19_owner IN SCHEMA public GRANT SELECT,INSERT,UPDATE,DELETE ON TABLES TO sab19_runtime;
ALTER DEFAULT PRIVILEGES FOR ROLE sab19_owner IN SCHEMA public GRANT USAGE,SELECT ON SEQUENCES TO sab19_runtime;""")
php=docker+['exec','-i','-u','www-data','sab19-dev-php-1','php']
subprocess.run(php+['artisan','sab:install-postgres','--no-interaction'],check=True)
if sql('sab19_central','select count(*) from websites')!='0':sys.exit('Central ocupada')
for x in ('a','b'):
    name='sab19_'+x
    sql('postgres',db(name,env['SAB_DB_'+x.upper()+'_PASSWORD'])+f"""
CREATE DATABASE {name} OWNER {name} TEMPLATE template0;
REVOKE ALL ON DATABASE {name} FROM PUBLIC;
""")
    subprocess.run(php+['-d','memory_limit=1G','-d','display_errors=1','-r',r"""
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$site=new App\Tenancy\Models\Website();
$site->uuid=$argv[1];
$c=app(App\Tenancy\Database\Connection::class);
config(['database.connections.tenant'=>$c->generateConfigurationArray($site)]);
$db=Illuminate\Support\Facades\DB::connection('tenant');
App\Database\PostgresBootstrap::install($db);
foreach (['migrate'=>['--path'=>'database/migrations/tenant'],'db:seed'=>['--class'=>Database\Seeders\TenancyDatabaseSeeder::class]] as $cmd=>$args) {
    if (Illuminate\Support\Facades\Artisan::call($cmd,$args+['--database'=>'tenant','--force'=>true])) throw new RuntimeException('Fallo de instalación');
}
App\Database\SequenceSynchronizer::sync($db);
""",name],check=True)
def apply(name,file,**params):
    args={'identity':identity,**params}
    sql(name,''.join('\\set '+key+' '+value+'\n' for key,value in args.items())+(root/'docker/pg19'/file).read_text())
apply('postgres','roles.sql')
for label in ['central','a','b']:
    name='sab19_'+label
    apply(name,'grants.sql',target=name,runtime='sab19_runtime' if label=='central' else name,owner='sab19_owner' if label=='central' else name+'_owner',company='false' if label=='central' else 'true')
# El servidor de aplicaciones no recibe claves administrativas tras la instalación.
secret_prefixes = ('DB_PROVISIONER_', 'DB_MIGRATOR_', 'SAB_INITIAL_', 'SAB_A_ADMIN_', 'SAB_B_ADMIN_')
lines = (private/'app.env').read_text().splitlines(keepends=True)
with (private/'installation.env').open('x') as f:
    f.writelines(line for line in lines if line.startswith(secret_prefixes))
with (private/'runtime.tmp').open('x') as f:
    f.writelines(line for line in lines if not line.startswith(secret_prefixes))
(private/'runtime.tmp').replace(private/'app.env')
subprocess.run(['scripts/sab19-local','check'], check=True)
subprocess.run(docker+['compose','--env-file','/dev/null','-p','sab19-dev','-f','docker-compose.pg19.yml',
    'up','--no-deps','--pull','never','-d','--wait','php','nginx'],
    env={'SAB19_NGINX_CONFIG':'local.conf','HOME':str(Path.home()), 'PATH':'/usr/local/bin:/usr/bin:/bin'},check=True)
print('Bases preparadas. Registrar A y B desde el panel central.')
