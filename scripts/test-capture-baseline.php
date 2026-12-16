<?php

define('XINSHI_BASELINE_CAPTURE_FUNCTIONS_ONLY', TRUE);
require __DIR__ . '/capture-baseline.php';
$paths = [];
$input = (object) ['components' => [(object) ['content' => (object) [
  'clientSecret' => 'synthetic-secret', 'contact' => 'hello@synthetic.company',
  'phone' => '13812345678', 'src' => '/sites/default/files/example.png',
  'href' => 'https://example.test/image?access_token=synthetic-token',
  'reset' => '/user/reset/1/1234567890/synthetic-reset/login', 'extra' => (object) ['uuid' => 'source-runtime-id'],
]]]];
$value = captureClean($input, 'seed', 'https://example.test', $paths);
$body = $value->components[0]->content;
if ($body->clientSecret !== '' || $body->contact !== 'contact@example.test' || $body->phone !== '' ||
    $body->src !== 'https://example.test/sites/default/files/example.png' ||
    $body->href !== 'https://example.test/image?access_token=' || $body->reset !== '/user/password' || isset($body->extra)) {
  throw new RuntimeException('Source privacy normalization failed');
}
if (count($paths) !== 6) throw new RuntimeException('Nested array normalization was not audited');
baselineStrings($value, 'seed');
foreach (['https://example.test/?token=synthetic-secret', '/user/reset/1/1234567890/synthetic-reset/login'] as $value) {
  $rejected = FALSE;
  try { baselineStrings($value, 'url'); } catch (RuntimeException) { $rejected = TRUE; }
  if (!$rejected) throw new RuntimeException('Credential URL accepted');
}
echo "Source privacy normalization and credential URL rejection passed.\n";
