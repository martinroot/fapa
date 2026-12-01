<?php
declare(strict_types=1);
/** Read-only daily snapshot: Kadam spend/clicks + local funnel + MyBid MCP revenue. */
$m = new mysqli('localhost','pma','WhoviQuayb4','fapacrm');
$kb = json_decode($m->query("SELECT params_json FROM crm_cron_jobs WHERE id=139")->fetch_assoc()['params_json'], true)['bearer'];
$mb = json_decode($m->query("SELECT params_json FROM crm_cron_jobs WHERE id=151")->fetch_assoc()['params_json'], true);
$day = $argv[1] ?? date('Y-m-d');

function post_json(string $url, array $body, string $token): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST=>true, CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>40,
      CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Content-Type: application/json','User-Agent: curl/8.5.0'],
      CURLOPT_POSTFIELDS=>json_encode($body, JSON_UNESCAPED_SLASHES)]);
    $raw=curl_exec($ch); return json_decode((string)$raw, true) ?: [];
}
function mcp_call(string $method, array $params, ?int $id, string $token): ?array {
    $b=['jsonrpc'=>'2.0','method'=>$method]; if($params)$b['params']=$params; if($id)$b['id']=$id;
    $ch=curl_init('https://agent.mybid.io/mcp');
    curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>60,
      CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Content-Type: application/json',
        'Accept: application/json, text/event-stream','User-Agent: curl/8.5.0'],
      CURLOPT_POSTFIELDS=>json_encode($b)]);
    $raw=(string)curl_exec($ch);
    foreach(array_reverse(explode("\n",$raw)) as $line)
      if(strpos($line,'data:')===0){$j=json_decode(trim(substr($line,5)),true); if(is_array($j))return $j;}
    return json_decode($raw,true);
}
$k = post_json('https://partners.kadam.net/api/v1/campaigns', [
  'page'=>1,'perPage'=>10,'filters'=>['dateFrom'=>$day,'dateTo'=>$day,'campaignId'=>973225]], $kb);
$row = [];
foreach (($k['data']['rows'] ?? []) as $r) {
  if ((int)($r['campaign']['id'] ?? 0) === 973225) { $row = $r; break; }
}
$num = function($v){ return (float)str_replace(['$',' ',','], '', '0'.(string)$v); };

mcp_call('initialize',['protocolVersion'=>'2025-06-18','capabilities'=>[],
  'clientInfo'=>['name'=>'fapa-snapshot','version'=>'1']],1,$mb['token']);
mcp_call('notifications/initialized',[],null,$mb['token']);
$rep = mcp_call('tools/call',['name'=>'run_report','arguments'=>[
  'date_from'=>$day,'date_to'=>$day,'metrics'=>['money'],'dimensions'=>['tag_id'],'limit'=>1000]],4,$mb['token']);
$revenue=0.0;
foreach(($rep['result']['structuredContent']['rows'] ?? []) as $r)
  if(strpos((string)($r['tag_id'] ?? ''),'474410') !== false) $revenue += (float)($r['money'] ?? 0);

$f = new mysqli('localhost','pma','WhoviQuayb4','fapaio');
$st = $f->query("SELECT COUNT(*) clicks, SUM(js=1) js, SUM(lead1>0) l1,
  COUNT(DISTINCT c1) pubs FROM clicks WHERE DATE(ts)='$day'")->fetch_assoc();

$out = [
  'date'=>$day,
  'kadam_clicks'=>(int)$num($row['clicks'] ?? 0),
  'kadam_spend'=>$num($row['moneyOut'] ?? 0),
  'kadam_cpc'=>$num($row['CPC'] ?? 0),
  'kadam_cpm'=>$num($row['CPM'] ?? 0),
  'mybid_revenue'=>$revenue,
  'local_clicks'=>(int)($st['clicks'] ?? 0),
  'local_js'=>(int)($st['js'] ?? 0),
  'local_lead1'=>(int)($st['l1'] ?? 0),
  'publishers'=>(int)($st['pubs'] ?? 0),
];
$out['roi'] = $out['kadam_spend']>0
  ? round(($out['mybid_revenue']-$out['kadam_spend'])/$out['kadam_spend']*100,2) : null;
$out['js_rate'] = $out['local_clicks']>0 ? round($out['local_js']/$out['local_clicks']*100,1) : null;
file_put_contents('/var/log/fapa_traffic_snapshot.jsonl', json_encode($out,JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND|LOCK_EX);
echo json_encode($out, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE), "\n";
