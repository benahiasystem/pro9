BEGIN;
SELECT current_database()=:'target' AND current_setting('cluster_name')='sab19-dev'
 AND (:'target',:'runtime',:'owner',:'company'::boolean) IN (
    ('sab19_central','sab19_runtime','sab19_owner',false),
    ('sab19_a','sab19_a','sab19_a_owner',true),
    ('sab19_b','sab19_b','sab19_b_owner',true))
 AND system_identifier::text=:'identity' AND NOT EXISTS (SELECT FROM pg_largeobject_metadata)
 AS safe FROM pg_control_system() \gset
\if :safe
\else
    DO $$ BEGIN RAISE EXCEPTION 'Control de etapa 4 fallido'; END $$;
\endif
\if :company
    REASSIGN OWNED BY :"runtime" TO :"owner";
    GRANT CONNECT ON DATABASE :"target" TO :"runtime";
\endif
REVOKE ALL ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO :"runtime", sab19_backup;
REVOKE ALL ON ALL TABLES IN SCHEMA public FROM PUBLIC, :"runtime";
REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM PUBLIC, :"runtime";
GRANT SELECT,INSERT,UPDATE,DELETE ON ALL TABLES IN SCHEMA public TO :"runtime";
REVOKE INSERT,UPDATE,DELETE ON migrations FROM :"runtime";
GRANT USAGE,SELECT ON ALL SEQUENCES IN SCHEMA public TO :"runtime";
GRANT SELECT ON ALL TABLES IN SCHEMA public TO sab19_backup;
GRANT SELECT ON ALL SEQUENCES IN SCHEMA public TO sab19_backup;
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" IN SCHEMA public
    GRANT SELECT,INSERT,UPDATE,DELETE ON TABLES TO :"runtime";
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" IN SCHEMA public
    REVOKE UPDATE ON SEQUENCES FROM :"runtime";
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" IN SCHEMA public
    GRANT USAGE,SELECT ON SEQUENCES TO :"runtime";
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" IN SCHEMA public GRANT SELECT ON TABLES TO sab19_backup;
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" IN SCHEMA public GRANT SELECT ON SEQUENCES TO sab19_backup;
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC;
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" REVOKE SELECT,UPDATE ON LARGE OBJECTS FROM PUBLIC;
COMMIT;
