BEGIN;
DO $audit$
DECLARE
  db text := current_database();
  running text := CASE WHEN db='sab19_central' THEN 'sab19_runtime' ELSE db END;
  owning text := CASE WHEN db='sab19_central' THEN 'sab19_owner' ELSE db||'_owner' END;
BEGIN
 IF current_setting('cluster_name') <> 'sab19-dev' OR db NOT IN ('sab19_a','sab19_b','sab19_central')
    OR current_setting('lo_compat_privileges') <> 'off'
    OR EXISTS (SELECT FROM pg_hba_file_rules WHERE auth_method IS DISTINCT FROM 'scram-sha-256')
    OR EXISTS (SELECT FROM pg_authid WHERE rolname LIKE 'sab19%' AND rolcanlogin AND rolpassword NOT LIKE 'SCRAM-SHA-256$%')
    OR EXISTS (SELECT FROM pg_roles WHERE rolname LIKE 'sab19%' AND rolname <> 'sab19_admin'
      AND (rolsuper OR rolcreatedb OR rolcreaterole OR rolreplication OR rolbypassrls))
    OR EXISTS (SELECT FROM pg_roles WHERE rolname IN ('sab19_owner','sab19_a_owner','sab19_b_owner',
       'sab19_migration','sab19_provisioner','sab19_backup') AND rolcanlogin)
    OR (SELECT datdba FROM pg_database WHERE datname=db) <> owning::regrole
    OR has_table_privilege(running,'public.migrations','INSERT,UPDATE,DELETE')
    OR EXISTS (SELECT FROM pg_auth_members WHERE member IN ('sab19_runtime'::regrole,'sab19_a'::regrole,'sab19_b'::regrole,'sab19_provisioner'::regrole,'sab19_backup'::regrole))
    OR EXISTS (SELECT FROM pg_database WHERE datallowconn AND has_database_privilege(running,oid,'CONNECT') <> (datname=db))
    OR has_database_privilege(running,db,'CREATE,TEMP')
    OR has_schema_privilege(running,'public','CREATE')
    OR EXISTS (SELECT FROM pg_class WHERE relnamespace='public'::regnamespace AND relkind IN ('r','S')
      AND (relowner<>owning::regrole OR CASE WHEN relkind='S' THEN has_sequence_privilege(running,oid,'UPDATE')
       ELSE has_table_privilege(running,oid,'TRUNCATE,TRIGGER,REFERENCES') OR has_table_privilege('sab19_backup',oid,'INSERT,UPDATE,DELETE') END))
 THEN RAISE EXCEPTION 'Privilegios inesperados en %',db; END IF;
END $audit$;
SET LOCAL ROLE :"owner";
CREATE TABLE public.sab19_privilege_probe (id bigserial);
SELECT lo_create(0) AS obj \gset
RESET ROLE;
SELECT has_table_privilege(:'runtime','public.sab19_privilege_probe','INSERT')
 AND has_sequence_privilege(:'runtime','public.sab19_privilege_probe_id_seq','USAGE')
 AND NOT has_sequence_privilege(:'runtime','public.sab19_privilege_probe_id_seq','UPDATE')
 AND has_table_privilege('sab19_backup','public.sab19_privilege_probe','SELECT')
 AND NOT EXISTS (SELECT FROM pg_roles WHERE rolname IN (:'runtime','sab19_backup','sab19_provisioner')
     AND (has_largeobject_privilege(oid,:obj,'SELECT') OR has_largeobject_privilege(oid,:obj,'UPDATE')))
 AND has_largeobject_privilege('pg_read_all_data',:obj,'SELECT')
 AND NOT has_largeobject_privilege('pg_read_all_data',:obj,'UPDATE')
 AND has_largeobject_privilege('pg_write_all_data',:obj,'UPDATE')
 AND NOT has_largeobject_privilege('pg_write_all_data',:obj,'SELECT')
 AS ok \gset
\if :ok
    SELECT current_database(),'ACL OK';
\else
    DO $$ BEGIN RAISE EXCEPTION 'Control de etapa 4 fallido'; END $$;
\endif
ROLLBACK;
