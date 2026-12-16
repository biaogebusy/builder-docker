<?php

/** Rejects runtime data and credentials before an installation dump is published or imported. */

function baselineFail(string $message): never { throw new RuntimeException($message); }
function baselineStrings(mixed $value, string $path = ''): void {
  if (is_array($value) || is_object($value)) {
    foreach ((array) $value as $key => $item) {
      $name = preg_replace('/[^a-z0-9]/', '', strtolower((string) $key));
      if (in_array($name, ['password', 'pass', 'secret', 'token', 'apikey', 'accesskey', 'accesskeyid', 'accesskeysecret', 'clientsecret', 'appsecret', 'privatekey', 'smtppassword', 'authorization'], TRUE) &&
          is_string($item) && $item !== '') baselineFail('Credential field: ' . $path . '.' . $name);
      baselineStrings($item, $path . '.' . $name);
    }
    return;
  }
  if (!is_string($value)) return;
  if (preg_match('/^[\[{]/', $value)) {
    $json = json_decode($value, TRUE);
    if (is_array($json)) { baselineStrings($json, $path); return; }
  }
  if (!str_starts_with($path, 'key_value.') && !preg_match('/^[a-f0-9-]{32,128}$/i', $value) &&
      preg_match('/(?<!\d)1[3-9]\d{9}(?!\d)/', $value)) baselineFail('Non-synthetic phone number: ' . $path);
  if (preg_match('/-----BEGIN (?:[A-Z ]*PRIVATE KEY)|\bLTAI[A-Za-z0-9]{12,}|\b(?:ghp_|github_pat_)[A-Za-z0-9_]+|\bsk-[A-Za-z0-9_-]{20,}/', $value)) baselineFail('Credential marker: ' . $path);
  if (preg_match('~[?&](?:access_token|token|api_key|secret|signature|authorization)=[^&#\s"\'<>]+|/user/reset/\d+/\d+/[A-Za-z0-9_-]+~i', $value)) baselineFail('Credential URL: ' . $path);
  if (preg_match_all('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $value, $emails)) {
    foreach ($emails[0] as $email) if (!preg_match('/@(?:[^@]+\.)?(?:test|invalid|example\.com|example\.org)$/i', $email)) baselineFail('Non-synthetic email: ' . $path);
  }
}
function baselineStatements(string $sql): array {
  $out = []; $buffer = ''; $quote = NULL; $size = strlen($sql);
  for ($i = 0; $i < $size; $i++) {
    $c = $sql[$i];
    if ($quote !== NULL) {
      $buffer .= $c;
      if ($c === '\\' && $quote === "'" && $i + 1 < $size) { $buffer .= $sql[++$i]; continue; }
      if ($c === $quote) $quote = NULL;
      continue;
    }
    if ($c === "'" || $c === '`') { $quote = $c; $buffer .= $c; continue; }
    if ($c === '/' && ($sql[$i + 1] ?? '') === '*') {
      $end = strpos($sql, '*/', $i + 2); if ($end === FALSE) baselineFail('Unclosed SQL comment');
      $comment = substr($sql, $i + 2, $end - $i - 2);
      if (preg_match('/^(?:M)?!\d*\s*(.*)$/s', $comment, $match)) {
        $command = trim($match[1]);
        if (str_contains($command, 'enable the sandbox mode')) { $i = $end + 1; continue; }
        if (!str_starts_with($command, 'SET ')) baselineFail('Executable SQL comment');
        $buffer .= $command;
      }
      $i = $end + 1; continue;
    }
    if ($c === '-' && substr($sql, $i, 3) === '-- ') {
      $end = strpos($sql, "\n", $i); $i = $end === FALSE ? $size : $end; continue;
    }
    if ($c === ';') { if (trim($buffer) !== '') $out[] = trim($buffer); $buffer = ''; }
    else $buffer .= $c;
  }
  if ($quote !== NULL || trim($buffer) !== '') baselineFail('Incomplete SQL statement');
  return $out;
}
function baselineRows(string $values): array {
  $rows = []; $length = strlen($values); $i = 0;
  while ($i < $length) {
    while ($i < $length && ctype_space($values[$i])) $i++;
    if (($values[$i++] ?? '') !== '(') baselineFail('Invalid INSERT tuple');
    $row = [];
    while (TRUE) {
      while ($i < $length && ctype_space($values[$i])) $i++;
      if (($values[$i] ?? '') === "'") {
        $value = ''; $i++;
        while ($i < $length) {
          $c = $values[$i++]; if ($c === "'") break;
          if ($c === '\\') { $c = $values[$i++] ?? ''; $c = ['0' => "\0", 'n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'Z' => "\x1a"][$c] ?? $c; }
          $value .= $c;
        }
      }
      elseif (preg_match('/\G(0x[0-9a-f]+|NULL|[-+]?\d+(?:\.\d+)?)/i', $values, $m, 0, $i)) {
        $i += strlen($m[0]); $value = strcasecmp($m[0], 'NULL') === 0 ? NULL : (str_starts_with(strtolower($m[0]), '0x') ? hex2bin(substr($m[0], 2)) : $m[0]);
      }
      else baselineFail('Unsupported INSERT value');
      $row[] = $value;
      while ($i < $length && ctype_space($values[$i])) $i++;
      $next = $values[$i++] ?? '';
      if ($next === ')') break;
      if ($next !== ',') baselineFail('Invalid INSERT separator');
    }
    $rows[] = $row;
    while ($i < $length && ctype_space($values[$i])) $i++;
    if ($i < $length && $values[$i++] !== ',') baselineFail('Invalid tuple separator');
  }
  return $rows;
}

function baselineReadSeed(string $file): object {
  $seed = json_decode(file_get_contents($file), FALSE, 512, JSON_THROW_ON_ERROR);
  if (!is_object($seed) || ($seed->version ?? NULL) !== 1) baselineFail('Unsupported seed version');
  foreach (['core', 'builder', 'branding'] as $key) if (!is_object($seed->$key ?? NULL)) baselineFail('Missing public configuration: ' . $key);
  if (!is_array($seed->pages ?? NULL) || array_column($seed->pages, 'alias') !== ['/', '/builder/default-page']) baselineFail('Only the default example pages may be exported');
  foreach ($seed->pages as $page) if (!is_string($page->title ?? NULL) || !is_object($page->content ?? NULL) || !is_array($page->content->body ?? NULL)) baselineFail('Invalid example page');
  if (!is_array($seed->components ?? NULL) || count($seed->components) < 1 || count($seed->components) > 2000) baselineFail('Invalid component catalog size');
  $terms = $seed->taxonomy ?? [(object) ['id' => 1, 'parent' => 0, 'label' => '基础组件', 'icon' => 'widgets'], (object) ['id' => 2, 'parent' => 1, 'label' => '基础', 'icon' => 'widgets']];
  if (!is_array($terms) || count($terms) < 1 || count($terms) > 2000) baselineFail('Invalid component taxonomy');
  $parents = [];
  foreach ($terms as $term) {
    $id = (int) ($term->id ?? 0);
    if ($id < 1 || isset($parents[$id]) || !is_string($term->label ?? NULL) || $term->label === '' || !is_string($term->icon ?? NULL)) baselineFail('Invalid taxonomy term');
    $parents[$id] = (int) ($term->parent ?? 0);
  }
  foreach ($parents as $id => $parent) {
    $seen = [$id => TRUE];
    while ($parent !== 0) {
      if (!isset($parents[$parent]) || isset($seen[$parent])) baselineFail('Invalid taxonomy parent graph');
      $seen[$parent] = TRUE; $parent = $parents[$parent];
    }
  }
  foreach ($seed->components as $component) {
    if (!is_string($component->label ?? NULL) || $component->label === '' || !is_string($component->icon ?? NULL) || !is_object($component->content ?? NULL)) baselineFail('Invalid component definition');
    $categories = $component->categories ?? [2];
    if (!is_array($categories) || !$categories || count(array_unique($categories)) !== count($categories)) baselineFail('Invalid component categories');
    foreach ($categories as $category) if (!isset($parents[(int) $category])) baselineFail('Unknown component category');
  }
  if (!empty($seed->core->amap->key)) baselineFail('Map key must be configured per instance');
  baselineStrings($seed, 'seed');
  return $seed;
}

if (defined('XINSHI_BASELINE_FUNCTIONS_ONLY')) return;

try {
  [$script, $file, $seedFile] = $argv + [NULL, NULL, NULL];
  if (!$file || !$seedFile) baselineFail('Usage: check-baseline.php DUMP.gz baseline.json [manifest.json]');
  $payloads = baselineReadSeed($seedFile);
  $seed = json_decode(file_get_contents($seedFile), TRUE, 512, JSON_THROW_ON_ERROR);
  if (filesize($file) > 2000000) baselineFail('Compressed baseline exceeds size budget');
  $compressed = file_get_contents($file);
  if (!str_starts_with($compressed, "\x1f\x8b")) baselineFail('Expected a gzip artifact');
  $sql = @gzdecode($compressed, 10000000);
  if ($sql === FALSE) baselineFail('Invalid, truncated or oversized gzip artifact');
  $keep = ['config', 'key_value', 'users', 'users_field_data', 'user__roles', 'node', 'node_field_data',
    'node_revision', 'node_field_revision', 'node__body', 'node_revision__body', 'path_alias', 'path_alias_revision',
    'consumer', 'consumer_field_data', 'consumer__grant_types', 'consumer__authorization_code_scopes',
    'taxonomy_term_data', 'taxonomy_term_field_data', 'taxonomy_term_revision', 'taxonomy_term_field_revision',
    'taxonomy_term__parent', 'taxonomy_term_revision__parent', 'taxonomy_term__icon', 'taxonomy_term_revision__icon',
    'node__category', 'node_revision__category', 'node__icon', 'node_revision__icon', 'node__mark', 'node_revision__mark'];
  $columns = []; $data = [];
  $expected = [$payloads->core, $payloads->builder, $payloads->branding, ...array_map(fn($p) => $p->content, $payloads->pages), ...array_map(fn($p) => $p->content, $payloads->components)];
  foreach (baselineStatements($sql) as $statement) {
    if (preg_match('/^CREATE TABLE `([a-z0-9_]+)`\s*\((.*)\)\s*ENGINE=/s', $statement, $m)) {
      if (preg_match('/\b(?:SELECT|TRIGGER|PROCEDURE|FUNCTION|EVENT|DIRECTORY|OUTFILE|INFILE)\b/i',
          preg_replace("/`[^`]*`|'[^']*'/s", '', $statement))) baselineFail('Unsafe table definition');
      preg_match_all('/(?:^|\n)\s*`([^`]+)`\s/', $m[2], $fields); $columns[$m[1]] = $fields[1]; continue;
    }
    if ($statement === 'COMMIT') continue;
    if (preg_match('/^DROP TABLE IF EXISTS `[a-z0-9_]+`$/', $statement)) continue;
    if (preg_match('/^SET (?:NAMES [a-z0-9_]+(?: COLLATE [a-z0-9_]+)?|(?:[a-z0-9_@.]+\s*=\s*(?:@@?[a-z0-9_.]+|(?:utf8mb4|utf8mb3|utf8|latin1|binary)|\d+|\'[a-z0-9_,:+ -]*\'))(?:,\s*[a-z0-9_@.]+\s*=\s*(?:@@?[a-z0-9_.]+|(?:utf8mb4|utf8mb3|utf8|latin1|binary)|\d+|\'[a-z0-9_,:+ -]*\'))*)$/i', $statement)) continue;
    if (preg_match('/^INSERT INTO `([a-z0-9_]+)` VALUES\s*(.*)$/s', $statement, $m)) {
      $table = $m[1]; if (!in_array($table, $keep, TRUE) || empty($columns[$table])) baselineFail('Runtime or unknown table data: ' . $table);
      foreach (baselineRows($m[2]) as $values) {
        if (count($values) !== count($columns[$table])) baselineFail('Column mismatch: ' . $table);
        $row = array_combine($columns[$table], $values); $data[$table][] = $row;
        if ($table === 'config') {
          if (!preg_match('/^(?:core\.|system\.|dblog\.|file\.|text\.|update\.|content_translation\.|user\.|node\.|field\.|block\.|block_content\.|filter\.|taxonomy\.|image\.|editor\.|media\.|media_library\.|rest\.|views\.|jsonapi\.|entity_theme_engine\.|simple_oauth\.|oauth2_scope\.|consumers\.|language\.|locale\.|metatag\.|layout_builder\.|xinshi_api\.settings$|xinshi_media\.settings$)/', $row['name'])) baselineFail('Unreviewed configuration: ' . $row['name']);
          $decoded = @unserialize($row['data'], ['allowed_classes' => FALSE]); if (!is_array($decoded)) baselineFail('Invalid configuration data');
          if ($row['name'] === 'core.extension') foreach (['devel', 'devel_php', 'php', 'update_to_d11'] as $module) if (isset($decoded['module'][$module])) baselineFail('Unsafe development module: ' . $module);
          if (in_array($row['name'], ['user.role.anonymous', 'user.role.authenticated'], TRUE) &&
              (!empty($decoded['is_admin']) || ($decoded['permissions'] ?? []) !== ['access content', 'view media'])) baselineFail('Unsafe public role');
          if (str_starts_with($row['name'], 'entity_theme_engine.entity_widget.') &&
              ($decoded['template'] ?? '') !== '{{ body.value|raw }}') baselineFail('Unreviewed rendering template');
          baselineStrings($decoded, $row['name']);
        }
        elseif ($table === 'key_value') {
          if (!in_array($row['collection'], ['system.schema', 'entity.definitions.installed', 'entity.storage_schema.sql', 'post_update'], TRUE)) baselineFail('Runtime key-value collection');
          $metadata = @unserialize($row['value'], ['allowed_classes' => FALSE]);
          if ($row['collection'] === 'system.schema' && !is_int($metadata)) baselineFail('Invalid schema version record');
          if ($row['collection'] === 'post_update' && ($row['name'] !== 'existing_updates' || !is_array($metadata) ||
              array_filter($metadata, fn($v) => !is_string($v) || !preg_match('/^[a-z0-9_]+$/', $v)))) baselineFail('Invalid completed update registry');
          // Entity definitions contain cyclic references. Scan their inert serialized bytes.
          baselineStrings($row['value'], 'key_value.' . $row['collection']);
        }
        else {
          baselineStrings($row, $table);
          if (str_starts_with($table, 'users') && (!in_array((string) $row['uid'], ['0', '1'], TRUE))) baselineFail('Real user row');
          if ($table === 'users_field_data' && (!empty($row['pass']) || !empty($row['login']) || !empty($row['access']) || ((string) $row['uid'] === '1' && !empty($row['status'])))) baselineFail('Active account or password hash');
          if ($table === 'users_field_data' && ($row['name'] !== ((string) $row['uid'] === '1' ? 'root' : '') ||
              ((string) $row['uid'] === '1' && $row['mail'] !== 'root@example.test'))) baselineFail('Unexpected baseline identity');
          if ($table === 'user__roles' && ((string) $row['entity_id'] !== '1' ||
              !in_array($row['roles_target_id'], ['administrator', 'webmaster'], TRUE))) baselineFail('Unexpected user role assignment');
          if (str_starts_with($table, 'node')) {
            $id = (int) ($row['nid'] ?? $row['entity_id'] ?? 0); if ($id < 1 || $id > count($expected)) baselineFail('Non-seed content');
            if (isset($row['uid']) && (string) $row['uid'] !== '1') baselineFail('Non-seed content owner');
            if (isset($row['body_value']) && json_decode($row['body_value'], FALSE, 512, JSON_THROW_ON_ERROR) != $expected[$id - 1]) baselineFail('Page data differs from the approved seed');
          }
          if ($table === 'consumer_field_data' && (!empty($row['secret']) || !empty($row['confidential']) || empty($row['pkce']))) baselineFail('Client secret or missing PKCE');
          if ($table === 'consumer_field_data' && ($row['client_id'] !== 'baseline-browser' || $row['label'] !== 'Xinshi browser' ||
              (string) $row['user_id'] !== '1' || !empty($row['redirect']))) baselineFail('Unexpected client identity or redirect');
          if ($table === 'consumer__grant_types' && !in_array($row['grant_types_value'], ['authorization_code', 'refresh_token'], TRUE)) baselineFail('Unexpected OAuth grant');
          if (str_starts_with($table, 'taxonomy_term') && isset($row['name']) &&
              !in_array($row['name'], array_column($seed['taxonomy'] ?? [['label' => '基础组件'], ['label' => '基础']], 'label'), TRUE)) baselineFail('Non-seed taxonomy');
          if (in_array($table, ['path_alias', 'path_alias_revision'], TRUE)) {
            $aliases = ['/core/base', '/core/builder', '/core/branding', ...array_column($seed['pages'], 'alias'),
              ...array_map(fn($i) => '/components/' . $i, array_keys($seed['components']))];
            $index = array_search($row['alias'], $aliases, TRUE);
            if ($index === FALSE ? ($row['path'] !== '/oauth/jwks' || $row['alias'] !== '/.well-known/jwks.json') :
                $row['path'] !== '/node/' . ($index + 1)) baselineFail('Non-seed URL alias');
          }
        }
      }
      continue;
    }
    baselineFail('Unsupported SQL statement');
  }
  foreach (['users' => 2, 'users_field_data' => 2, 'user__roles' => 2, 'node' => count($expected), 'node__body' => count($expected),
    'consumer' => 1, 'consumer_field_data' => 1, 'consumer__grant_types' => 2, 'path_alias' => count($expected) + 1,
    'taxonomy_term_data' => count($seed['taxonomy'] ?? [1, 2])] as $table => $count) {
    if (count($data[$table] ?? []) !== $count) baselineFail('Unexpected row count: ' . $table);
  }
  $report = ['version' => $seed['version'], 'sha256' => hash_file('sha256', $file),
    'seed_sha256' => hash_file('sha256', $seedFile), 'sql_sha256' => hash('sha256', $sql),
    'tables' => count($columns), 'data_rows' => array_map('count', $data)];
  if (isset($argv[3])) {
    $manifest = json_decode(file_get_contents($argv[3]), TRUE, 512, JSON_THROW_ON_ERROR);
    foreach ($report as $key => $value) if (($manifest[$key] ?? NULL) !== $value) baselineFail('Manifest mismatch: ' . $key);
  }
  echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
}
catch (Throwable $error) { fwrite(STDERR, 'Baseline rejected: ' . $error->getMessage() . "\n"); exit(1); }
