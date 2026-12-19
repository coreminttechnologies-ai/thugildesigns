<?php
declare(strict_types=1);

// Dedicated non-persistent PDO connection. Use Supabase direct PostgreSQL or SESSION pooler,
// because the notification worker uses a session-level advisory lock.
function td_db(): PDO {
    static $pdo;
    if ($pdo instanceof PDO) return $pdo;
    $c = td_config();
    if (!extension_loaded('pdo_pgsql')) throw new RuntimeException('PHP pdo_pgsql extension is required.');
    $host = $c['db_host'] ?? '';
    $port = $c['db_port'] ?? 5432;
    $name = $c['db_name'] ?? 'postgres';
    $cert = realpath($c['db_sslrootcert'] ?? '');
    if (!$host || !preg_match('/^[a-zA-Z0-9.-]+$/D', $host) ||
        (int)$port !== 5432 || !preg_match('/^[a-zA-Z0-9_]+$/D', $name) ||
        empty($c['db_user']) || empty($c['db_password']) || !$cert || !is_file($cert) ||
        preg_match('/[;\s\x00]/', $cert)) {
        throw new RuntimeException('Supabase database credentials or root certificate are missing or invalid.');
    }
    $web=realpath(($_SERVER['DOCUMENT_ROOT'] ?? '') ?: dirname(__DIR__));
    if ($web && str_starts_with($cert,$web.DIRECTORY_SEPARATOR)) throw new RuntimeException('Database certificate must be outside the web root.');
    $dsn = "pgsql:host=$host;port=5432;dbname=$name;sslmode=verify-full;sslrootcert=$cert;connect_timeout=8";
    $pdo = new PDO($dsn, $c['db_user'], $c['db_password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_PERSISTENT => false,
    ]);
    return $pdo;
}
function td_encode(array $value): string {
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

// Every checkout, admin update and rate-limit operation runs under a PostgreSQL
// transaction. The singleton settings row serializes writes across all PHP workers.
// Orders are individual rows; only changed or newly inserted rows are written.
// No external notification network calls occur inside this transaction.
function td_state(callable $fn, bool $write = false) {
    $db = td_db();
    $db->beginTransaction();
    try {
        $db->exec("SET LOCAL lock_timeout = '8s'");
        $db->exec("SET LOCAL statement_timeout = '15s'");
        $sql = 'SELECT payload::text FROM thugil_private.store_settings WHERE id = 1 FOR UPDATE';
        $raw = $db->query($sql)->fetchColumn();
        if ($raw === false) {
            $seed = td_initial();
            unset($seed['orders']);
            $init = $db->prepare('INSERT INTO thugil_private.store_settings (id,payload) VALUES (1,CAST(:payload AS jsonb)) ON CONFLICT (id) DO NOTHING');
            $init->execute(['payload'=>td_encode($seed)]);
            $raw = $db->query($sql)->fetchColumn();
            if ($raw === false) throw new RuntimeException('Cannot initialize the store.');
        }
        $meta = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $orders = [];
        $rows = $db->query('SELECT order_no,payload::text AS payload FROM thugil_private.orders ORDER BY placed_at,order_no');
        while ($row = $rows->fetch()) $orders[$row['order_no']] = json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR);
        $rows->closeCursor();
        $s = $meta; $s['orders'] = $orders;
        $result = $fn($s);
        if ($write) {
            $newOrders = $s['orders']; unset($s['orders']);
            if ($s != $meta) {
                $save = $db->prepare('UPDATE thugil_private.store_settings SET payload=CAST(:payload AS jsonb),updated_at=now() WHERE id=1');
                $save->execute(['payload'=>td_encode($s)]);
            }
            $upsert=$db->prepare('INSERT INTO thugil_private.orders (order_no,placed_at,payload) VALUES (:no,CAST(:placed AS timestamptz),CAST(:payload AS jsonb)) ON CONFLICT (order_no) DO UPDATE SET payload=excluded.payload');
            foreach ($newOrders as $no=>$order) {
                if (!isset($orders[$no]) || $orders[$no] != $order) {
                    $upsert->execute(['no'=>$no,'placed'=>$order['date'],'payload'=>td_encode($order)]);
                }
            }
            if ($removed = array_diff_key($orders,$newOrders)) {
                $del = $db->prepare('DELETE FROM thugil_private.orders WHERE order_no=:no');
                foreach ($removed as $no=>$unused) $del->execute(['no'=>$no]);
            }
        }
        $db->commit();
        return $result;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

// Public catalog/session reads only query metadata, not the customer order table.
function td_meta(): array {
    $raw=td_db()->query('SELECT payload::text FROM thugil_private.store_settings WHERE id=1')->fetchColumn();
    if ($raw !== false) return json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    return td_state(function(&$s) { unset($s['orders']); return $s; });
}

// Advisory lock belongs to the SAME PostgreSQL session for the duration of the worker,
// not to the settings-row transaction. Thus simultaneous checkout requests can still
// commit orders while another worker communicates with mail/WhatsApp/Web Push.
function td_alert_lock(): bool {
    $v = td_db()->query('SELECT pg_try_advisory_lock(42719011,90450482)')->fetchColumn();
    return $v === true || $v === 't' || $v === 1 || $v === '1';
}
function td_alert_unlock(): void {
    td_db()->query('SELECT pg_advisory_unlock(42719011,90450482)')->closeCursor();
}
