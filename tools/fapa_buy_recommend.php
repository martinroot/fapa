<?php
declare(strict_types=1);
/** Read-only verdict over the last 7 daily snapshots. */
$lines = @file('/var/log/fapa_traffic_snapshot.jsonl', FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) ?: [];
$rows = array_map('json_decode', array_slice($lines, -7));
$spend = 0.0; $rev = 0.0; $clicks = 0; $local = 0; $js = 0; $lead = 0;
foreach ($rows as $r) {
  if (!is_object($r)) continue;
  $spend += (float)($r->kadam_spend ?? 0); $rev += (float)($r->mybid_revenue ?? 0);
  $clicks += (int)($r->kadam_clicks ?? 0); $local += (int)($r->local_clicks ?? 0);
  $js += (int)($r->local_js ?? 0); $lead += (int)($r->local_lead1 ?? 0);
}
$roi = $spend > 0 ? ($rev-$spend)/$spend*100 : null;
$jsr = $local > 0 ? $js/$local*100 : 0;
$l1r = $local > 0 ? $lead/$local*100 : 0;
$verdict = ($clicks < 1000 || $rev < 0.01) ? 'NOT_ENOUGH_DATA'
  : (($roi !== null && $roi >= 0 && $jsr >= 70 && $l1r >= 1.5) ? 'SCALE_CAREFUL'
  : (($roi !== null && $roi < -30) || $jsr < 50 ? 'CUT' : 'HOLD'));
printf("days=%d clicks=%d spend=%.4f rev=%.4f roi=%s js=%.1f%% l1=%.2f%% verdict=%s\n",
  count($rows), $clicks, $spend, $rev, $roi===null?'n/a':number_format($roi,1), $jsr, $l1r, $verdict);
