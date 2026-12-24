<?PHP
/* Copyright 2012-2023, Bergware International.
 * Copyright 2012, Andrew Hamer-Adams, http://www.pixeleyes.co.nz.
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License version 2,
 * as published by the Free Software Foundation.
 *
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 */
?>
<?
$plugin = 'dynamix.system.stats';
$docroot = $docroot ?? $_SERVER['DOCUMENT_ROOT'] ?: '/usr/local/emhttp';

// add translations
$_SERVER['REQUEST_URI'] = 'stats';
require_once "$docroot/webGui/include/Translations.php";
require_once "$docroot/webGui/include/Helpers.php";
require_once "$docroot/plugins/$plugin/include/MemoryHooks.php";

// realtime samples are kept in RAM for the longest realtime window (2 hours),
// so a page (re)load starts with the detailed samples instead of the per minute history
define('RTS_BUFFER','/run/dynamix.system.stats/realtime');
define('RTS_KEEP',7200);
define('RTS_STEP',4); // seconds, samples further apart than 2.5 steps are shown as a gap

// line format: <epoch.ms> <port> <rts output>
function rts_save($time,$port,$sample) {
  if (!is_dir(dirname(RTS_BUFFER)) && !@mkdir(dirname(RTS_BUFFER),0755,true)) return;
  if (!$fp = @fopen(RTS_BUFFER,'c+')) return;
  if (flock($fp,LOCK_EX)) {
    $size = fstat($fp)['size'];
    // several open pages: keep at most one sample per second
    fseek($fp,max(0,$size-2048));
    $tail = explode("\n",trim(stream_get_contents($fp)));
    if ($time-(float)end($tail)>=1) {
      $line = sprintf('%.3f',$time).' '.(preg_replace('/\s+/','',$port)?:'-')." $sample\n";
      rewind($fp);
      if ((float)fgets($fp)<$time-RTS_KEEP-600) {
        // every 10 minutes, drop samples older than the longest realtime window
        rewind($fp);
        $keep = array_filter(explode("\n",stream_get_contents($fp)),function($old) use($time){return (float)$old>=$time-RTS_KEEP;});
        ftruncate($fp,0);
        rewind($fp);
        fwrite($fp,($keep ? implode("\n",$keep)."\n" : '').$line);
      } else {
        fseek($fp,0,SEEK_END);
        fwrite($fp,$line);
      }
      fflush($fp);
    }
    flock($fp,LOCK_UN);
  }
  fclose($fp);
}
// kept samples since <start>, split into fields: [0] time, [1] port, [2-11] rts values, [12+] memory pairs
function rts_load($start) {
  $rows = [];
  if (!$fp = @fopen(RTS_BUFFER,'r')) return $rows;
  if (flock($fp,LOCK_SH)) {
    while (($line = fgets($fp))!==false) {
      $field = explode(' ',trim($line));
      if (count($field)>=12 && (float)$field[0]>=$start) $rows[] = $field;
    }
    flock($fp,LOCK_UN);
  }
  fclose($fp);
  return $rows;
}

function bar_color($val) {
  global $display;
  $critical = $display['critical']??0;
  $warning = $display['warning']??0;
  if ($val>=$critical && $critical>0) return "redbar";
  if ($val>=$warning && $warning>0) return "orangebar";
  return "greenbar";
}

// only accept names which are valid for a network interface
$port = $_POST['port']??'';
if (!is_string($port) || !preg_match('/^[A-Za-z0-9_.:@-]+$/D',$port)) $port = '';

switch ($_POST['cmd']??'') {
case 'sum':
  $plugin = $_POST['plugin']??'';
  $normal = ($_POST['startMode']??'')=='Normal';
  $disks = parse_ini_file("state/disks.ini",true) ?: [];
  extract(parse_plugin_cfg('dynamix',true));
  $arraysize = $arrayfree = 0;
  foreach ($disks as $disk) {
    if (($disk['type']??'')!='Data' || ($disk['fsStatus']??'')!='Mounted') continue;
    $size = !empty($disk['fsSize']) ? (float)$disk['fsSize'] : (float)($disk['size']??0);
    if ($size<=0) continue;
    $arraysize += $size*1024;
    $arrayfree += (float)($disk['fsFree']??0)*1024;
  }
  $arrayused = max(0,$arraysize-$arrayfree);
  $freepercent = $normal && $arraysize>0 ? min(100,max(0,(int)round(100*$arrayfree/$arraysize))) : 100;
  $arraypercent = 100-$freepercent;
  $data = [];
  $data[] = "mybar ".bar_color($arraypercent)." align-left";
  $data[] = "$arraypercent%";
  $data[] = "mybar ".bar_color($arraypercent)." inside";
  $data[] = "<strong>".my_scale($arrayused,$unit,null,-1)." $unit <img src='/plugins/$plugin/images/arrow.png' style='margin-top:-3px'> $arraypercent%</strong><br><small>"._('Total Space Used')."</small>";
  $data[] = "<strong>".my_scale($arrayfree,$unit,null,-1)." $unit <img src='/plugins/$plugin/images/arrow.png' style='margin-top:-3px'> $freepercent%</strong><br><small>"._('Available for Data')."</small>";
  echo implode(';',$data);
  exit;
case 'sys':
  $normal = ($_POST['startMode']??'')=='Normal';
  $pools = explode(',',$_POST['pools']??'');
  $series = $normal ? ['Critical','Warning','Normal'] : ['Critical','Warning','Normal','Maintenance'];
  $disks = parse_ini_file("state/disks.ini", true) ?: []; $var = [];
  require_once 'webGui/include/CustomMerge.php';
  extract(parse_plugin_cfg("dynamix",true));
  $output = [];
  $json = [];
  foreach ($disks as $disk) {
    if (($disk['fsStatus']??'')!='Mounted') continue;
    $size = 0;
    switch ($disk['type']??'') {
    case 'Data':
    case 'Flash':
      $size = !empty($disk['fsSize']) ? (float)$disk['fsSize'] : (float)($disk['size']??0);
    break;
    case 'Cache':
      if (in_array($disk['name']??'',$pools)) $size = !empty($disk['fsSize']) ? (float)$disk['fsSize'] : (float)($disk['size']??0);
    break;}
    if ($size>0) {
      if ($normal) {
        $free = (float)($disk['fsFree']??0);
        $percent = max(0,min(100,100-(int)round(100*$free/$size)));
        $critical = !empty($disk['critical']) ? $disk['critical'] : $display['critical'] ?? 0;
        $warning = !empty($disk['warning']) ? $disk['warning'] : $display['warning'] ?? 0;
        $point[0] = $critical>0 ? $percent-$critical : 0;
        $point[1] = $warning>0 ? $percent-$warning : 0;
        if ($point[0]>0) {$point[1] = $warning>0 ? $critical-$warning : 0;} else {$point[0] = 0;}
        if ($point[1]>0) {$point[2] = $warning;} else {$point[2] = $warning>0 ? $percent : $percent-$point[0]; $point[1] = 0;}
        if ($warning>=$critical && $critical>0 && $point[2]>$warning) $point[2] = $critical;
      } else {
        $point[0] = 0;
        $point[1] = 0;
        $point[2] = 0;
        $point[3] = 100;
      }
      $i = 0;
      foreach ($series as $label) $output[$label][] = $point[$i++];
    }
  }
  foreach ($series as $label) $json[] = '"'.$label.'":['.implode(',', $output[$label]??[]).']';
  echo '{'.implode(',', $json).'}';
  exit;
case 'rts':
  $time = microtime(true);
  $nl  = '"\n"';
  $cpu = '$2=="all"';
  $hdd = '$2=="tps"';
  $ram = '$2=="kbmemfree"';
  $com = '$2=="'.($port).'"';
  // network values default to 0 when the port is not found, so the values after them keep their position
  exec("sar 1 1 -u -b -r -n DEV|grep -a '^A'|tr -d '\\0'|awk 'BEGIN{x=y=0}; $cpu {u=$3;n=$4;s=$5;}; $hdd {getline;r=$6;w=$7;}; $ram {getline;f=$2;c=$6+$7;d=$4;}; $com {x=$5;y=$6;} END{print u,n,s{$nl}r,w{$nl}f,c,d{$nl}x,y}'",$data);
  // append memory series values (kB) as name=value pairs, spaces in names replaced by '_'
  $hooks = mem_hooks();
  $info = meminfo();
  $mem = mem_split($info['MemTotal']??0,$info['MemFree']??0,$info['MemAvailable']??0,$hooks,mem_values($hooks));
  $pairs = array_map(function($name,$kb){return str_replace(' ','_',$name)."=$kb";},mem_series($hooks),$mem);
  $sample = implode(' ', $data).' '.implode(' ', $pairs);
  echo $sample;
  rts_save($time,$port,$sample);
  exit;
case 'cpu':
  $series = ['User','Nice','System'];
  $data = '$5,$6,$7';
  $case = '';
  $mask = ' && $5<=100 && $6<=100 && $7<=100';
  break;
case 'ram':
  // realtime: hide elements currently using no memory (history views decide on logged usage, see below)
  $hooks = mem_hooks();
  $shown = array_keys(array_filter(mem_values($hooks)));
  $series = mem_series($shown);
  $data = '$4,$5';
  $case = '-- -r';
  $mask = ' && $4<100000000000 && $5<100000000000';
  break;
case 'com':
  $series = ['Receive','Transmit'];
  $data = '$7,$8';
  $case = '-- -n DEV';
  $mask = ' && $4=="'.($port).'" && $7<100000000000 && $8<100000000000';
  break;
case 'hdd':
  $series = ['Read','Write'];
  $data = '$8,$9';
  $case = '-- -b';
  $mask = ' && $8<100000000000 && $9<100000000000';
  break;
}
$input = [];
$output = [];
$json = [];
$select = [1=>60, 2=>120, 3=>300, 7=>600, 14=>1200, 21=>1800, 31=>3600, 3653=>7200];
$logs = glob('/var/sa/sa[0-9][0-9]',GLOB_NOSORT);
$days = count($logs);
$graph = $_POST['graph']??0;
// realtime view: prefill the sliding window with the last <seconds> of recorded (per minute) samples
$seconds = $graph==0 ? min(max((int)($_POST['seconds']??0),0),86400) : 0;
if ($graph>0 || $seconds>0) {
  if ($graph>0) {
    $start = (floor(time()/86400)-$graph)*86400;
    $interval = $select[$graph];
    if ($days<=28) {
      foreach ($select as $index => $period) {
        if ($index>$days) break;
        $interval = $period;
        if ($index==$graph) break;
      }
    }
  } else {
    $start = time()-$seconds;
    $interval = 60;
  }
  $valid = '$2~/^[0-9]/ && $3>='.$start.$mask;
  usort($logs, function($a,$b){return filemtime($a)-filemtime($b);});
  $buffer = $seconds>0 ? rts_load($start) : [];
  // memory element samples logged by sa1, indexed by minute
  $mem = [];
  if (isset($hooks)) {
    // history views only show elements with logged usage in the selected period,
    // the realtime prefill also keeps elements currently in use
    if ($graph>0) $shown = [];
    foreach (glob('/var/sa/mem[0-9][0-9]',GLOB_NOSORT) as $log) {
      if (filemtime($log)<$start) continue;
      foreach (file($log,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $line) {
        $field = explode(' ',$line);
        $time = (int)array_shift($field);
        if ($time<$start) continue;
        $values = [];
        foreach ($field as $pair) {[$key,$val] = array_pad(explode('=',$pair),2,0); $values[$key] = (int)$val;}
        $mem[intdiv($time,60)] = $values;
        foreach ($values as $key => $val) if ($val>0 && !in_array($key,$shown)) $shown[] = $key;
      }
    }
    foreach ($buffer as $field) foreach (array_slice($field,12) as $pair) {
      [$key,$val] = array_pad(explode('=',$pair),2,0);
      if ($val>0 && !in_array($key,['Free','Cached','System']) && !in_array($key,$shown)) $shown[] = $key;
    }
    // current hooks first (Dashboard order), then logged elements whose hook is no longer active
    $hooks = array_values(array_unique(array_merge(array_intersect($hooks,$shown),$shown)));
    $series = mem_series($hooks);
    $total = meminfo()['MemTotal']??0;
  }
  foreach ($logs as $log) {
    if ($graph>0 ? $days<=$graph : filemtime($log)>=$start) exec("sadf -d -U $interval $log $case|awk -F';' '$valid {print $3,$data}'",$input);
    $days--;
  }
  sort($input);
  // rows of [time (ms), seconds between samples, series values]
  $rows = [];
  foreach ($input as $row) {
    $field = explode(' ', $row);
    $values = array_slice($field,1);
    if (isset($hooks)) {
      // [free,available] -> series values
      $m = intdiv((int)$field[0],60);
      $values = mem_split($total,(int)$field[1],(int)$field[2],$hooks,$mem[$m] ?? $mem[$m-1] ?? $mem[$m+1] ?? []);
    }
    $rows[] = [$field[0]*1000,$interval,$values];
  }
  // realtime: where kept realtime samples exist, use them instead of the per minute samples
  $detail = [];
  foreach ($buffer as $field) {
    switch ($_POST['cmd']) {
    case 'cpu': $values = array_slice($field,2,3); break;
    case 'hdd': $values = array_slice($field,5,2); break;
    case 'com':
      if ($field[1]!=(preg_replace('/\s+/','',$port)?:'-')) continue 2;
      $values = array_slice($field,10,2);
      break;
    case 'ram':
      // match name=value pairs to series, elements without a series are counted as System
      $kb = [];
      foreach (array_slice($field,12) as $pair) {[$key,$val] = array_pad(explode('=',$pair),2,0); $kb[$key] = (int)$val;}
      $values = [];
      foreach ($series as $label) {$key = str_replace(' ','_',$label); $values[] = $kb[$key]??0; unset($kb[$key]);}
      $values[count($values)-1] += array_sum($kb);
      break;
    default: continue 2;
    }
    $detail[] = [(int)round($field[0]*1000),RTS_STEP,$values];
  }
  if ($detail) {
    $spans = [];
    foreach ($detail as [$time]) {
      if ($spans && $time-$spans[count($spans)-1][1] <= 2.5*RTS_STEP*1000) $spans[count($spans)-1][1] = $time; else $spans[] = [$time,$time];
    }
    $rows = array_filter($rows,function($row) use($spans){foreach ($spans as [$from,$to]) if ($row[0]>=$from && $row[0]<=$to) return false; return true;});
    $rows = array_merge($rows,$detail);
    usort($rows,function($a,$b){return $a[0]<=>$b[0];});
  }
  $last = null;
  foreach ($rows as [$timestamp,$step,$values]) {
    // samples missing (system down, not collecting or no page open): add an empty point, so the graph shows a gap
    if ($last && $timestamp-$last[0] > 2.5*max($last[1],$step)*1000) foreach ($series as $label) $output[$label][] = "[".($last[0]+$last[1]*1000).",null]";
    $last = [$timestamp,$step];
    $i = 0;
    foreach ($series as $label) {$value = $values[$i++]??0; $output[$label][] = "[$timestamp,".(is_numeric($value) ? $value : 0)."]";}
  }
}
if (empty($output)) foreach ($series as $label) $output[$label][] = "";
foreach ($series as $label) $json[] = '"'.$label.'":['.implode(',', $output[$label]).']';
echo '{'.implode(',', $json).'}';
?>
