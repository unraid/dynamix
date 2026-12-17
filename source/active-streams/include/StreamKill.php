<?PHP
/* Copyright 2012-2023, Bergware International.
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
$pid = $_POST['pid']??'';
if (is_string($pid) && ctype_digit($pid) && $pid>1) {
  // only stop processes which belong to a stream
  $name = trim((string)@file_get_contents("/proc/$pid/comm"));
  if (preg_match('/^(smbd|plex)/i',$name)) exec("kill $pid");
}
?>
