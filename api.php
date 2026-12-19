<?php
declare(strict_types=1);
require_once __DIR__.'/server/alerts.php';
ini_set('display_errors','0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
function td_reply(array $payload, int $status=200): void {
    http_response_code($status); echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}
try {
    $action=$_GET['action']??'';
    $get=in_array($action,['catalog','session','dashboard'],true);
    if ($_SERVER['REQUEST_METHOD']!==($get?'GET':'POST')) throw new TDException('Method not allowed.',405);
    $b=[];
    if (!$get) {
        // Cross-origin forms cannot send this custom header or JSON without a CORS preflight. No CORS is enabled.
        if (($_SERVER['HTTP_X_THUGIL_REQUEST']??'')!=='1' || !str_starts_with($_SERVER['CONTENT_TYPE']??'','application/json')) throw new TDException('Invalid request.',403);
        if ((int)($_SERVER['CONTENT_LENGTH']??0)>20*1024*1024) throw new TDException('Request too large.',413);
        $raw=file_get_contents('php://input',false,null,0,20*1024*1024+1);
        if(strlen($raw)>20*1024*1024) throw new TDException('Request too large.',413);
        try {$b=json_decode($raw,true,512,JSON_THROW_ON_ERROR);}catch(JsonException $e){throw new TDException('Invalid request.');}
        if(!is_array($b)) throw new TDException('Invalid request.');
    }
    if (!in_array($action,['catalog','place','track'],true)) {
        ini_set('session.use_strict_mode','1');
        session_name('thugil_admin');
        session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
        session_start();
    }
    $dispatch=null;
    switch($action) {
        case 'catalog':
            $s=td_meta(); $result=['catalog'=>$s['catalog'],'revision'=>$s['catalogRev']]; break;
        case 'session':
            $s=td_meta(); $result=['admin'=>!empty($_SESSION['admin']) && ($_SESSION['authVersion']??0)===$s['authVersion']]; break;
        case 'login':
            $allowed=td_state(fn(&$s)=>td_rate($s,'login',20,900),true);
            if (!$allowed) throw new TDException('Too many login attempts. Try later.',429);
            $pw=td_str($b['password']??null,200,'password');
            $login=td_state(function(&$s)use($pw){
                if (!$s['passwordHash']) {
                    $initial=td_config()['initial_admin_password'];
                    if (strlen($initial)<12) throw new TDException('Admin password has not been configured on the server.',503);
                    if (!hash_equals($initial,$pw)) return false;
                    $s['passwordHash']=password_hash($pw,PASSWORD_DEFAULT);
                } elseif (!password_verify($pw,$s['passwordHash'])) return false;
                return $s['authVersion'];
            },true);
            if(!$login) throw new TDException('Incorrect password.',401);
            session_regenerate_id(true); $_SESSION['admin']=true; $_SESSION['authVersion']=$login;
            $result=['admin'=>true]; break;
        case 'logout':
            $_SESSION=[]; session_destroy(); $result=['ok'=>true]; break;
        case 'dashboard': $result=td_state(fn(&$s)=>td_dashboard($s)); break;
        case 'place':
            // Rate limit new requests. Identical retries retain the original order reference.
            $allowed=td_state(function(&$s)use($b){
                foreach($s['orders'] as $o) if($o['requestId']===($b['requestId']??null)) return true;
                return td_rate($s,'checkout',30,3600);
            },true);
            if(!$allowed) throw new TDException('Too many checkout attempts. Please try later.',429);
            $result=td_state(fn(&$s)=>td_order_create($s,$b),true);
            if($result['created']) $dispatch=$result['order']['no'];
            break;
        case 'track':
            $result=td_state(function(&$s)use($b){
                $o=$s['orders'][$b['no']??'']??null;
                if(!$o || !is_string($b['token']??null) || !hash_equals($o['accessHash'],hash('sha256',$b['token']))) throw new TDException('Order not found.',404);
                return ['order'=>td_public_order($o)];
            }); break;
        case 'catalog-save':
            $result=td_state(function(&$s)use($b){
                td_require_admin($s);
                if(($b['revision']??null)!==$s['catalogRev']) throw new TDException('Store data changed elsewhere. Reload before editing again.',409);
                $cat=td_catalog($b['catalog']??[]);
                $pw=$b['password']??'';
                if($pw!=='') {
                    if(!is_string($pw)||strlen($pw)<12||strlen($pw)>200) throw new TDException('Use a password of at least 12 characters.');
                    $s['passwordHash']=password_hash($pw,PASSWORD_DEFAULT); $s['authVersion']++; $_SESSION['authVersion']=$s['authVersion'];
                    $s['subscriptions']=[]; // Re-enroll trusted devices after a password change.
                }
                $s['catalog']=$cat; $s['catalogRev']++;
                return ['revision'=>$s['catalogRev']];
            },true); break;
        case 'order-save':
        case 'order-delete':
        case 'invoice':
            $result=td_state(function(&$s)use($b,$action){
                td_require_admin($s); $no=td_str($b['no']??null,80,'order');
                if(!isset($s['orders'][$no])) throw new TDException('Order not found.',404);
                $o=&$s['orders'][$no]; $now=td_now();
                if($action==='order-delete') {unset($s['orders'][$no]); $s['ordersRev']++; return ['ok'=>true];}
                if($action==='invoice') {
                    if(in_array($o['status'],['Placed','Cancelled'],true)) throw new TDException('Confirm the order first.');
                    if(!$o['invoice']) {$o['invoice']='INV-'.gmdate('Y').'-'.str_pad((string)$s['seq']++,4,'0',STR_PAD_LEFT);$o['timeline'][]=['t'=>$now,'text'=>'Invoice '.$o['invoice'].' created'];}
                } else {
                    $st=$b['status']??''; $pay=$b['payment']??'';
                    if(!in_array($st,['Placed','Confirmed','Packed','Dispatched','Delivered','Cancelled'],true)||!in_array($pay,['Pending','Paid','Failed','Refunded'],true)) throw new TDException('Invalid order status.');
                    if($o['status']==='Cancelled' && $st!=='Cancelled') throw new TDException('Cancelled orders cannot be reopened.');
                    if($o['status']!==$st){$o['status']=$st;$o['timeline'][]=['t'=>$now,'text'=>'Status changed to '.$st];}
                    if($o['pay']['status']!==$pay){$o['pay']['status']=$pay;$o['timeline'][]=['t'=>$now,'text'=>'Payment marked '.$pay];}
                    $d=['courier'=>td_str($b['dispatch']['courier']??'',120,'courier',false),'tracking'=>td_str($b['dispatch']['tracking']??'',120,'tracking number',false),'date'=>td_str($b['dispatch']['date']??'',10,'dispatch date',false)];
                    if($d['date']!=='' && !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$d['date'])) throw new TDException('Invalid dispatch date.');
                    if($d!==$o['dispatch']){$o['dispatch']=$d;$o['timeline'][]=['t'=>$now,'text'=>'Dispatch details updated'];}
                    $o['alert']['read']=true;
                }
                $s['ordersRev']++; return ['order'=>td_admin_order($o)];
            },true); break;
        case 'mark-read':
            $result=td_state(function(&$s) {td_require_admin($s);foreach($s['orders'] as &$o)$o['alert']['read']=true;unset($o);$s['ordersRev']++;return ['ok'=>true];},true); break;
        case 'retry-alert':
            $result=td_state(function(&$s)use($b){
                td_require_admin($s); $no=td_str($b['no']??null,80,'order');
                if(!isset($s['orders'][$no])) throw new TDException('Order not found.',404);
                foreach($s['orders'][$no]['alert']['channels'] as &$m) if($m['status']!=='Accepted by provider') {$m=['status'=>'Queued','attempts'=>0,'next'=>0];}
                unset($m);$s['ordersRev']++;return ['ok'=>true];
            },true); $dispatch=$b['no']; break;
        case 'subscribe':
        case 'unsubscribe':
            $result=td_state(function(&$s)use($b,$action){
                td_require_admin($s);
                $endpoint=td_str($b['endpoint']??null,2048,'push endpoint');
                $u=parse_url($endpoint); $host=strtolower($u['host']??'');
                if(($u['scheme']??'')!=='https' || (isset($u['user']) || isset($u['pass'])) || isset($u['port']) || !preg_match('/^(fcm\.googleapis\.com|android\.googleapis\.com|updates\.push\.services\.mozilla\.com|[^.]+\.notify\.windows\.com|web\.push\.apple\.com|[^.]+\.push\.apple\.com)$/D',$host)) throw new TDException('Unsupported browser push service.');
                $key=hash('sha256',$endpoint);
                if($action==='unsubscribe'){unset($s['subscriptions'][$key]);return ['ok'=>true];}
                if(!td_channel_ready(td_config())['push']) throw new TDException('Background push has not been configured.',503);
                $p=td_str($b['keys']['p256dh']??null,200,'push key'); $a=td_str($b['keys']['auth']??null,100,'push auth');
                if(!preg_match('/^[A-Za-z0-9_-]+$/D',$p)||!preg_match('/^[A-Za-z0-9_-]+$/D',$a)) throw new TDException('Invalid subscription.');
                $s['subscriptions'][$key]=['endpoint'=>$endpoint,'keys'=>['p256dh'=>$p,'auth'=>$a],'contentEncoding'=>'aes128gcm'];
                return ['ok'=>true];
            },true); break;
        default: throw new TDException('Unknown request.',404);
    }
    if(session_status()===PHP_SESSION_ACTIVE) session_write_close();
    td_reply($result);
    if($dispatch) {
        ignore_user_abort(true);
        if(function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        try {td_dispatch_alerts($dispatch);}catch(Throwable $e){error_log('Thugil notification worker failed; cron will retry.');}
    }
} catch(TDException $e) { td_reply(['error'=>$e->getMessage()],$e->status); }
catch(Throwable $e) { error_log('Thugil API failure: '.get_class($e));td_reply(['error'=>'The store server could not complete this request. Please try again.'],500); }
