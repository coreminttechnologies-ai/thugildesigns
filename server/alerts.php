<?php
declare(strict_types=1);
require_once __DIR__.'/core.php';
function td_site(array $c): string { return preg_match('~^https://[^\s]+$~D',$c['site_url']) ? rtrim($c['site_url'],'/').'/' : ''; }
function td_send_channel(string $ch, array $o, array $settings, array $subs): string {
    $c=td_config(); $ready=td_channel_ready($c);
    if (!$ready[$ch]) return 'Setup required';
    $ref=$o['no']; $amount='INR '.number_format($o['total'],2,'.',','); $method=td_payment($o['method']);
    $title='New website order: '.$ref;
    $text="An order has been placed on your website.\nOrder: $ref\nTotal: $amount\nPayment: $method (pending verification)\nOpen Store admin > Orders to review it.";
    $url=td_site($c); if ($url) $text.="\n".$url.'#admin';
    if ($ch==='email') {
        $to=$c['email_to'] ?: ($settings['email']??'');
        if (!filter_var($to,FILTER_VALIDATE_EMAIL)) return 'Setup required';
        if ($c['email_mode']==='smtp') {
            require_once dirname(__DIR__).'/vendor/autoload.php';
            $mail=new PHPMailer\PHPMailer\PHPMailer(true);
            $mail->isSMTP(); $mail->Host=$c['smtp_host']; $mail->Port=(int)$c['smtp_port'];
            $mail->SMTPAuth=true; $mail->Username=$c['smtp_user']; $mail->Password=$c['smtp_password'];
            $mail->SMTPSecure=$c['smtp_secure']==='ssl'?'ssl':'tls'; $mail->Timeout=8;
            $mail->CharSet='UTF-8'; $mail->setFrom($c['email_from'],'Thugil Designs');
            $mail->addAddress($to); $mail->Subject=$title; $mail->Body=$text; $mail->send();
        } else {
            if (!mail($to,$title,$text,"From: ".$c['email_from']."\r\nContent-Type: text/plain; charset=UTF-8")) throw new RuntimeException('Mail transport rejected the message.');
        }
        return 'Accepted by provider';
    }
    if ($ch==='whatsapp') {
        $to=preg_replace('/\D/','',$c['wa_to'] ?: ($settings['whatsapp']??''));
        if (strlen($to)===10) $to='91'.$to;
        if (!preg_match('/^[1-9]\d{7,14}$/D',$to)) return 'Setup required';
        $payload=['messaging_product'=>'whatsapp','to'=>$to,'type'=>'template','template'=>['name'=>$c['wa_template'],'language'=>['code'=>$c['wa_language']],'components'=>[['type'=>'body','parameters'=>array_map(fn($v)=>['type'=>'text','text'=>$v],[$ref,$amount,$method])]]]];
        $endpoint='https://graph.facebook.com/'.$c['wa_api_version'].'/'.$c['wa_phone_number_id'].'/messages';
        $curl=curl_init($endpoint);
        curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($payload,JSON_THROW_ON_ERROR),CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer '.$c['wa_token']],CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>10]);
        $res=curl_exec($curl); $status=curl_getinfo($curl,CURLINFO_RESPONSE_CODE); curl_close($curl);
        $data=is_string($res)?json_decode($res,true):null;
        if ($status<200 || $status>=300 || empty($data['messages'][0]['id'])) throw new RuntimeException('WhatsApp provider rejected or did not acknowledge the message.');
        return 'Accepted by provider';
    }
    if (!$subs) return 'No subscribed devices';
    require_once dirname(__DIR__).'/vendor/autoload.php';
    $webPush=new Minishlink\WebPush\WebPush(['VAPID'=>['subject'=>$c['vapid_subject'],'publicKey'=>$c['vapid_public'],'privateKey'=>$c['vapid_private']]],['TTL'=>3600],8);
    $payload=json_encode(['title'=>$title,'body'=>$amount.' · '.$method,'tag'=>'thugil-'.$ref],JSON_THROW_ON_ERROR);
    $delivered=0; $expired=[]; $failed=0;
    foreach ($subs as $key=>$sub) {
        try {
            $report=$webPush->sendOneNotification(Minishlink\WebPush\Subscription::create($sub),$payload);
            if ($report->isSuccess()) $delivered++;
            elseif ($report->isSubscriptionExpired()) $expired[]=$key;
            else $failed++;
        } catch (Throwable $e) { $failed++; }
    }
    if ($expired) td_state(function(&$s) use($expired) { foreach($expired as $key) unset($s['subscriptions'][$key]); },true);
    if ($failed) return $delivered?'Partially accepted':'Retry scheduled';
    return $delivered?'Accepted by provider':'No subscribed devices';
}
// Lock only the worker to prevent duplicate simultaneous delivery. State remains accessible during delivery.
function td_dispatch_alerts(?string $only = null): void {
    if (!td_alert_lock()) return;
    try {
        $batch=td_state(function(&$s) use($only) {
            $jobs=[]; $now=time(); $ready=td_channel_ready(td_config());
            foreach (array_reverse($s['orders'],true) as $no=>$o) {
                if ($only!==null && $only!==$no) continue;
                foreach ($o['alert']['channels'] as $ch=>$meta) {
                    if (count($jobs)>=12) break 2;
                    if ($ready[$ch] && in_array($meta['status'],['Queued','Retry scheduled','Setup required','Partially accepted'],true) && $meta['next']<=$now)
                        $jobs[]=[$ch,$o,$s['catalog']['settings'],$s['subscriptions']];
                }
            }
            return $jobs;
        });
        foreach($batch as [$ch,$o,$settings,$subs]) {
            try { $status=td_send_channel($ch,$o,$settings,$subs); }
            catch(Throwable $e) { $status='Retry scheduled'; error_log('Thugil alert failed for '.$o['no'].' ('.$ch.')'); }
            td_state(function(&$s)use($ch,$o,$status){
                $no=$o['no']; if(!isset($s['orders'][$no])) return;
                $m=&$s['orders'][$no]['alert']['channels'][$ch];
                $m['attempts']++;
                if (in_array($status,['Retry scheduled','Partially accepted'],true) && $m['attempts']>=6) $status='Failed — retry manually';
                $m['status']=$status;
                $m['next']=time()+min(3600,60*2**min(6,$m['attempts']));
                $s['ordersRev']++;
            },true);
        }
    } finally { td_alert_unlock(); }
}
