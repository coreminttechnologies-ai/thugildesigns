<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/core.php';
// Runs on a copy of the seed catalog in memory. Does not place live orders or send alerts.
function check($test,$description){if(!$test)throw new RuntimeException('FAIL: '.$description);echo 'PASS: '.$description.PHP_EOL;}
$s=td_initial(); $s['passwordHash']=password_hash('disposable-test-admin',PASSWORD_DEFAULT); $p=$s['catalog']['products'][0];
$sz=$p['sizes'][0]??''; $sub=$p['price'];
$total=$sub+($sub>=$s['catalog']['settings']['freeAbove']?0:$s['catalog']['settings']['delivery']);
$b=['requestId'=>bin2hex(random_bytes(16)),'accessToken'=>bin2hex(random_bytes(32)),'items'=>[['id'=>$p['id'],'size'=>$sz,'qty'=>1]],'customer'=>['name'=>'Test User','phone'=>'9876543210','email'=>'test@example.com','address'=>'Test street','city'=>'Salem','pin'=>'636001'],'method'=>'online','agree'=>true,'expectedTotal'=>$total];
$r=td_order_create($s,$b);
check($r['created'] && $r['order']['total']===$total && $r['order']['status']==='Placed','Checkout creates correct server-priced order');
check(count($s['orders'])===1 && !$s['orders'][$r['order']['no']]['alert']['read'],'Order creates unread admin alert');
check(!isset($r['order']['accessHash'],$r['order']['alert'],$r['order']['requestId']),'Private metadata excluded from customer response');
$r2=td_order_create($s,$b);
check(!$r2['created'] && count($s['orders'])===1 && $r2['order']['no']===$r['order']['no'],'Identical retry does not create duplicate');
$b['requestId']=bin2hex(random_bytes(16));$b['expectedTotal']=1;
try{td_order_create($s,$b);throw new RuntimeException('FAIL: tampered total accepted');}catch(TDException $e){check($e->status===409,'Incorrect total rejected');}
$b['expectedTotal']=$total;$s['catalog']['products'][0]['soldOut']=true;
try{td_order_create($s,$b);throw new RuntimeException('FAIL: sold out item accepted');}catch(TDException $e){check($e->status===409,'Sold-out item rejected');}
check(count($s['orders'])===1,'Rejected checkouts create no orders');
