<?php

/** Builds and validates the public installation data through Drupal APIs. */

use Drupal\block_content\Entity\BlockContentType;
use Drupal\consumers\Entity\Consumer;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\entity_theme_engine\Entity\EntityWidget;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\layout_builder\Entity\LayoutBuilderEntityViewDisplay;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\path_alias\Entity\PathAlias;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\taxonomy\Entity\Term;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;

$mode = getenv('XINSHI_BASELINE_MODE');
define('XINSHI_BASELINE_FUNCTIONS_ONLY', TRUE);
require __DIR__ . '/check-baseline.php';
$seed = json_decode(file_get_contents(__DIR__ . '/baseline.json'), TRUE, 512, JSON_THROW_ON_ERROR);
$payloads = baselineReadSeed(__DIR__ . '/baseline.json');
$db = \Drupal::database();
if (!in_array($mode, ['seed', 'finish', 'prepare', 'configure', 'verify'], TRUE)) {
  throw new RuntimeException('An explicit baseline operation is required.');
}
if (in_array($mode, ['seed', 'finish', 'prepare'], TRUE) &&
    (getenv('XINSHI_BASELINE_BUILD') !== '1' || !is_file('/.dockerenv') ||
     $db->getConnectionOptions()['database'] !== 'xinshi_baseline')) {
  throw new RuntimeException('Build operations require the disposable baseline database.');
}

function baselineField(string $entity, string $bundle, string $name, string $type, array $settings = [], array $defaults = [], int $cardinality = 1): void {
  fwrite(STDERR, "Baseline field: $entity.$bundle.$name\n");
  if (!FieldStorageConfig::loadByName($entity, $name)) {
    FieldStorageConfig::create(['field_name' => $name, 'entity_type' => $entity,
      'type' => $type, 'settings' => $settings, 'cardinality' => $cardinality])->save();
  }
  FieldConfig::create(['field_name' => $name, 'entity_type' => $entity, 'bundle' => $bundle,
    'label' => $name, 'settings' => $settings, 'default_value' => $defaults])->save();
}

if ($mode === 'seed') {
  if (($db->schema()->tableExists('node') && (int) $db->select('node')->countQuery()->execute()->fetchField()) ||
      (int) $db->select('users')->countQuery()->execute()->fetchField() !== 2) {
    throw new RuntimeException('Seeding requires a new empty Drupal site.');
  }
  \Drupal::service('module_installer')->install(['xinshi_api', 'simple_oauth', 'jsonapi',
    'text', 'path', 'options', 'language', 'content_translation', 'media', 'media_library',
    'metatag', 'xinshi_editor', 'xinshi_media', 'xinshi_manage']);
  foreach (['zh-hans', 'en'] as $lang) {
    if (!ConfigurableLanguage::load($lang)) ConfigurableLanguage::createFromLangcode($lang)->save();
  }
  \Drupal::configFactory()->getEditable('system.site')->set('name', '信使')
    ->set('mail', 'root@example.test')->set('default_langcode', 'zh-hans')->save();
  \Drupal::configFactory()->getEditable('user.settings')->set('notify.status_activated', FALSE)->save();
  Role::load('anonymous')->grantPermission('access content')->save();
  Role::load('authenticated')->grantPermission('access content')->save();
  Role::create(['id' => 'administrator', 'label' => 'Administrator', 'is_admin' => TRUE])->save();
  Role::create(['id' => 'webmaster', 'label' => 'Webmaster'])->save();
  FilterFormat::create(['format' => 'full_html', 'name' => 'Trusted editor HTML', 'filters' => []])->save();
  foreach (['json' => 'JSON', 'component' => 'Component', 'landing_page' => 'Landing page'] as $id => $label) {
    $type = NodeType::create(['type' => $id, 'name' => $label]); $type->save(); baselineField('node', $id, 'body', 'text_with_summary');
    EntityViewDisplay::create(['targetEntityType' => 'node', 'bundle' => $id, 'mode' => 'default', 'status' => TRUE])
      ->setComponent('body', ['type' => 'text_default'])->save();
    EntityFormDisplay::create(['targetEntityType' => 'node', 'bundle' => $id, 'mode' => 'default', 'status' => TRUE])
      ->setComponent('title', ['type' => 'string_textfield'])->setComponent('body', ['type' => 'text_textarea_with_summary'])->save();
  }
  foreach (['json', 'component'] as $type) {
    EntityWidget::create(['id' => 'baseline_' . $type, 'label' => $type, 'entity_type' => 'node',
      'bundle' => $type, 'display' => 'json', 'template' => '{{ body.value|raw }}'])->save();
  }
  foreach (['is_display_title', 'is_transparent'] as $name) baselineField('node', 'landing_page', $name, 'boolean', [], [['value' => $name === 'is_display_title']]);
  baselineField('node', 'landing_page', 'configuration', 'string_long');
  baselineField('node', 'landing_page', 'meta_tags', 'metatag');
  baselineField('node', 'landing_page', 'opacity', 'integer', [], [['value' => 0]]);
  foreach (['banner_style', 'transparent_style'] as $name) baselineField('node', 'landing_page', $name,
    'list_string', ['allowed_values' => ['normal' => 'Normal', 'no-bg' => 'No background']]);
  baselineField('node', 'landing_page', 'media', 'entity_reference', ['target_type' => 'media']);
  $block = BlockContentType::create(['id' => 'json', 'label' => 'JSON']); $block->save();
  baselineField('block_content', 'json', 'body', 'text_with_summary');
  EntityViewDisplay::create(['targetEntityType' => 'block_content', 'bundle' => 'json', 'mode' => 'default', 'status' => TRUE])
    ->setComponent('body', ['type' => 'text_default'])->save();
  EntityWidget::create(['id' => 'baseline_block_json', 'label' => 'JSON block', 'entity_type' => 'block_content',
    'bundle' => 'json', 'display' => 'default', 'template' => '{{ body.value|raw }}'])->save();
  Vocabulary::create(['vid' => 'component_type', 'name' => 'Component categories'])->save();
  baselineField('taxonomy_term', 'component_type', 'icon', 'string');
  foreach ($seed['taxonomy'] ?? [['id' => 1, 'parent' => 0, 'label' => '基础组件', 'icon' => 'widgets'], ['id' => 2, 'parent' => 1, 'label' => '基础', 'icon' => 'widgets']] as $term) {
    $entity = Term::create(['tid' => $term['id'], 'vid' => 'component_type', 'name' => $term['label'],
      'icon' => $term['icon'], 'parent' => $term['parent'], 'weight' => $term['weight'] ?? 0]);
    $entity->enforceIsNew(); $entity->save();
  }
  baselineField('node', 'component', 'category', 'entity_reference', ['target_type' => 'taxonomy_term'], [], -1);
  foreach (['icon', 'mark'] as $field) baselineField('node', 'component', $field, 'string');
  $entries = array_merge([['alias' => '/core/base', 'title' => 'Core configuration', 'content' => $payloads->core],
    ['alias' => '/core/builder', 'title' => 'Builder configuration', 'content' => $payloads->builder],
    ['alias' => '/core/branding', 'title' => 'Branding configuration', 'content' => $payloads->branding]], $seed['pages']);
  foreach ($entries as $i => &$entry) { if ($i >= 3) $entry['content'] = $payloads->pages[$i - 3]->content; }
  unset($entry);
  foreach ($seed['components'] as $i => $component) $entries[] = ['alias' => '/components/' . $i, 'title' => $component['label'], 'type' => 'component', 'icon' => $component['icon'],
    'mark' => $component['mark'] ?? '', 'categories' => $component['categories'] ?? [2], 'content' => $payloads->components[$i]->content];
  foreach ($entries as $page) {
    $node = Node::create(['type' => $page['type'] ?? 'json', 'title' => $page['title'], 'langcode' => 'zh-hans',
      'status' => 1, 'uid' => 1, 'body' => ['value' => json_encode($page['content'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'format' => 'full_html']]);
    if (($page['type'] ?? '') === 'component') { $node->set('category', array_map(fn($id) => ['target_id' => $id], $page['categories']))->set('icon', $page['icon'])->set('mark', $page['mark']); }
    $node->save();
    $alias = PathAlias::create(['path' => '/node/' . $node->id(), 'alias' => $page['alias'], 'langcode' => 'und']); $alias->save();
    // Core trims '/' to an empty alias; the Builder API resolves the literal root path.
    if ($page['alias'] === '/') foreach (['path_alias', 'path_alias_revision'] as $table) {
      $db->update($table)->fields(['alias' => '/'])->condition('id', $alias->id())->execute();
    }
  }
  Oauth2Scope::create(['name' => 'webmaster', 'description' => 'Builder editor', 'granularity_id' => 'role',
    'granularity_configuration' => ['role' => 'webmaster'],
    'grant_types' => ['authorization_code' => ['status' => TRUE], 'refresh_token' => ['status' => TRUE]]])->save();
  $clients = \Drupal::entityTypeManager()->getStorage('consumer')->loadMultiple();
  foreach ($clients as $client) $client->delete();
  Consumer::create(['is_default' => TRUE, 'label' => 'Xinshi browser', 'client_id' => 'baseline-browser', 'user_id' => 1,
    'confidential' => FALSE, 'pkce' => TRUE, 'grant_types' => ['authorization_code', 'refresh_token'],
    'authorization_code_scopes' => [['target_id' => 'webmaster']], 'redirect' => []])->save();
  \Drupal::configFactory()->getEditable('xinshi_api.settings')->set('installation_baseline_version', $seed['version'])->save();
}

if ($mode === 'finish') {
  $display = LayoutBuilderEntityViewDisplay::load('node.landing_page.default');
  $display->removeComponent('body')->removeComponent('links');
  $display->setThirdPartySetting('layout_builder', 'enabled', TRUE)->setOverridable();
  $display->removeAllSections()->appendSection(new \Drupal\layout_builder\Section('layout_onecol'));
  $display->save();
  $permissions = ['access content', 'access administration pages', 'administer nodes',
    'administer block content', 'create media', 'update any media', 'delete any media',
    'view all revisions', 'view own unpublished content', 'use text format full_html',
    'configure any layout', 'create and edit custom blocks'];
  foreach (['json', 'component', 'landing_page'] as $type) {
    foreach (['create %s content', 'edit own %s content', 'edit any %s content',
      'delete own %s content', 'delete any %s content'] as $permission) $permissions[] = sprintf($permission, $type);
  }
  Role::load('webmaster')->set('permissions', $permissions)->save();
}

if ($mode === 'prepare') {
  $root = User::load(1); $root->setPassword('')->setEmail('root@example.test')->setUsername('root')
    ->set('roles', ['administrator', 'webmaster'])->block()->save();
  $db->update('users_field_data')->fields(['pass' => NULL, 'login' => 0, 'access' => 0])->execute();
  $db->delete('key_value')->condition('collection', ['system.schema', 'entity.definitions.installed', 'entity.storage_schema.sql', 'post_update'], 'NOT IN')->execute();
  foreach (['private_key', 'public_key'] as $key) \Drupal::configFactory()->getEditable('simple_oauth.settings')->set($key, '')->save();
}

if ($mode === 'configure') {
  if (\Drupal::config('xinshi_api.settings')->get('installation_baseline_version') !== $seed['version']) {
    throw new RuntimeException('The imported database is not the approved baseline.');
  }
  $password = getenv('SITE_PASSWORD'); $client = getenv('OAUTH_CLIENT_ID'); $origin = getenv('FRONTEND_ORIGIN');
  if (strlen($password) < 24 || !preg_match('/^[a-f0-9-]{36}$/i', $client) || !filter_var($origin, FILTER_VALIDATE_URL)) {
    throw new RuntimeException('Per-instance credentials and frontend origin are required.');
  }
  $keys = '/var/www/private/oauth'; if (!is_dir($keys)) mkdir($keys, 0700, TRUE);
  \Drupal::service('simple_oauth.key.generator')->generateKeys($keys);
  \Drupal::configFactory()->getEditable('simple_oauth.settings')->set('private_key', "$keys/private.key")->set('public_key', "$keys/public.key")->save();
  $consumers = \Drupal::entityTypeManager()->getStorage('consumer')->loadMultiple();
  $consumer = reset($consumers);
  $consumer->set('client_id', $client)->set('redirect', [['value' => rtrim($origin, '/') . '/me/login/callback']])->save();
  User::load(1)->setPassword($password)->activate()->save();
}

if ($mode === 'verify') {
  $counts = ['users' => (int) $db->select('users')->countQuery()->execute()->fetchField(), 'pages' => (int) $db->select('node')->countQuery()->execute()->fetchField(), 'clients' => (int) $db->select('consumer')->countQuery()->execute()->fetchField()];
  echo json_encode($counts) . "\n";
  if ((int) $db->select('users')->countQuery()->execute()->fetchField() !== 2 ||
      (int) $db->select('node')->countQuery()->execute()->fetchField() !== count($seed['pages']) + count($seed['components']) + 3 ||
      (int) $db->select('consumer')->countQuery()->execute()->fetchField() !== 1) {
    throw new RuntimeException('Unexpected users, pages, or clients in the installation baseline.');
  }
  echo json_encode(['users' => 2, 'pages' => count($seed['pages']) + count($seed['components']) + 3, 'public_client' => TRUE, 'pkce' => TRUE]) . "\n";
}
