<?php
declare(strict_types=1);

class TDException extends RuntimeException {
    public int $status;
    public function __construct(string $message, int $status = 400) { parent::__construct($message); $this->status = $status; }
}
function td_config(): array {
    static $c;
    if (!$c) {
        $path = getenv('THUGIL_CONFIG') ?: dirname(__DIR__, 2) . '/thugil-config.php';
        if (!is_file($path)) throw new RuntimeException('Server configuration is missing.');
        $real = realpath($path);
        $web = realpath(($_SERVER['DOCUMENT_ROOT'] ?? '') ?: dirname(__DIR__));
        if (!$real || ($web && ($real === $web || str_starts_with($real, $web . DIRECTORY_SEPARATOR)))) {
            throw new RuntimeException('The configuration file must be outside the public website directory.');
        }
        $c = require $real;
        if (!is_array($c)) throw new RuntimeException('Invalid server configuration.');
    }
    return $c;
}
function td_now(): string { return gmdate('Y-m-d\TH:i:s\Z'); }
function td_initial(): array {
    $catalog = json_decode(file_get_contents(dirname(__DIR__) . '/data/store.json'), true, 512, JSON_THROW_ON_ERROR);
    return ['catalog'=>$catalog, 'catalogRev'=>1, 'orders'=>[], 'ordersRev'=>0, 'seq'=>1, 'passwordHash'=>'', 'authVersion'=>1, 'subscriptions'=>[], 'rate'=>[]];
}
require_once __DIR__.'/database.php';
function td_require_admin(array $s): void {
    if (empty($_SESSION['admin']) || ($_SESSION['authVersion'] ?? 0) !== $s['authVersion']) throw new TDException('Please log in again.',401);
}
function td_str($val, int $max, string $label, bool $required = true): string {
    if (!is_string($val)) throw new TDException('Invalid '.$label.'.');
    $val = trim($val);
    if (($required && $val === '') || strlen($val) > $max || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/',$val)) throw new TDException('Invalid '.$label.'.');
    return $val;
}
function td_rate(array &$s, string $kind, int $max, int $seconds): bool {
    $now=time(); $k=$kind.':'.hash('sha256',$_SERVER['REMOTE_ADDR'] ?? 'local');
    foreach ($s['rate'] as $key=>$v) if ($v['until'] <= $now) unset($s['rate'][$key]);
    $v=$s['rate'][$k] ?? ['count'=>0,'until'=>$now+$seconds];
    $v['count']++; $s['rate'][$k]=$v;
    return $v['count'] <= $max;
}
function td_payment(string $m): string { return $m === 'cod' ? 'Cash on delivery' : 'Online payment'; }
function td_channel_ready(array $c): array {
    $vendor = is_file(dirname(__DIR__).'/vendor/autoload.php');
    return [
        'email'=>filter_var($c['email_from'],FILTER_VALIDATE_EMAIL) && ($c['email_mode']==='mail' || ($c['email_mode']==='smtp' && $vendor && $c['smtp_host'] && $c['smtp_user'] && $c['smtp_password'])),
        'whatsapp'=>function_exists('curl_init') && $c['wa_token'] && preg_match('/^\d+$/',$c['wa_phone_number_id']) && preg_match('/^v\d+\.\d+$/',$c['wa_api_version']) && $c['wa_template'],
        'push'=>$vendor && $c['vapid_public'] && $c['vapid_private'] && $c['vapid_subject']
    ];
}
function td_public_order(array $o): array {
    unset($o['requestId'],$o['requestHash'],$o['accessHash'],$o['alert']);
    return $o;
}
function td_admin_order(array $o): array {
    unset($o['requestId'],$o['requestHash'],$o['accessHash']);
    return $o;
}
function td_dashboard(array $s): array {
    td_require_admin($s);
    $c=td_config(); $r=td_channel_ready($c);
    return ['orders'=>array_values(array_map('td_admin_order',array_reverse($s['orders'],true))), 'revision'=>$s['ordersRev'],
        'catalogRev'=>$s['catalogRev'], 'channels'=>$r, 'pushPublic'=>$r['push']?$c['vapid_public']:''];
}
function td_order_create(array &$s, array $b): array {
    if (empty($s['passwordHash']) && strlen(td_config()['initial_admin_password'] ?? '') < 12) throw new TDException('The store is not ready to accept orders yet.',503);
    $id=td_str($b['requestId']??null,80,'checkout reference');
    $secret=td_str($b['accessToken']??null,80,'order access token');
    if (!preg_match('/^[a-f0-9]{32,64}$/D',$id) || !preg_match('/^[a-f0-9]{64}$/D',$secret)) throw new TDException('Invalid checkout reference.');
    $fingerprint=hash('sha256',json_encode($b,JSON_THROW_ON_ERROR));
    foreach ($s['orders'] as $o) {
        if ($o['requestId'] === $id) {
            if (!hash_equals($o['requestHash'],$fingerprint) || !hash_equals($o['accessHash'],hash('sha256',$secret))) throw new TDException('This checkout reference is already in use.',409);
            return ['order'=>td_public_order($o),'created'=>false];
        }
    }
    $cat=$s['catalog']; $settings=$cat['settings']; $method=$b['method']??'';
    if (!in_array($method,['online','cod'],true) || ($method==='cod' && !$settings['codEnabled'])) throw new TDException('That payment method is not available.',409);
    $customer=[]; $limits=['name'=>120,'phone'=>10,'email'=>254,'address'=>800,'city'=>120,'pin'=>6];
    foreach ($limits as $key=>$max) $customer[$key]=td_str($b['customer'][$key]??null,$max,$key);
    if (!preg_match('/^\d{10}$/D',$customer['phone']) || !preg_match('/^\d{6}$/D',$customer['pin']) || !filter_var($customer['email'],FILTER_VALIDATE_EMAIL)) throw new TDException('Check your mobile number, PIN code and email.');
    if (($b['agree']??false)!==true) throw new TDException('Please accept the store policies.');
    $cart=$b['items']??null;
    if (!is_array($cart) || count($cart)<1 || count($cart)>50) throw new TDException('Your cart is empty or too large.');
    $products=array_column($cat['products'],null,'id'); $items=[]; $seen=[]; $sub=0;
    foreach ($cart as $line) {
        $pid=td_str($line['id']??null,80,'product'); $size=td_str($line['size']??'',80,'size',false); $qty=$line['qty']??null;
        $p=$products[$pid]??null;
        if (!$p || $p['soldOut'] || ($p['sizes'] ? (!in_array($size,$p['sizes'],true) || in_array($size,$p['off'],true)) : $size!=='')) throw new TDException('A product or size is no longer available. Refresh your cart.',409);
        $key=$pid.'|'.$size;
        if (!is_int($qty) || $qty<1 || $qty>10 || isset($seen[$key])) throw new TDException('Invalid quantity.');
        $seen[$key]=true; $price=(int)$p['price']; $sub+=$price*$qty;
        $items[]=['id'=>$pid,'name'=>$p['name'],'size'=>$size,'qty'=>$qty,'price'=>$price];
    }
    $delivery=$sub >= (int)$settings['freeAbove'] ? 0 : (int)$settings['delivery'];
    $total=$sub+$delivery;
    if (!isset($b['expectedTotal']) || !is_numeric($b['expectedTotal']) || (float)$b['expectedTotal'] !== (float)$total) throw new TDException('Your cart total has changed. Review the latest total and try again.',409);
    $date=td_now(); $no='TD-'.gmdate('ymd').'-'.strtoupper(bin2hex(random_bytes(5)));
    $channels=[]; $ready=td_channel_ready(td_config());
    foreach (['email','whatsapp','push'] as $ch) $channels[$ch]=['status'=>$ready[$ch]?'Queued':'Setup required','attempts'=>0,'next'=>0];
    $o=['no'=>$no,'date'=>$date,'items'=>$items,'customer'=>$customer,'subtotal'=>$sub,'delivery'=>$delivery,'total'=>$total,'method'=>$method,
        'pay'=>['status'=>'Pending'],'status'=>'Placed','timeline'=>[['t'=>$date,'text'=>'Order placed on website']],
        'dispatch'=>['courier'=>'','tracking'=>'','date'=>''],'invoice'=>'','requestId'=>$id,'requestHash'=>$fingerprint,'accessHash'=>hash('sha256',$secret),
        'alert'=>['read'=>false,'channels'=>$channels]];
    $s['orders'][$no]=$o; $s['ordersRev']++;
    return ['order'=>td_public_order($o),'created'=>true];
}
function td_catalog(array $cat): array {
    // Admin writes are authenticated. Validate the fields also used to price orders.
    if (!isset($cat['settings'],$cat['cats'],$cat['products'],$cat['policies']) || !is_array($cat['products']) || count($cat['products'])>1000) throw new TDException('Invalid catalog.');
    $settings=$cat['settings'];
    foreach (['delivery','freeAbove'] as $k) if (!isset($settings[$k]) || !is_int($settings[$k]) || $settings[$k]<0 || $settings[$k]>1000000) throw new TDException('Invalid delivery charges.');
    if (!is_bool($settings['codEnabled']??null)) throw new TDException('Invalid payment settings.');
    $ids=[];
    foreach ($cat['products'] as $p) {
        $id=td_str($p['id']??null,80,'product ID');
        if (!preg_match('/^[a-zA-Z0-9_-]+$/D',$id) || isset($ids[$id])) throw new TDException('Duplicate or invalid product ID.');
        $ids[$id]=true;
        td_str($p['name']??null,300,'product name');
        if (!is_int($p['price']??null) || $p['price']<1 || $p['price']>1000000 || !is_array($p['sizes']??null) || !is_array($p['off']??null) || !is_bool($p['soldOut']??null)) throw new TDException('Invalid product information.');
        foreach (array_merge($p['sizes'],$p['off']) as $z) td_str($z,80,'size');
    }
    return $cat;
}
