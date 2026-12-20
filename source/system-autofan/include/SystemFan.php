<?PHP
/* Copyright 2012-2023, Bergware International.
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License version 2,
 * as published by the Free Software Foundation.
 *
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 *
 * Plugin development contribution by gfjardim
 *
 * Version log:
 * Version 1.6   Modified by InfinityMod - added multifan support
 */
?>
<?
$plugin = 'dynamix.system.autofan';
$docroot = $docroot ?? $_SERVER['DOCUMENT_ROOT'] ?: '/usr/local/emhttp';

function scan_dir($dir) {
  $out = [];
  foreach (array_diff(scandir($dir), ['.','..']) as $f) $out[] = realpath($dir).'/'.$f;
  return $out;
}
function list_fan() {
  $out = [];
  exec("find /sys/devices -type f -iname 'fan[0-9]_input' -exec dirname \"{}\" +|uniq", $chips);
  foreach ($chips as $chip) {
    $name = is_file("$chip/name") ? file_get_contents("$chip/name") : false;
    if ($name) foreach (preg_grep("/fan\d+_input/", scan_dir($chip)) as $fan) $out[] = ['chip'=>$name, 'name'=>basename($fan), 'sensor'=>$fan , 'rpm'=>file_get_contents($fan)];
  }
  return $out;
}

function sensor($path,$name) {
  // only accept existing sensor files of the system
  $path = is_string($path) && strpos($path,"\0")===false ? realpath($path) : false;
  return $path && is_file($path) && preg_match("#^/sys/devices/(.+/)?$name$#D",$path) ? $path : '';
}

switch ($_POST['op']??'') {
case 'detect':
  $pwm = sensor($_POST['pwm']??'','pwm\d+');
  if ($pwm) {
    $default_method = file_get_contents($pwm."_enable");
    $default_rpm    = file_get_contents($pwm);
    file_put_contents($pwm."_enable", "1");
    file_put_contents($pwm, "150");
    sleep(3);
    $init_fans = list_fan();
    file_put_contents($pwm, "255");
    sleep(3);
    $final_fans = list_fan();
    file_put_contents($pwm, $default_rpm);
    file_put_contents($pwm."_enable", $default_method);
    // the fan is normally on the same controller, so a speed change elsewhere can not be picked by mistake
    // only when nothing responds there, look at the fans of other controllers
    // a rise of 15 RPM or less can be noise, it is only accepted on the selected controller when no fan shows a clear rise
    $rpm = array_column($init_fans,'rpm','sensor');
    foreach ([[true,15],[false,15],[true,0]] as [$same,$most]) {
      $found = '';
      foreach ($final_fans as $fan) {
        if ((dirname($fan['sensor'])==dirname($pwm))!=$same || !isset($rpm[$fan['sensor']])) continue;
        $rise = (int)$fan['rpm'] - (int)$rpm[$fan['sensor']];
        if ($rise>$most) {$most = $rise; $found = $fan['sensor'];}
      }
      if ($found) {echo $found; break;}
    }
  }
  break;
case 'pwm':
  $pwm = sensor($_POST['pwm']??'','pwm\d+');
  $fan = sensor($_POST['fan']??'','fan\d+_input');
  if ($pwm && $fan) {
    $autofan = "$docroot/plugins/$plugin/scripts/rc.autofan";
    exec("$autofan stop >/dev/null");
    $fan_min = preg_replace('/_input$/','_min',$fan);
    $default_method = file_get_contents($pwm."_enable");
    $default_pwm = file_get_contents($pwm);
    $default_fan_min = file_get_contents($fan_min);
    file_put_contents($pwm."_enable", "1");
    file_put_contents($fan_min, "0");
    file_put_contents($pwm, "0");
    sleep(5);
    $min_rpm = file_get_contents($fan);
    foreach (range(0, 20) as $i) {
      $val=$i*5;
      file_put_contents($pwm, $val);
      sleep(2);
      if ((file_get_contents($fan) - $min_rpm) > 15) {
        # Debounce
        for ($i=0; $i <= 10; $i++) if (file_get_contents($fan) == 0) {$is_lowest = false; break;} else {$is_lowest = true; sleep(1);};
        if ($is_lowest) {echo $val; break;}
      }
    }
    file_put_contents($pwm, $default_pwm);
    file_put_contents($fan_min, $default_fan_min);
    file_put_contents($pwm."_enable", $default_method);
    exec("$autofan start >/dev/null");
  }
  break;
}
?>
