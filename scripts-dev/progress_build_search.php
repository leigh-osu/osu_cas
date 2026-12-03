<?php

/**
 * @file
 * Build the Progress Archive search page. Idempotent.
 *
 *   ddev drush --uri=https://ddev.archive.progress.oregonstate.edu \
 *     php:script scripts-dev/progress_build_search.php
 * then `cex` the result.
 *
 * D7 had two searches, both on core search: the site search behind the header
 * icon (/search/google -> /search/site) and "Search OAP" at /graphical-search
 * (keywords plus an Issue filter). One page replaces both: a view at
 * /search/stories over the core search index, with a keyword box and an
 * Issue filter. The old paths redirect to it and the main menu links to it.
 */

use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\redirect\Entity\Redirect;
use Drupal\search\Entity\SearchPage;
use Drupal\views\Entity\View;

// -- Core search: the index only. --------------------------------------------
if (!\Drupal::moduleHandler()->moduleExists('search')) {
  \Drupal::service('module_installer')->install(['search']);
  print "search module installed\n";
}
// The node search page entity must stay: it is what keeps the node index
// built. Its own result page (/search/node) is not used; the user search page
// has no purpose on this site.
if ($page = SearchPage::load('user_search')) {
  $page->delete();
  print "user search page removed\n";
}

// -- Result rows: the teaser plus the issue the story ran in. -----------------
$story_types = ['article', 'oap_sections', 'oap_focus_subject', 'food_issue_menu_item'];
foreach ($story_types as $bundle) {
  $display = EntityViewDisplay::load("node.$bundle.search_result")
    ?? EntityViewDisplay::create(['targetEntityType' => 'node', 'bundle' => $bundle, 'mode' => 'search_result', 'status' => TRUE]);
  foreach (array_keys($display->getComponents()) as $name) {
    $display->removeComponent($name);
  }
  $display->setComponent('progress_issue', ['weight' => 0]);
  $display->setComponent('field_teaser_image', ['type' => 'image', 'label' => 'hidden', 'settings' => ['image_style' => 'issue_thumbnail', 'image_link' => 'content'], 'weight' => 1]);
  $display->setComponent('field_deck', ['type' => 'text_default', 'label' => 'hidden', 'weight' => 2]);
  $display->save();
}
print "search result displays\n";

// -- The view. ---------------------------------------------------------------
$view = View::load('progress_search') ?? View::create(['id' => 'progress_search', 'base_table' => 'node_field_data', 'base_field' => 'nid']);
$view->set('label', 'Progress search');
$view->set('description', 'Story search for the archive: keywords over the core search index, with an Issue filter.');
$view->set('module', 'views');
$view->set('tag', 'progress');
$view->set('display', [
  'default' => [
    'id' => 'default',
    'display_title' => 'Default',
    'display_plugin' => 'default',
    'position' => 0,
    'display_options' => [
      'title' => 'Search',
      'access' => ['type' => 'perm', 'options' => ['perm' => 'access content']],
      'cache' => ['type' => 'tag', 'options' => []],
      'query' => ['type' => 'views_query', 'options' => ['distinct' => TRUE]],
      'exposed_form' => [
        'type' => 'basic',
        'options' => [
          'submit_button' => 'Search',
          'reset_button' => TRUE,
          'reset_button_label' => 'Reset',
          'exposed_sorts_label' => 'Sort by',
          'expose_sort_order' => FALSE,
          'sort_asc_label' => 'Asc',
          'sort_desc_label' => 'Desc',
        ],
      ],
      'pager' => [
        'type' => 'full',
        'options' => ['items_per_page' => 10, 'offset' => 0, 'id' => 0, 'total_pages' => NULL, 'quantity' => 9],
      ],
      'style' => ['type' => 'default', 'options' => ['row_class' => '', 'default_row_class' => TRUE]],
      'row' => ['type' => 'entity:node', 'options' => ['view_mode' => 'search_result']],
      'fields' => [],
      'filters' => [
        'status' => [
          'id' => 'status',
          'table' => 'node_field_data',
          'field' => 'status',
          'entity_type' => 'node',
          'entity_field' => 'status',
          'plugin_id' => 'boolean',
          'value' => '1',
          'group' => 1,
          'expose' => ['operator' => ''],
        ],
        'type' => [
          'id' => 'type',
          'table' => 'node_field_data',
          'field' => 'type',
          'entity_type' => 'node',
          'entity_field' => 'type',
          'plugin_id' => 'bundle',
          'operator' => 'in',
          'value' => array_combine($story_types, $story_types),
          'group' => 1,
        ],
        'keys' => [
          'id' => 'keys',
          'table' => 'node_search_index',
          'field' => 'keys',
          'plugin_id' => 'search_keywords',
          'operator' => 'optional',
          'value' => '',
          'group' => 1,
          'exposed' => TRUE,
          'expose' => [
            'operator_id' => 'keys_op',
            'label' => 'Search terms',
            'description' => '',
            'use_operator' => FALSE,
            'operator' => 'keys_op',
            'identifier' => 'keys',
            'required' => FALSE,
            'remember' => FALSE,
            'multiple' => FALSE,
            'remember_roles' => ['authenticated' => 'authenticated'],
          ],
          'is_grouped' => FALSE,
        ],
        'field_issue_target_id' => [
          'id' => 'field_issue_target_id',
          'table' => 'node__field_issue',
          'field' => 'field_issue_target_id',
          'plugin_id' => 'taxonomy_index_tid',
          'operator' => 'or',
          'value' => [],
          'group' => 1,
          'exposed' => TRUE,
          'expose' => [
            'operator_id' => 'issue_op',
            'label' => 'Issue',
            'description' => '',
            'use_operator' => FALSE,
            'operator' => 'issue_op',
            'identifier' => 'issue',
            'required' => FALSE,
            'remember' => FALSE,
            'multiple' => FALSE,
            'remember_roles' => ['authenticated' => 'authenticated'],
            'reduce' => FALSE,
          ],
          'is_grouped' => FALSE,
          'reduce_duplicates' => FALSE,
          'vid' => 'issue',
          'type' => 'select',
          'hierarchy' => FALSE,
          'limit' => TRUE,
          'error_message' => TRUE,
        ],
      ],
      'filter_groups' => ['operator' => 'AND', 'groups' => [1 => 'AND']],
      'sorts' => [
        // Best match first when there are keywords; newest first otherwise.
        'score' => [
          'id' => 'score',
          'table' => 'node_search_index',
          'field' => 'score',
          'plugin_id' => 'search_score',
          'order' => 'DESC',
        ],
        'created' => [
          'id' => 'created',
          'table' => 'node_field_data',
          'field' => 'created',
          'entity_type' => 'node',
          'entity_field' => 'created',
          'plugin_id' => 'date',
          'order' => 'DESC',
          'granularity' => 'second',
        ],
      ],
      'empty' => [
        'area_text_custom' => [
          'id' => 'area_text_custom',
          'table' => 'views',
          'field' => 'area_text_custom',
          'plugin_id' => 'text_custom',
          'empty' => TRUE,
          'content' => 'No items match the current filter.',
        ],
      ],
      'header' => [
        'result' => [
          'id' => 'result',
          'table' => 'views',
          'field' => 'result',
          'plugin_id' => 'result',
          'empty' => FALSE,
          'content' => 'Displaying @start - @end of @total results.',
        ],
      ],
      'arguments' => [],
      'relationships' => [],
      'use_ajax' => FALSE,
    ],
    'cache_metadata' => ['max-age' => -1, 'contexts' => [], 'tags' => []],
  ],
  'page_1' => [
    'id' => 'page_1',
    'display_title' => 'Page',
    'display_plugin' => 'page',
    'position' => 1,
    'display_options' => [
      'path' => 'search/stories',
      'display_extenders' => [],
    ],
    'cache_metadata' => ['max-age' => -1, 'contexts' => [], 'tags' => []],
  ],
]);
$view->save();
print "view progress_search\n";

// -- Old paths. --------------------------------------------------------------
$storage = \Drupal::entityTypeManager()->getStorage('redirect');
foreach (['search', 'search/site', 'search/node', 'search/google', 'graphical-search'] as $source) {
  if (!$storage->loadByProperties(['redirect_source__path' => $source])) {
    $redirect = Redirect::create();
    $redirect->setSource($source);
    $redirect->setRedirect('search/stories');
    $redirect->setLanguage('und');
    $redirect->setStatusCode(301);
    $redirect->save();
    print "redirect $source\n";
  }
}

// -- Main menu link (D7 had a search icon in the header). --------------------
$links = \Drupal::entityTypeManager()->getStorage('menu_link_content')
  ->loadByProperties(['menu_name' => 'main', 'link__uri' => 'internal:/search/stories']);
if (!$links) {
  MenuLinkContent::create([
    'title' => 'Search',
    'link' => ['uri' => 'internal:/search/stories'],
    'menu_name' => 'main',
    'weight' => 50,
  ])->save();
  print "menu link Search\n";
}

// -- Build the index now rather than over many cron runs. --------------------
$page = SearchPage::load('node_search');
if ($page) {
  $plugin = $page->getPlugin();
  $before = $plugin->indexStatus();
  while ($plugin->indexStatus()['remaining'] > 0) {
    $plugin->updateIndex();
  }
  $after = $plugin->indexStatus();
  print "index: {$after['total']} items, {$before['remaining']} were waiting, {$after['remaining']} remaining\n";
}

print "done\n";
