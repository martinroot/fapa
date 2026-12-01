<?php
declare(strict_types=1);
/**
 * Закуп: разрез по странам и паблишерам (глубина), Kadam + MyBid.
 * Read-only. Токены берутся из CRM, в коде секретов нет.
 */
if (!function_exists('db_connect')) require_once __DIR__ . '/../config_admin.php';
require_once __DIR__ . '/../kadam_config.php';

/** @var string $DB_NAME */
$conn = db_connect($DB_NAME);

$from = (string)($_GET['from'] ?? date('Y-m-d', strtotime('-7 days')));
$to   = (string)($_GET['to'] ?? date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = date('Y-m-d', strtotime('-7 days'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to))   $to = date('Y-m-d');
if ($from > $to) [$from, $to] = [$to, $from];
$between = " BETWEEN '" . $from . " 00:00:00' AND '" . $to . " 23:59:59'";

function num($v): float { return (float)($v ?? 0); }
function money($v): string { return number_format((float)$v, 4, '.', ' '); }
function cpm(float $money, int $n): string { return $n > 0 ? number_format($money / $n * 1000, 4, '.', ' ') : '0.0000'; }
function pct(float $rev, float $spend): string { return $spend > 0 ? number_format(($rev - $spend) / $spend * 100, 1, '.', ' ') : '—'; }

/** Кэш ответов внешних API, чтобы не дёргать их на каждую перезагрузку. */
function api_cache(string $key, callable $fetch): array {
    $file = sys_get_temp_dir() . '/fapa_buy_' . md5($key) . '.json';
    if (is_file($file) && time() - (int)filemtime($file) < 300) {
        $j = json_decode((string)file_get_contents($file), true);
        if (is_array($j)) return $j;
    }
    try { $out = $fetch(); } catch (Throwable $e) { return ['error' => $e->getMessage(), 'rows' => []]; }
    file_put_contents($file, json_encode($out, JSON_UNESCAPED_UNICODE));
    return $out;
}

/** MCP JSON-RPC вызов MyBid (SSE или JSON). */
function mcp_call(string $method, array $params, ?int $id, string $token): ?array {
    $body = ['jsonrpc' => '2.0', 'method' => $method];
    if ($params !== []) $body['params'] = $params;
    if ($id !== null) $body['id'] = $id;
    $ch = curl_init('https://agent.mybid.io/mcp');
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $token, 'Content-Type: application/json',
            'Accept: application/json, text/event-stream', 'User-Agent: curl/8.5.0',
        ],
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_SLASHES),
    ]);
    $raw = (string)curl_exec($ch);
    if ($raw === '') return null;
    foreach (array_reverse(explode("\n", $raw)) as $line) {
        if (strpos($line, 'data:') === 0) {
            $j = json_decode(trim(substr($line, 5)), true);
            if (is_array($j)) return $j;
        }
    }
    return json_decode($raw, true);
}

function api_json(string $method, string $url, string $token, ?array $body = null): array {
    $ch = curl_init($url);
    $h = ['Authorization: Bearer ' . $token, 'User-Agent: curl/8.5.0', 'Accept: application/json'];
    $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h];
    if ($body !== null) {
        $h[] = 'Content-Type: application/json';
        $opt[CURLOPT_HTTPHEADER] = $h;
        $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_SLASHES);
    }
    curl_setopt_array($ch, $opt);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($raw === false || $code < 200 || $code >= 300) throw new RuntimeException("HTTP $code");
    $d = json_decode((string)$raw, true);
    if (!is_array($d)) throw new RuntimeException('bad JSON');
    return $d;
}

// ---- Страны (локальные клики: расход из c4/cost, лиды, JS) ----
$sqlCountry = "
  SELECT country, COUNT(*) clicks, COALESCE(SUM(cost),0) spend, COALESCE(SUM(revenue),0) rev,
         SUM(js=1) js, SUM(lead1>0) l1, SUM(lead2>0) l2, SUM(lead3>0) l3, SUM(lead4>0) l4, SUM(lead5>0) l5
  FROM clicks WHERE ts $between
  GROUP BY country ORDER BY spend DESC, clicks DESC LIMIT 300
";
$countries = [];
$rc = $conn->query($sqlCountry);
if ($rc) while ($r = $rc->fetch_assoc()) $countries[] = $r;

// ---- Паблишеры (c1 = macrosId) + глубина ----
$sqlPub = "
  SELECT c1 pub, COUNT(*) clicks, COALESCE(SUM(cost),0) spend, COALESCE(SUM(revenue),0) rev,
         SUM(js=1) js, SUM(lead1>0) l1, SUM(lead2>0) l2, SUM(lead3>0) l3, SUM(lead4>0) l4, SUM(lead5>0) l5
  FROM clicks WHERE ts $between AND c1<>'' GROUP BY c1 ORDER BY clicks DESC LIMIT 200
";
$pubs = [];
$rp = $conn->query($sqlPub);
if ($rp) while ($r = $rp->fetch_assoc()) $pubs[] = $r;

$depth = ['1–9' => [0,0,0.0,0.0], '10–49' => [0,0,0.0,0.0], '50–199' => [0,0,0.0,0.0], '200+' => [0,0,0.0,0.0]];
$allPubs = [];
$rall = $conn->query("SELECT c1 pub, COUNT(*) clicks, COALESCE(SUM(cost),0) spend, SUM(lead1>0) l1 FROM clicks WHERE ts $between AND c1<>'' GROUP BY c1");
if ($rall) while ($r = $rall->fetch_assoc()) {
    $allPubs[] = $r;
    $n = (int)$r['clicks'];
    $k = $n < 10 ? '1–9' : ($n < 50 ? '10–49' : ($n < 200 ? '50–199' : '200+'));
    $depth[$k][0]++; $depth[$k][1] += $n; $depth[$k][2] += (float)$r['spend']; $depth[$k][3] += (int)$r['l1'];
}

// ---- Итоги ----
$rowTotal = $conn->query("SELECT COUNT(*) clicks, COALESCE(SUM(cost),0) spend, SUM(js=1) js,
                          SUM(lead1>0) l1, SUM(lead2>0) l2, SUM(lead3>0) l3, SUM(lead4>0) l4, SUM(lead5>0) l5
                          FROM clicks WHERE ts $between")->fetch_assoc() ?: [];
$totalClicks = (int)($rowTotal['clicks'] ?? 0);
$totalSpend = (float)($rowTotal['spend'] ?? 0);
$totalLeads = (int)($rowTotal['l1'] ?? 0);

function parse_amount($v): float {
    return (float)str_replace(['$', ' ', ',', "\u{00A0}"], ['', '', '.', ''], (string)$v);
}

// ---- Kadam: итоги кампании и разрез по странам (источник расхода) ----
[$kbearer, $kapp, $kcli] = fapa_kadam_token();
$kadTotal = api_cache('kadam-total-' . $from . '-' . $to, function () use ($kbearer, $from, $to) {
    $d = api_json('POST', 'https://partners.kadam.net/api/v1/campaigns', $kbearer, [
        'page' => 1, 'perPage' => 10,
        'filters' => ['dateFrom' => $from, 'dateTo' => $to, 'campaignId' => 973225],
    ]);
    $r = ($d['data']['rows'] ?? [])[0] ?? [];
    return [
        'spend' => parse_amount($r['moneyOut'] ?? 0),
        'clicks' => (int)parse_amount($r['clicks'] ?? 0),
        'views' => (int)parse_amount($r['views'] ?? 0),
    ];
});
$kadSpend = (float)($kadTotal['spend'] ?? 0);
$kadClicks = (int)($kadTotal['clicks'] ?? 0);

$RU_CC = [
  'США'=>'US','Япония'=>'JP','Германия'=>'DE','Великобритания'=>'GB','Франция'=>'FR','Канада'=>'CA',
  'Австралия'=>'AU','Нидерланды'=>'NL','Бельгия'=>'BE','Швейцария'=>'CH','Австрия'=>'AT','Швеция'=>'SE',
  'Норвегия'=>'NO','Дания'=>'DK','Финляндия'=>'FI','Ирландия'=>'IE','Италия'=>'IT','Испания'=>'ES',
  'Новая Зеландия'=>'NZ','Сингапур'=>'SG','Гонконг'=>'HK','Израиль'=>'IL','Люксембург'=>'LU',
  'Исландия'=>'IS','Монако'=>'MC','Лихтенштейн'=>'LI','Венгрия'=>'HU','Албания'=>'AL','Грузия'=>'GE',
  'Босния и Герцеговина'=>'BA','Босния'=>'BA','Румыния'=>'RO','Азербайджан'=>'AZ','Украина'=>'UA',
  'Польша'=>'PL','Чехия'=>'CZ','Латвия'=>'LV','Литва'=>'LT','Эстония'=>'EE','Словакия'=>'SK',
  'Словения'=>'SI','Хорватия'=>'HR','Сербия'=>'RS','Греция'=>'GR','Португалия'=>'PT','Кипр'=>'CY',
  'Казахстан'=>'KZ','ОАЭ'=>'AE','Турция'=>'TR','Бразилия'=>'BR','Мексика'=>'MX','Индия'=>'IN',
];
$kadCountries = api_cache('kadam-countries-' . $from . '-' . $to, function () use ($kbearer, $from, $to) {
    $d = api_json('POST', 'https://partners.kadam.net/api/v1/custom-reports/data', $kbearer, [
        'groups' => ['traffic_region'],
        'metrics' => ['finance_moneyOut', 'traffic_clicks'],
        'filters' => [
            'dateFrom' => $from, 'dateTo' => $to, 'timezone' => 3,
            'filters' => [['id' => 'advertiser_campaign', 'type' => 'list', 'include' => [973225]]],
        ],
        'sort' => ['traffic_region' => 'desc'],
    ]);
    $out = [];
    foreach (($d['data']['rows'] ?? []) as $r) {
        $name = (string)($r['traffic_region']['value'] ?? '');
        if ($name === '') continue;
        $out[] = [
            'name' => $name,
            'spend' => (float)($r['finance_moneyOut']['value'] ?? 0),
            'clicks' => (int)parse_amount($r['traffic_clicks']['value'] ?? 0),
        ];
    }
    usort($out, fn($a, $b) => $b['spend'] <=> $a['spend'] ?: $b['clicks'] <=> $a['clicks']);
    return ['rows' => $out];
});
$kadCountryRows = $kadCountries['rows'] ?? [];

// Локальные лиды/JS по cc, чтобы привязать их к стране Kadam
$localByCc = [];
foreach ($countries as $r) $localByCc[(string)$r['country']] = $r;

// ---- Kadam: паблишеры по campaigns 973225 ----
[$kbearer, $kapp, $kcli] = fapa_kadam_token();
$kadam = api_cache('kadam-sites-' . $from . '-' . $to, function () use ($kbearer, $from, $to) {
    $rows = [];
    for ($page = 1; $page <= 5; $page++) {
        $d = api_json('POST', 'https://partners.kadam.net/api/v1/stats/sites', $kbearer, [
            'page' => $page, 'perPage' => 500,
            'filters' => ['dateFrom' => $from, 'dateTo' => $to, 'campaignIds' => [973225], 'view' => 'all'],
        ]);
        $data = $d['data'] ?? [];
        $batch = $data['rows'] ?? [];
        foreach ($batch as $r) $rows[(string)($r['macrosId'] ?? '')] = $r;
        $total = (int)($data['totalRows'] ?? 0);
        if (!$batch || count($rows) >= $total) break;
    }
    return ['rows' => array_values($rows)];
});
$kadamRows = $kadam['rows'] ?? [];
$kadamByZone = [];
foreach ($kadamRows as $r) $kadamByZone[(string)($r['macrosId'] ?? '')] = $r;
$kadamSpend = 0.0; $kadamClicks = 0;
foreach ($kadamRows as $r) { $kadamSpend += num($r['spending'] ?? $r['spent'] ?? 0); $kadamClicks += (int)num($r['clicks'] ?? 0); }

// ---- MyBid: доход через MCP, все сайты сведены вместе ----
$crm = db_connect('fapacrm');
$mbrow = $crm->query("SELECT params_json FROM crm_cron_jobs WHERE id=151 AND connector='mybid_revenue_tag' AND is_enabled=1")->fetch_assoc();
$mybidRevenue = null; $allSitesRevenue = null; $mybidTop = []; $mybidError = null;
if ($mbrow) {
    $p = json_decode($mbrow['params_json'], true);
    $mb = api_cache('mcp-mybid-' . $from . '-' . $to, function () use ($p, $from, $to) {
        $t = (string)$p['token'];
        mcp_call('initialize', ['protocolVersion'=>'2025-06-18', 'capabilities'=>[],
                  'clientInfo'=>['name'=>'fapa-admin','version'=>'1']], 1, $t);
        mcp_call('notifications/initialized', [], null, $t);
        $r = mcp_call('tools/call', ['name'=>'run_report', 'arguments'=>[
            'date_from'=>$from, 'date_to'=>$to, 'metrics'=>['money'],
            'dimensions'=>['tag_id'], 'limit'=>1000,
        ]], 4, $t);
        $sc = $r['result']['structuredContent'] ?? [];
        $rows = $sc['rows'] ?? [];
        $fapa = 0.0;
        foreach ($rows as $row) {
            $tag = (string)($row['tag_id'] ?? $row['tag_name'] ?? '');
            if (strpos($tag, '474410') !== false) $fapa += (float)($row['money'] ?? 0);
        }
        return [
            'fapa' => $fapa,
            'all'  => (float)($sc['totals']['money'] ?? 0),
            'rows' => array_slice($rows, 0, 20),
        ];
    });
    $mybidRevenue = $mb['fapa'] ?? null;
    $allSitesRevenue = $mb['all'] ?? null;
    $mybidTop = $mb['rows'] ?? [];
    $mybidError = $mb['error'] ?? null;
} else {
    $mybidError = 'задание mybid_revenue_tag (id 151) выключено';
}

?>
<h2 class="mb-3">Закуп · fapa.cam</h2>
<form method="get" class="row g-2 align-items-end mb-4">
  <input type="hidden" name="page" value="buy_traffic">
  <div class="col-auto"><label class="form-label small mb-0">С</label><input type="date" name="from" value="<?php echo h($from); ?>" class="form-control form-control-sm"></div>
  <div class="col-auto"><label class="form-label small mb-0">По</label><input type="date" name="to" value="<?php echo h($to); ?>" class="form-control form-control-sm"></div>
  <div class="col-auto"><button class="btn btn-sm btn-primary">Показать</button></div>
  <div class="col-auto small text-muted">Кампания Kadam 973225 · данные MyBid по тегу fapa.cam</div>
</form>

<div class="row g-3 mb-4">
  <?php foreach ([
      'Клики' => number_format($kadClicks), 'Расход Kadam' => money($kadSpend),
      'CPM расхода' => cpm($kadSpend, $kadClicks),
      'Доход MyBid' => $mybidRevenue === null ? 'н/д' : money($mybidRevenue),
      'Все сайты MyBid' => $allSitesRevenue === null ? 'н/д' : money($allSitesRevenue),
      'CPM дохода' => $mybidRevenue === null ? 'н/д' : cpm((float)$mybidRevenue, $kadClicks),
      'Лиды L1' => number_format($totalLeads),
      'ROI' => $mybidRevenue === null ? '—' : pct((float)$mybidRevenue, $kadSpend),
  ] as $k => $v): ?>
    <div class="col-md-3"><div class="card"><div class="card-body py-2">
      <div class="small text-muted"><?php echo h($k); ?></div><div class="h5 mb-0"><?php echo h($v); ?></div>
    </div></div></div>
  <?php endforeach; ?>
</div>

<?php
$decisionRaw = @shell_exec('/usr/bin/php /root/fapa_buy_recommend.php 2>/dev/null');
$decision = trim((string)$decisionRaw);
$verdict = 'н/д';
if (preg_match('/verdict=([A-Z_]+)/', $decision, $m)) $verdict = $m[1];
$color = $verdict === 'SCALE_CAREFUL' ? 'success' : ($verdict === 'CUT' ? 'danger' : ($verdict === 'HOLD' ? 'warning' : 'secondary'));
?>
<div class="card mb-4 border-<?php echo h($color); ?>">
  <div class="card-body">
    <h5 class="card-title">Решение по закупу <span class="badge bg-<?php echo h($color); ?>"><?php echo h($verdict); ?></span></h5>
    <div class="small text-muted"><?php echo h($decision ?: 'Нет снимков: выполните php /root/fapa_traffic_snapshot.php'); ?></div>
  </div>
</div>

<?php if (!empty($kadam['error']) || $mybidError): ?>
  <div class="alert alert-warning small">
    Kadam: <?php echo h($kadam['error'] ?? 'ok'); ?> · MyBid: <?php echo h($mybidError ?? 'ok'); ?>
  </div>
<?php endif; ?>

<div class="card mb-4">
  <div class="card-body">
    <h5 class="card-title">Страны: расход / доход / CPM</h5>
    <div class="small text-muted mb-2">Расход и клики — из Kadam API (`campaigns` + `custom-reports/data`). Доход по стране недоступен: MyBid считает деньги по тегу без разреза по гео. JS и лиды — из локального трекера.</div>
    <div class="table-responsive"><table class="table table-sm table-striped align-middle">
      <thead><tr><th>Страна</th><th>Клики Kadam</th><th>Расход Kadam</th><th>CPM расхода</th><th>Клики лок.</th><th>JS %</th><th>L1</th><th>L2–L5</th><th>CPM L1</th></tr></thead>
      <tbody>
      <?php if (!$kadCountryRows): ?><tr><td colspan="9" class="text-center text-muted">Нет данных Kadam</td></tr><?php endif; ?>
      <?php foreach ($kadCountryRows as $r):
          $cc = $RU_CC[$r['name']] ?? '??';
          $loc = $localByCc[$cc] ?? [];
          $n = (int)$r['clicks']; $sp = (float)$r['spend'];
          $l1 = (int)($loc['l1'] ?? 0);
      ?>
        <tr>
          <td><b><?php echo h($r['name']); ?></b> <span class="text-muted small"><?php echo h($cc); ?></span></td>
          <td><?php echo number_format($n); ?></td>
          <td><?php echo money($sp); ?></td>
          <td><?php echo cpm($sp, $n); ?></td>
          <td><?php echo number_format((int)($loc['clicks'] ?? 0)); ?></td>
          <td><?php echo $n ? number_format(num($loc['js'] ?? 0) / max(1, (int)($loc['clicks'] ?? 1)) * 100, 1, '.', ' ') : '0'; ?></td>
          <td><?php echo $l1; ?></td>
          <td><?php echo (int)($loc['l2'] ?? 0) + (int)($loc['l3'] ?? 0) + (int)($loc['l4'] ?? 0) + (int)($loc['l5'] ?? 0); ?></td>
          <td><?php echo cpm($l1, $n); ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </div>
</div>

<div class="card mb-4">
  <div class="card-body">
    <h5 class="card-title">Глубина паблишеров</h5>
    <div class="table-responsive"><table class="table table-sm table-striped">
      <thead><tr><th>Кликов на паблишер</th><th>Паблишеров</th><th>Кликов</th><th>Расход</th><th>Лидов L1</th></tr></thead>
      <tbody>
      <?php foreach ($depth as $k => $v): ?>
        <tr><td><?php echo h($k); ?></td><td><?php echo $v[0]; ?></td><td><?php echo $v[1]; ?></td><td><?php echo money($v[2]); ?></td><td><?php echo $v[3]; ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <div class="small text-muted">Всего паблишеров с кликами (локально): <?php echo count($allPubs); ?> · Kadam API площадок: <?php echo count($kadamRows); ?> · расход площадок Kadam: <?php echo money($kadamSpend); ?> · campaign Kadam: клики <?php echo number_format($kadClicks); ?>, расход <?php echo money($kadSpend); ?> · локально: клики <?php echo number_format($totalClicks); ?>, cost <?php echo money($totalSpend); ?></div>
  </div>
</div>

<div class="card mb-4">
  <div class="card-body">
    <h5 class="card-title">Паблишеры: локальная воронка + Kadam</h5>
    <div class="table-responsive"><table class="table table-sm table-striped align-middle">
      <thead><tr><th>macrosId</th><th>Клики</th><th>Расход</th><th>JS</th><th>L1</th><th>L2–L5</th><th>В ChS</th><th>Kadam показы</th><th>Kadam клики</th><th>Kadam расход</th><th>ROI Kadam</th></tr></thead>
      <tbody>
      <?php if (!$pubs): ?><tr><td colspan="11" class="text-center text-muted">Нет данных</td></tr><?php endif; ?>
      <?php foreach ($pubs as $r):
          $zone = (string)$r['pub'];
          $k = $kadamByZone[$zone] ?? [];
      ?>
        <tr>
          <td class="small"><?php echo h(substr($zone, 0, 22)); ?></td>
          <td><?php echo (int)$r['clicks']; ?></td>
          <td><?php echo money(num($r['spend'])); ?></td>
          <td><?php echo (int)$r['js']; ?></td>
          <td><?php echo (int)$r['l1']; ?></td>
          <td><?php echo (int)$r['l2'] + (int)$r['l3'] + (int)$r['l4'] + (int)$r['l5']; ?></td>
          <td><?php echo !empty($k['isInBlackList']) ? 'да' : '—'; ?></td>
          <td><?php echo number_format((int)num($k['views'] ?? 0)); ?></td>
          <td><?php echo number_format((int)num($k['clicks'] ?? 0)); ?></td>
          <td><?php echo money(num($k['spending'] ?? 0)); ?></td>
          <td><?php echo h((string)($k['ROI'] ?? '—')); ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </div>
</div>


<div class="card mb-4">
  <div class="card-body">
    <h5 class="card-title">Сайты MyBid (MCP, сведены вместе)</h5>
    <div class="small text-muted mb-2">Доход по всем тегам аккаунта через MCP `run_report`; строка fapa.cam — тег 474410. Итог внизу — сумма всех сайтов.</div>
    <div class="table-responsive"><table class="table table-sm table-striped">
      <thead><tr><th>Тег / сайт</th><th>ID</th><th>Доход</th></tr></thead>
      <tbody>
      <?php if (!$mybidTop): ?><tr><td colspan="3" class="text-center text-muted">Нет данных MCP</td></tr><?php endif; ?>
      <?php foreach ($mybidTop as $r): ?>
        <tr>
          <td><?php echo h((string)($r['tag_name'] ?? '—')); ?></td>
          <td><?php echo h((string)($r['tag_id'] ?? '—')); ?></td>
          <td><?php echo money((float)($r['money'] ?? 0)); ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr class="fw-bold"><td colspan="2">ВСЕ САЙТЫ</td><td><?php echo $allSitesRevenue === null ? 'н/д' : money($allSitesRevenue); ?></td></tr></tfoot>
    </table></div>
  </div>
</div>
