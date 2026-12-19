<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/core.php';
try {
    $meta=td_meta();
    $count=td_db()->query('SELECT count(*) FROM thugil_private.orders')->fetchColumn();
    echo 'Supabase PostgreSQL connection successful; catalog revision '.(int)$meta['catalogRev'].'; order count '.(int)$count.PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR,"Database check failed. Verify PHP pdo_pgsql, private configuration, SSL root certificate, Session pooler host, DB role and migration.\n");
    exit(1);
}
