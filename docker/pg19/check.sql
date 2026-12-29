BEGIN;
DO $$
BEGIN
  IF current_setting('cluster_name') <> 'sab19-dev' OR current_database() <> 'postgres'
     OR current_user <> 'sab19_admin' OR current_setting('server_version_num')::int / 10000 <> 19
     OR current_setting('data_directory') <> '/var/lib/postgresql/19/docker'
     OR (SELECT array_agg(datname::text ORDER BY datname) FROM pg_database) <> ARRAY['postgres','template0','template1']
     OR EXISTS (SELECT FROM pg_roles WHERE rolname !~ '^pg_' AND rolname <> 'sab19_admin')
     OR EXISTS (SELECT FROM pg_extension WHERE extname <> 'plpgsql')
     OR EXISTS (SELECT FROM pg_collation WHERE collname IN ('sab_ci_ai','sab_search'))
     OR EXISTS (SELECT FROM pg_class WHERE relnamespace = 'public'::regnamespace)
     OR EXISTS (SELECT FROM pg_hba_file_rules WHERE error IS NOT NULL OR auth_method <> 'scram-sha-256')
     OR EXISTS (SELECT FROM pg_settings WHERE name IN ('fsync','full_page_writes','synchronous_commit','data_checksums') AND setting <> 'on')
     OR current_setting('wal_level') = 'minimal' THEN
    RAISE EXCEPTION 'Clúster, autenticación, durabilidad o estado inicial inesperado';
  END IF;
END $$;
CREATE EXTENSION unaccent WITH SCHEMA public;
CREATE COLLATION public.sab_ci_ai (provider=icu, locale='und-u-ks-level1', deterministic=false);
CREATE COLLATION public.sab_search (provider=icu, locale='und', deterministic=true);
SELECT current_setting('server_version'), current_user, current_setting('data_directory'),
       current_setting('data_checksums'), current_setting('wal_level'),
       (SELECT extversion FROM pg_extension WHERE extname='unaccent'),
       pg_collation_actual_version('public.sab_ci_ai'::regcollation),
       pg_collation_actual_version('public.sab_search'::regcollation);
DO $$
BEGIN
  IF NOT ('Árbol' COLLATE public.sab_ci_ai = 'arbol'
    AND 'Árbol' COLLATE public.sab_ci_ai LIKE 'arb%'
    AND unaccent('acción') COLLATE public.sab_search ILIKE 'ACC%') THEN
    RAISE EXCEPTION 'ICU o unaccent incompatible';
  END IF;
END $$;
ROLLBACK;
