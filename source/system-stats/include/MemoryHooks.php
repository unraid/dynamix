<?PHP
/* This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License version 2,
 * as published by the Free Software Foundation.
 */
?>
<?
// Memory elements (ZFS cache, Docker, VM, ...) come from the same hook scripts the Dashboard uses.
// Each executable plugins/*/system/<name> script prints the bytes used by <name>.

// hook names, in the same order the Dashboard finds them
function mem_hooks() {
  $hooks = array_filter(glob('/usr/local/emhttp/plugins/*/system/*',GLOB_NOSORT),function($file){return is_file($file) && is_executable($file);});
  return array_values(array_map('basename',$hooks));
}
// stacking order of hook elements: ZFS cache directly below Cached, others in Dashboard order
function mem_order($hooks) {
  usort($hooks,function($a,$b){return ($b=='ZFS_cache')-($a=='ZFS_cache');});
  return $hooks;
}
function mem_label($hook) {
  return str_replace('_',' ',$hook);
}
// series names, listed from top to bottom of the stacked graph
function mem_series($hooks) {
  return array_merge(['Free','Cached'],array_map('mem_label',mem_order($hooks)),['System']);
}
// split memory into series values (all kB), Used and System are calculated as on the Dashboard
function mem_split($total,$free,$avail,$hooks,$values) {
  $used = max(0,$total-$avail);
  $data = [$free,max(0,$avail-$free)];
  foreach (mem_order($hooks) as $hook) {
    $kb = min(max(0,(int)($values[$hook]??0)),$used);
    $data[] = $kb;
    $used -= $kb;
  }
  $data[] = $used;
  return $data;
}
// current kB used per hook
function mem_values($hooks) {
  $values = [];
  foreach ($hooks as $hook) $values[$hook] = intdiv((int)exec(escapeshellarg(glob("/usr/local/emhttp/plugins/*/system/$hook")[0]).' 2>/dev/null'),1024);
  return $values;
}
function meminfo() {
  $info = [];
  foreach (@file('/proc/meminfo',FILE_IGNORE_NEW_LINES)?:[] as $line) {
    [$key,$val] = array_pad(preg_split('/:\s+/',$line),2,'0');
    $info[$key] = (int)$val;
  }
  return $info;
}
?>
