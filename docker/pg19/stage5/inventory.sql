WITH tables AS (
 SELECT c.oid,c.relname FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
 WHERE n.nspname='public' AND c.relkind IN ('r','p')
)
SELECT json_object_agg(t.relname,json_build_object(
 'columns',(SELECT json_agg(json_build_object('name',attname,'type',format_type(atttypid,atttypmod),
    'nullable',NOT attnotnull,'default',pg_get_expr(adbin,adrelid),'collation',collname) ORDER BY attnum)
    FROM pg_attribute a LEFT JOIN pg_attrdef d ON d.adrelid=a.attrelid AND d.adnum=a.attnum
    LEFT JOIN pg_collation ON pg_collation.oid=a.attcollation
    WHERE attrelid=t.oid AND attnum>0 AND NOT attisdropped),
 'constraints',(SELECT json_object_agg(conname,json_build_object('kind',contype,'definition',pg_get_constraintdef(oid),
    'validated',convalidated,'delete',CASE confdeltype WHEN 'a' THEN 'NO ACTION' WHEN 'r' THEN 'RESTRICT'
    WHEN 'c' THEN 'CASCADE' WHEN 'n' THEN 'SET NULL' WHEN 'd' THEN 'SET DEFAULT' END))
    FROM pg_constraint WHERE conrelid=t.oid AND contype<>'n'),
 'indexes',(SELECT json_object_agg(indexrelid::regclass::text,json_build_object('sql',pg_get_indexdef(indexrelid),
    'valid',indisvalid,'unique',indisunique,'primary',indisprimary,'nulls_equal',indnullsnotdistinct))
    FROM pg_index WHERE indrelid=t.oid)
) ORDER BY t.relname) FROM tables t;
