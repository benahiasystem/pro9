-- Solo el clúster privado ya instalado, con los dos sitios sintéticos.
SELECT current_setting('cluster_name')='sab19-dev'
 AND current_setting('server_version_num')::int / 10000=19
 AND system_identifier::text=:'identity'
 AND (SELECT array_agg(datname::text ORDER BY datname) FROM pg_database WHERE NOT datistemplate)
     = ARRAY['postgres','sab19_a','sab19_b','sab19_central'] AS local_ok FROM pg_control_system() \gset
\if :local_ok
\else
    DO $$ BEGIN RAISE EXCEPTION 'Control de etapa 4 fallido'; END $$;
\endif
BEGIN;
-- La cuenta de aprovisionamiento pierde el acceso a las empresas tras el alta.

CREATE ROLE sab19_migration NOLOGIN NOINHERIT;
CREATE ROLE sab19_backup NOLOGIN NOINHERIT;
CREATE ROLE sab19_a_owner NOLOGIN;
CREATE ROLE sab19_b_owner NOLOGIN;
ALTER ROLE sab19_owner NOLOGIN;
ALTER ROLE sab19_provisioner NOLOGIN NOINHERIT NOCREATEDB NOCREATEROLE;
DO $$ BEGIN
 IF EXISTS (SELECT FROM pg_auth_members WHERE member='sab19_provisioner'::regrole)
 THEN RAISE EXCEPTION 'El aprovisionador debe carecer de membresías'; END IF;
END $$;
GRANT sab19_a_owner,sab19_b_owner,sab19_owner TO sab19_migration WITH INHERIT FALSE, SET TRUE;
REVOKE ALL ON DATABASE postgres,template1,sab19_central,sab19_a,sab19_b FROM PUBLIC;
REVOKE ALL ON DATABASE sab19_central FROM sab19_provisioner;
GRANT CONNECT ON DATABASE postgres TO sab19_provisioner;
GRANT CONNECT ON DATABASE sab19_central,sab19_a,sab19_b TO sab19_migration,sab19_backup;
COMMIT;
