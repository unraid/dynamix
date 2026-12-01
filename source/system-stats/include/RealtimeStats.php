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

// /run is tmpfs on Unraid. Both the collector and web requests use this cache.
const REALTIME_STATS_DIR = '/run/dynamix.system.stats';
const REALTIME_STATS_FILE = REALTIME_STATS_DIR.'/recent.json';
const REALTIME_STATS_CFG = '/boot/config/plugins/dynamix.system.stats/dynamix.system.stats.cfg';
const REALTIME_STATS_SECONDS = 7200;

// Real-time history is opt-in: enabled only when the user saved history="1".
function realtimeStatsEnabled() {
  $cfg = @parse_ini_file(REALTIME_STATS_CFG);
  return ($cfg['history']??'0')==='1';
}

function realtimeStatsNow() {
  return (int)(microtime(true)*1000);
}

function realtimeStatsRead() {
  $json = @file_get_contents(REALTIME_STATS_FILE);
  return $json===false ? [] : (json_decode($json,true) ?? []);
}

function realtimeStatsHistory($seconds, $since, $port) {
  $now = realtimeStatsNow();
  $cutoff = $now-min(max($seconds,1),REALTIME_STATS_SECONDS)*1000;
  if ($since>$now) $since = 0;
  $samples = [];
  $previous = max($cutoff,$since);
  foreach (realtimeStatsRead() as [$time,$cpu,$ram,$hdd,$interfaces]) {
    if ($time<=$previous || $time>$now) continue;
    // A null point breaks the graph across a missed sample, with room for jitter.
    if ($previous>$cutoff && $time-$previous>3000) {
      $samples[] = [intdiv($previous+$time,2),[null,null,null],[null,null,null],[null,null],[null,null]];
    }
    $samples[] = [$time,$cpu,$ram,$hdd,$interfaces[$port] ?? [null,null]];
    $previous = $time;
  }
  return ['now'=>$now,'cutoff'=>$cutoff,'samples'=>$samples];
}
