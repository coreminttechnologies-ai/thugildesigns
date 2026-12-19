<?php
// DESTRUCTIVE TEST. Run only on an empty, throwaway CI PostgreSQL database.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (getenv('THUGIL_TEST_DATABASE')!=='1') {fwrite(STDERR,"Set THUGIL_TEST_DATABASE=1 only for an isolated disposable test database.\n");exit(1);}
require_once __DIR__.'/core.php';
function expect($ok,$label){if(!$ok)throw new RuntimeException('FAIL: '.$label);echo 'PASS: '.$label.PHP_EOL;}

$meta=td_meta();
$db=td_db();
expect((int)$db->query('SELECT count(*) FROM thugil_private.orders')->fetchColumn()===0 && empty($meta['passwordHash']), 'Test database must be unused');
$p=$meta['catalog']['products'][0];$sz=$p['sizes'][0]??'';$sub=$p['price'];
$total=$sub+($sub>=$meta['catalog']['settings']['freeAbove']?0:$meta['catalog']['settings']['delivery']);
$b=['requestId'=>bin2hex(random_bytes(16)),'accessToken'=>bin2hex(random_bytes(32)),'items'=>[['id'=>$p['id'],'size'=>$sz,'qty'=>1]],'customer'=>['name'=>'Test Record','phone'=>'9876543210','email'=>'test@example.com','address'=>'Test street','city'=>'Salem','pin'=>'636001'],'method'=>'online','agree'=>true,'expectedTotal'=>$total];
$r=td_state(fn(&$s)=>td_order_create($s,$b),true);
$no=$r['order']['no'];
expect($r['created'] && $r['order']['total']===$total,'Place order committed correct total');
expect(!isset($r['order']['accessHash'],$r['order']['alert'],$r['order']['requestId']),'Customer response contains no private metadata');
$r2=td_state(fn(&$s)=>td_order_create($s,$b),true);
expect(!$r2['created'] && $r2['order']['no']===$no,'Duplicate checkout retry reused existing order');
$raw=$db->prepare('SELECT status,total,request_id FROM thugil_private.orders WHERE order_no=?');
$raw->execute([$no]);$row=$raw->fetch();$raw->closeCursor();
expect($row['status']==='Placed' && (float)$row['total']===(float)$total && $row['request_id']===$b['requestId'],'Order visible in database as one structured row');
expect(td_state(fn(&$s)=>!$s['orders'][$no]['alert']['read']),'Dashboard alert is unread');
try {
    td_state(function(&$s)use($no){$s['orders'][$no]['status']='Confirmed';throw new RuntimeException('test rollback');},true);
    throw new RuntimeException('Expected rollback.');
} catch(RuntimeException $e){expect($e->getMessage()==='test rollback','Exception triggers rollback');}
expect(td_state(fn(&$s)=>$s['orders'][$no]['status'])==='Placed','Aborted transaction did not change order');
td_state(function(&$s)use($no){$s['orders'][$no]['status']='Confirmed';$s['ordersRev']++;},true);
expect(td_state(fn(&$s)=>$s['orders'][$no]['status'])==='Confirmed','Order status persists in Supabase storage adapter');
expect(td_alert_lock(),'Notification worker database lock acquired');td_alert_unlock();
expect(!td_db()->inTransaction(),'Transactions closed correctly');
