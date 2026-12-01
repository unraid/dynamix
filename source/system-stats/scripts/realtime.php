<?PHP
/* Copyright 2026, Bergware International.
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License version 2,
 * as published by the Free Software Foundation.
 *
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 */

// Background collector for the real-time history. Started by scripts/history.
// It lives under the web root, so refuse to run as a web request.
if (PHP_SAPI!=='cli') {
  http_response_code(404);
  exit;
}

require_once __DIR__.'/../include/RealtimeStats.php';

function collectRealtimeStats() {
  $lines = [];
  exec('LC_ALL=C S_COLORS=never /usr/bin/sar -u -r -b -n DEV 2 1', $lines, $status);
  if ($status!==0) return null;

  // Use sar's column names so sysstat releases with different columns agree.
  $cpu = $ram = $hdd = null;
  $interfaces = $columns = [];
  foreach ($lines as $line) {
    if (!str_starts_with($line,'Average:')) continue;
    $fields = preg_split('/\s+/',trim(substr($line,8)));
    if (in_array($fields[0],['CPU','kbmemfree','tps','IFACE'],true)) {
      $columns = $fields;
      continue;
    }
    if (count($columns)!==count($fields)) continue;
    $values = array_combine($columns,$fields);

    if (($values['CPU']??'')==='all' && isset($values['%user'],$values['%nice'],$values['%system'])) {
      $cpu = [(float)$values['%user'],(float)$values['%nice'],(float)$values['%system']];
    } elseif (isset($values['kbmemfree'],$values['kbbuffers'],$values['kbcached'],$values['kbmemused'])) {
      $ram = [(int)$values['kbmemfree'],(int)$values['kbbuffers']+(int)$values['kbcached'],(int)$values['kbmemused']];
    } elseif (isset($values['bread/s'],$values['bwrtn/s'])) {
      $hdd = [(float)$values['bread/s'],(float)$values['bwrtn/s']];
    } elseif (isset($values['IFACE'],$values['rxkB/s'],$values['txkB/s']) && preg_match('/^(bond|eth)/',$values['IFACE'])) {
      $interfaces[$values['IFACE']] = [(float)$values['rxkB/s'],(float)$values['txkB/s']];
    }
  }
  if ($cpu===null || $ram===null || $hdd===null) return null;
  return [$cpu,$ram,$hdd,$interfaces];
}

if (!realtimeStatsEnabled()) exit;

umask(0022);
if (!is_dir(REALTIME_STATS_DIR) && !@mkdir(REALTIME_STATS_DIR,0755) && !is_dir(REALTIME_STATS_DIR)) exit(1);
$lock = fopen(REALTIME_STATS_DIR.'/collector.lock','c');
if (!$lock) exit(1);
if (!flock($lock,LOCK_EX|LOCK_NB)) exit;

$samples = realtimeStatsRead();
$temp = REALTIME_STATS_FILE.'.new';
$inode = fileinode(__FILE__);
while (true) {
  $sample = collectRealtimeStats();

  // Checked after sampling (which takes ~2s), right before writing:
  // stop when the plugin is upgraded or removed, or history is disabled.
  clearstatcache(true,__FILE__);
  if (@fileinode(__FILE__)!==$inode) break;
  if (!realtimeStatsEnabled()) {
    @unlink($temp);
    @unlink(REALTIME_STATS_FILE);
    break;
  }

  $now = realtimeStatsNow();
  $cutoff = $now-REALTIME_STATS_SECONDS*1000;
  $samples = array_values(array_filter($samples,fn($row) => $row[0]>$cutoff && $row[0]<$now));
  if ($sample!==null) $samples[] = [$now,...$sample];

  $json = json_encode($samples);
  if ($json!==false && file_put_contents($temp,$json)===strlen($json)) rename($temp,REALTIME_STATS_FILE);
  if ($sample===null) sleep(2);
}
