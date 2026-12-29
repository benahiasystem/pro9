BEGIN READ ONLY;
DO $$
BEGIN
  IF current_setting('cluster_name') <> 'sab19-dev' OR current_database() <> 'postgres'
     OR current_user <> 'sab19_admin' OR current_setting('server_version_num')::int / 10000 <> 19
     OR current_setting('data_directory') <> '/var/lib/postgresql/19/docker'
     OR (SELECT array_agg(datname::text ORDER BY datname) FROM pg_database WHERE NOT datistemplate)
        <> ARRAY['postgres','sab19_a','sab19_b','sab19_central']
     OR EXISTS (SELECT FROM pg_hba_file_rules WHERE error IS NOT NULL OR auth_method <> 'scram-sha-256')
     OR EXISTS (SELECT FROM pg_settings WHERE name IN ('fsync','full_page_writes','synchronous_commit','data_checksums') AND setting <> 'on')
     OR current_setting('wal_level') = 'minimal' THEN
    RAISE EXCEPTION 'Destino PostgreSQL 19 o configuración de la instalación inesperados';
  END IF;
END $$;
COMMIT;
\connect sab19_central
BEGIN READ ONLY;
DO $$
BEGIN
  IF (SELECT array_agg(uuid::text COLLATE "C" ORDER BY uuid::text COLLATE "C") FROM websites) IS DISTINCT FROM ARRAY['sab19_a','sab19_b']
     OR (SELECT array_agg((h.fqdn::text || '=' || w.uuid::text) COLLATE "C" ORDER BY h.fqdn::text COLLATE "C")
         FROM hostnames h LEFT JOIN websites w ON w.id=h.website_id)
         IS DISTINCT FROM ARRAY['a.sab19.localhost=sab19_a','b.sab19.localhost=sab19_b'] THEN
    RAISE EXCEPTION 'Dominios o empresas de prueba inesperados';
  END IF;
END $$;
SELECT current_setting('server_version'),current_setting('cluster_name'),current_database();
COMMIT;
