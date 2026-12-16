<?php

/** Reads only the source site's anonymous public configuration, catalog and default page. */
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Render\RenderContext;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\taxonomy\Entity\Term;
use Drupal\xinshi_api\Controller\NodeComponentController;
use Drupal\xinshi_api\JsonAPIUtil;
use Drupal\xinshi_api\NodeJson;
use Symfony\Component\HttpFoundation\Request;

define('XINSHI_BASELINE_FUNCTIONS_ONLY', TRUE);
require __DIR__ . '/check-baseline.php';

function captureClean(mixed $value, string $path, string $origin, array &$redacted): mixed {
  if (is_object($value)) {
    $result = new stdClass();
    foreach ((array) $value as $key => $item) {
      if ($key === 'extra') continue;
      $name = preg_replace('/[^a-z0-9]/', '', strtolower($key));
      if (is_string($item) && $item !== '' && in_array($name,
        ['password', 'pass', 'secret', 'token', 'apikey', 'accesskey', 'accesskeyid', 'accesskeysecret', 'clientsecret', 'appsecret', 'privatekey', 'smtppassword', 'authorization'], TRUE)) {
        $result->$key = ''; $redacted[] = $path . '.' . $key; continue;
      }
      $result->$key = captureClean($item, $path . '.' . $key, $origin, $redacted);
    }
    return $result;
  }
  if (is_array($value)) {
    $result = [];
    foreach ($value as $key => $item) $result[] = captureClean($item, $path . '.' . $key, $origin, $redacted);
    return $result;
  }
  if (!is_string($value)) return $value;
  $original = $value;
  $value = preg_replace('/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?-----END [A-Z ]*PRIVATE KEY-----/s', '', $value);
  $value = preg_replace('/\bLTAI[A-Za-z0-9]{12,}|\b(?:ghp_|github_pat_)[A-Za-z0-9_]+|\bsk-[A-Za-z0-9_-]{20,}/', '', $value);
  $value = preg_replace('~([?&](?:access_token|token|api_key|secret|signature|authorization)=)[^&#\s"\'<>]+~i', '$1', $value);
  $value = preg_replace('~/user/reset/\d+/\d+/[A-Za-z0-9_-]+(?:/login)?~', '/user/password', $value);
  $value = preg_replace_callback('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', fn($m) =>
    preg_match('/@(?:[^@]+\.)?(?:test|invalid|example\.com|example\.org)$/i', $m[0]) ? $m[0] : 'contact@example.test', $value);
  if (!preg_match('/^[a-f0-9-]{32,128}$/i', $value)) $value = preg_replace('/(?<!\d)1[3-9]\d{9}(?!\d)/', '', $value);
  if (str_contains($value, 'private://') || str_contains($value, '/system/files/')) $value = '/assets/images/default.png';
  $value = preg_replace('~(?<![:A-Za-z0-9/])(/sites/[^\s"\'<>]+)~', $origin . '$1', $value);
  if (preg_match('~/sites/[^\s"\'<>]*\.(?:php|phtml|phar)(?:[?\s"\'<>]|$)~i', $value)) baselineFail('Executable file reference: ' . $path);
  if ($value !== $original) $redacted[] = $path;
  return $value;
}

function capturePage(string $origin, string $alias): object {
  $request = Request::create($origin . '/api/v3/landingPage', 'GET', ['content' => $alias, 'public' => 1, 'noCache' => 1]);
  $stack = \Drupal::requestStack(); $stack->push($request);
  try {
    $node = JsonAPIUtil::getEntityByQuery();
    if (!$node || !$node->isPublished() || !$node->access('view', new AnonymousUserSession())) baselineFail('Public source page unavailable: ' . $alias);
    $context = new RenderContext();
    $data = \Drupal::service('renderer')->executeInRenderContext($context, function () use ($node) {
      $data = (new NodeJson($node))->getContent();
      $metadata = new CacheableMetadata();
      \Drupal::moduleHandler()->alter('xinshi_api_data', $data, $node, $metadata);
      return $data;
    });
    $data = json_decode(json_encode($data, JSON_THROW_ON_ERROR), FALSE, 512, JSON_THROW_ON_ERROR);
    if (!is_object($data)) baselineFail('Source page is not an object: ' . $alias);
    foreach (['publicPageKey', 'nid', 'vid', 'uuid', 'langcode'] as $key) unset($data->$key);
    return (object) ['title' => $node->label(), 'content' => $data];
  }
  finally { $stack->pop(); }
}

if (defined('XINSHI_BASELINE_CAPTURE_FUNCTIONS_ONLY')) return;

$origin = rtrim(getenv('XINSHI_BASELINE_SOURCE_URI') ?: '', '/');
if (!preg_match('~^https://[a-zA-Z0-9.-]+(?::[0-9]+)?$~', $origin)) baselineFail('An explicit HTTPS source origin is required');
$account = \Drupal::service('account_switcher');
$account->switchTo(new AnonymousUserSession());
\Drupal::database()->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
$transaction = \Drupal::database()->startTransaction();
try {
  $core = capturePage($origin, '/core/base');
  $builder = capturePage($origin, '/core/builder');
  $branding = capturePage($origin, '/core/branding');
  $example = capturePage($origin, '/builder/default-page');
  if (empty($example->content->body)) baselineFail('Default example page has no body');
  $request = Request::create($origin . '/api/v3/node/component');
  $stack = \Drupal::requestStack(); $stack->push($request);
  try { $response = (new NodeComponentController())->componentList($request); }
  finally { $stack->pop(); }
  $tree = json_decode($response->getContent(), FALSE, 512, JSON_THROW_ON_ERROR);
  $catalogHash = hash('sha256', $response->getContent());
  $taxonomy = []; $components = []; $entries = 0;
  $walk = function (array $terms) use (&$walk, &$taxonomy, &$components, &$entries): void {
    foreach ($terms as $term) {
      $id = (int) $term->id;
      $taxonomy[$id] = (object) ['id' => $id, 'parent' => (int) $term->pid, 'label' => $term->label,
        'icon' => $term->icon ?? '', 'weight' => Term::load($id)->getWeight()];
      foreach ($term->child ?? [] as $component) {
        $entries++;
        if (isset($components[$component->id])) {
          if ($components[$component->id]->content != $component->content) baselineFail('Source component changed during capture');
          $components[$component->id]->categories[] = $id;
        }
        else $components[$component->id] = (object) ['source_id' => (int) $component->id, 'label' => $component->label,
          'icon' => $component->icon ?? '', 'mark' => $component->mark ?? '', 'categories' => [$id], 'content' => $component->content];
      }
      $walk($term->elements ?? []);
    }
  };
  $walk($tree); ksort($components, SORT_NUMERIC);
  $seed = (object) ['version' => 1, 'core' => $core->content, 'builder' => $builder->content, 'branding' => $branding->content,
    'pages' => [(object) ['alias' => '/', 'title' => '首页', 'content' => $example->content],
      (object) ['alias' => '/builder/default-page', 'title' => $example->title, 'content' => $example->content]],
    'components' => array_values($components), 'taxonomy' => array_values($taxonomy)];
  $redacted = [];
  $seed = captureClean($seed, 'seed', $origin, $redacted);
  if (!isset($seed->core->amap)) $seed->core->amap = (object) [];
  if (!empty($seed->core->amap->key)) $redacted[] = 'seed.core.amap.key';
  $seed->core->amap->key = '';
  if (isset($seed->core->login->phoneLogin)) $seed->core->login->phoneLogin->enable = FALSE;
  if (isset($seed->core->login->socialLogin)) $seed->core->login->socialLogin->enable = FALSE;
  foreach ($seed->pages as $page) {
    if (!isset($page->content->config)) $page->content->config = (object) [];
    if (!isset($page->content->config->headerMode)) $page->content->config->headerMode = (object) ['transparent' => FALSE];
  }
  $seed->source = (object) ['origin' => $origin, 'captured_at' => gmdate('c'), 'drupal_version' => \Drupal::VERSION,
    'catalog_entries' => $entries, 'components' => count($components), 'taxonomy_terms' => count($taxonomy),
    'catalog_response_sha256' => $catalogHash,
    'homepage' => 'copied from /builder/default-page', 'capture_script_sha256' => hash_file('sha256', __FILE__),
    'cms_commit' => getenv('XINSHI_BASELINE_SOURCE_COMMIT') ?: NULL,
    'composer_lock_sha256' => hash_file('sha256', dirname(DRUPAL_ROOT) . '/composer.lock'),
    'redacted_fields' => array_values(array_unique($redacted))];
  baselineStrings($seed, 'seed');
}
finally {
  // Rendering may warm database caches. Roll back the source connection's writes.
  $transaction->rollBack(); $account->switchBack();
}
echo json_encode($seed, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
