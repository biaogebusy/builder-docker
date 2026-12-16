<?php

/** Negative cases must fail even after the artifact's manifest hash is recomputed. */
define('XINSHI_BASELINE_FUNCTIONS_ONLY', TRUE);
require __DIR__ . '/check-baseline.php';
$root = dirname(__DIR__);
$sql = gzdecode(file_get_contents($argv[1] ?? "$root/private/baseline/drupal-base.gz"));
$manifest = json_decode(file_get_contents($argv[2] ?? "$root/private/baseline/baseline-manifest.json"), TRUE);
$seedFile = $argv[3] ?? "$root/init.d/baseline.json";
$columns = [];
foreach (baselineStatements($sql) as $statement) if (preg_match('/^CREATE TABLE `([^`]+)`\s*\((.*)\)\s*ENGINE=/s', $statement, $m)) {
  preg_match_all('/(?:^|\n)\s*`([^`]+)`\s/', $m[2], $fields); $columns[$m[1]] = $fields[1];
}
function mutate(string $sql, array $columns, string $table, callable $change): string {
  return implode(";\n", array_map(function ($statement) use ($columns, $table, $change) {
    if (!preg_match('/^INSERT INTO `' . $table . '` VALUES\s*(.*)$/s', $statement, $match)) return $statement;
    $rows = baselineRows($match[1]);
    foreach ($rows as &$values) {
      $row = array_combine($columns[$table], $values); $change($row); $values = array_values($row);
    }
    return 'INSERT INTO `' . $table . '` VALUES ' . implode(',', array_map(fn($r) => '(' . implode(',',
      array_map(fn($v) => $v === NULL ? 'NULL' : ($v === '' ? "''" : '0x' . bin2hex((string) $v)), $r)) . ')', $rows));
  }, baselineStatements($sql))) . ";\n";
}
$cases = [
  'runtime sessions' => $sql . "\nINSERT INTO `sessions` VALUES ('leak');\n",
  'SQL procedure' => $sql . "\nCREATE PROCEDURE bad() SELECT 1;\n",
  'executable SQL comment' => $sql . "\n/*!99999 DELETE FROM users */;\n",
  'password hash' => mutate($sql, $columns, 'users_field_data', function (&$r) { if ($r['uid'] === '1') $r['pass'] = 'synthetic-password-hash'; }),
  'real user identity' => mutate($sql, $columns, 'users_field_data', function (&$r) { if ($r['uid'] === '1') $r['name'] = 'another-user'; }),
  'real email' => mutate($sql, $columns, 'users_field_data', function (&$r) { if ($r['uid'] === '1') $r['mail'] = 'synthetic@private.company'; }),
  'client secret' => mutate($sql, $columns, 'consumer_field_data', function (&$r) { $r['secret'] = 'synthetic-client-secret'; }),
  'disabled PKCE' => mutate($sql, $columns, 'consumer_field_data', function (&$r) { $r['pkce'] = '0'; }),
  'runtime key-value' => mutate($sql, $columns, 'key_value', function (&$r) { $r['collection'] = 'runtime.credentials'; }),
  'non-seed content' => mutate($sql, $columns, 'node__body', function (&$r) { $r['body_value'] = '{"private_data":"synthetic"}'; }),
  'unexpected alias' => mutate($sql, $columns, 'path_alias', function (&$r) { $r['alias'] = '/private-customer'; }),
  'anonymous administrator' => mutate($sql, $columns, 'config', function (&$r) {
    if ($r['name'] === 'user.role.anonymous') { $v = unserialize($r['data'], ['allowed_classes' => FALSE]); $v['is_admin'] = TRUE; $r['data'] = serialize($v); }
  }),
  'configuration credential' => mutate($sql, $columns, 'config', function (&$r) {
    if ($r['name'] === 'xinshi_api.settings') { $v = unserialize($r['data'], ['allowed_classes' => FALSE]); $v['smtp_password'] = 'synthetic-secret'; $r['data'] = serialize($v); }
  }),
];
$directory = sys_get_temp_dir() . '/baseline-tests-' . bin2hex(random_bytes(6)); mkdir($directory, 0700);
try {
  foreach ($cases as $name => $candidate) {
    file_put_contents("$directory/dump.gz", gzencode($candidate));
    $m = $manifest; $m['sha256'] = hash_file('sha256', "$directory/dump.gz"); $m['sql_sha256'] = hash('sha256', $candidate);
    file_put_contents("$directory/manifest.json", json_encode($m));
    $command = [PHP_BINARY, __DIR__ . '/check-baseline.php', "$directory/dump.gz", $seedFile, "$directory/manifest.json"];
    $process = proc_open($command, [1 => ['file', "$directory/output", 'w'], 2 => ['file', "$directory/error", 'w']], $pipes);
    if (proc_close($process) === 0) throw new RuntimeException("Unsafe candidate accepted: $name");
  }
  foreach (['plain SQL' => $sql, 'truncated gzip' => substr(gzencode($sql), 0, -10)] as $name => $bytes) {
    file_put_contents("$directory/dump.gz", $bytes);
    $process = proc_open([PHP_BINARY, __DIR__ . '/check-baseline.php', "$directory/dump.gz", $seedFile],
      [1 => ['file', "$directory/output", 'w'], 2 => ['file', "$directory/error", 'w']], $pipes);
    if (proc_close($process) === 0) throw new RuntimeException("Invalid gzip accepted: $name");
  }
  echo count($cases) + 2 . " baseline rejection cases passed.\n";
}
finally { foreach (glob("$directory/*") as $file) unlink($file); rmdir($directory); }
