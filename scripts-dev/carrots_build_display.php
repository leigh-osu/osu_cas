<?php

/**
 * @file
 * Configure how Specialty Carrots displays its content.
 *
 * One-shot, idempotent; run after carrots_build_content_model.php and the
 * migrations (the menu links point at the migrated About and Contact pages):
 *   ddev drush --uri=https://ddev.carrots.eorganic.info \
 *     php:script scripts-dev/carrots_build_display.php
 * then `cex` the result.
 *
 * Sets: site name/slogan/front page, themes, the carrot and page displays,
 * the gallery and CSV export views (D7 views of the same names and paths),
 * the main menu, the block layout and permissions.
 *
 * D7 views not rebuilt: carrots-box (an unlinked colorbox variant of the
 * gallery), carrots-bulk and admin-carrots (Views Bulk Operations screens;
 * Content administration covers them).
 */

use Drupal\block\Entity\Block;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\user\Entity\Role;
use Drupal\views\Entity\View;

$config = \Drupal::configFactory();

// -- Site settings (D7 variables). ------------------------------------------
$config->getEditable('system.site')
  ->set('name', 'Specialty Carrots')
  ->set('slogan', 'A gallery of carrot types by the Carrot Improvement for Organic Agriculture Project')
  ->set('mail', 'noreply@mail.drupal.oregonstate.edu')
  ->set('page.front', '/carrots')
  ->save();
$config->getEditable('system.date')->set('timezone.default', 'America/Los_Angeles')->set('country.default', 'US')->save();
// D7 user_register = 0: administrators only.
$config->getEditable('user.settings')->set('register', 'admin_only')->save();

\Drupal::service('theme_installer')->install(['carrots', 'claro']);
$config->getEditable('system.theme')->set('default', 'carrots')->set('admin', 'claro')->save();
$config->getEditable('node.settings')->set('use_admin_theme', TRUE)->save();

// -- Node displays (D7 "full" view mode: order and label positions). --------
$trait = ['type' => 'list_default', 'label' => 'inline'];
$picture = ['type' => 'image', 'label' => 'hidden', 'settings' => ['image_style' => 'jumbo_580w', 'image_link' => 'file', 'image_loading' => ['attribute' => 'eager']]];
$displays = [
  'page' => ['body' => ['type' => 'text_default', 'label' => 'hidden']],
  'carrot' => [
    'field_carrot_origin' => $trait,
    'field_carrot_length' => $trait,
    'field_carrot_shape' => $trait,
    'field_carrot_resistance' => $trait,
    'field_carrot_top_size' => $trait,
    'field_carrot_flavor' => $trait,
    'field_carrot_color' => $trait,
    'field_carrot_available' => $trait,
    'body' => ['type' => 'text_default', 'label' => 'hidden'],
    'field_carrot_primary_image' => $picture,
    'field_carrot_additional_images' => $picture,
  ],
];
foreach ($displays as $bundle => $components) {
  $display = EntityViewDisplay::load("node.$bundle.default") ?? EntityViewDisplay::create(['targetEntityType' => 'node', 'bundle' => $bundle, 'mode' => 'default', 'status' => TRUE]);
  $weight = 0;
  foreach ($components as $name => $component) {
    $display->setComponent($name, $component + ['weight' => $weight++]);
  }
  // D7 hides the commercial name on the carrot page.
  foreach (['links', 'field_carrot_commercial_name'] as $hidden) {
    $display->removeComponent($hidden);
  }
  $display->save();
  print "node display $bundle\n";
}

// -- Views. -----------------------------------------------------------------
$field = fn(string $name, string $label = '', array $extra = []) => $extra + [
  'id' => $name,
  'table' => "node__$name",
  'field' => $name,
  'plugin_id' => 'field',
  'label' => $label,
  'element_label_colon' => FALSE,
  'type' => 'list_default',
  'group_rows' => TRUE,
  'multi_type' => 'separator',
  'separator' => ', ',
];
$title = fn(string $label, bool $link) => ['id' => 'title', 'table' => 'node_field_data', 'field' => 'title', 'entity_type' => 'node', 'entity_field' => 'title', 'plugin_id' => 'field', 'label' => $label, 'element_label_colon' => FALSE, 'type' => 'string', 'settings' => ['link_to_entity' => $link]];
$published = ['id' => 'status', 'table' => 'node_field_data', 'field' => 'status', 'entity_type' => 'node', 'entity_field' => 'status', 'plugin_id' => 'boolean', 'value' => '1', 'group' => 1];
$is_carrot = ['id' => 'type', 'table' => 'node_field_data', 'field' => 'type', 'entity_type' => 'node', 'entity_field' => 'type', 'plugin_id' => 'bundle', 'value' => ['carrot' => 'carrot'], 'group' => 1];
$by_title = ['title' => ['id' => 'title', 'table' => 'node_field_data', 'field' => 'title', 'entity_type' => 'node', 'entity_field' => 'title', 'plugin_id' => 'standard', 'order' => 'ASC']];
$access = ['type' => 'perm', 'options' => ['perm' => 'access content']];
$cache = ['type' => 'tag', 'options' => []];
$bef_filter = ['plugin_id' => 'default', 'advanced' => ['sort_options' => FALSE, 'rewrite' => ['filter_rewrite_values' => ''], 'collapsible' => FALSE, 'is_secondary' => FALSE, 'no_reset' => FALSE]];

// The gallery's exposed filters, in D7 order. The query-string names are the
// D7 ones (field_carrot_color_value, ...), so bookmarked filter URLs keep
// working.
$traits = [
  'field_carrot_color' => 'Color',
  'field_carrot_resistance' => 'Disease Resistance',
  'field_carrot_shape' => 'Shape',
  'field_carrot_flavor' => 'Flavor',
  'field_carrot_length' => 'Length',
  'field_carrot_origin' => 'Origin',
  'field_carrot_top_size' => 'Top Size',
  'field_carrot_available' => 'Commercially available',
];
$filters = ['status' => $published, 'type' => $is_carrot];
$bef = [];
foreach ($traits as $name => $label) {
  $id = "{$name}_value";
  $filters[$id] = [
    'id' => $id,
    'table' => "node__$name",
    'field' => $id,
    'plugin_id' => 'list_field',
    'operator' => 'or',
    'value' => [],
    'group' => 1,
    'exposed' => TRUE,
    'expose' => [
      'operator_id' => "{$id}_op",
      'label' => $label,
      'description' => '',
      'use_operator' => FALSE,
      'operator' => "{$id}_op",
      'operator_limit_selection' => FALSE,
      'operator_list' => [],
      'identifier' => $id,
      'required' => FALSE,
      'remember' => FALSE,
      'multiple' => FALSE,
      'remember_roles' => ['authenticated' => 'authenticated'],
      'reduce' => FALSE,
    ],
    'reduce_duplicates' => TRUE,
  ];
  $bef[$id] = $bef_filter;
}

$views = [];
$views['carrot_list'] = [
  'id' => 'carrot_list',
  'label' => 'Carrot list',
  'description' => 'The gallery: every carrot as a photograph tile, filterable by trait. The front page.',
  'base_table' => 'node_field_data',
  'base_field' => 'nid',
  'display' => [
    'default' => [
      'id' => 'default', 'display_title' => 'Default', 'display_plugin' => 'default', 'position' => 0,
      'display_options' => [
        'title' => '',
        'css_class' => 'view-carrot-list',
        'access' => $access,
        'cache' => $cache,
        'query' => ['type' => 'views_query', 'options' => []],
        'pager' => ['type' => 'none', 'options' => ['offset' => 0]],
        // D7: auto-submitting, with the Apply button hidden and an
        // always-present "Clear selections".
        'exposed_form' => ['type' => 'bef', 'options' => [
          'submit_button' => 'Apply',
          'reset_button' => TRUE,
          'reset_button_label' => 'Clear selections',
          'exposed_sorts_label' => 'Sort by',
          'expose_sort_order' => TRUE,
          'sort_asc_label' => 'Asc',
          'sort_desc_label' => 'Desc',
          'bef' => [
            'general' => ['autosubmit' => TRUE, 'autosubmit_exclude_textfield' => FALSE, 'autosubmit_textfield_delay' => 500, 'autosubmit_hide' => TRUE, 'input_required' => FALSE, 'allow_secondary' => FALSE, 'secondary_label' => 'Advanced options', 'secondary_open' => FALSE, 'reset_button_always_show' => TRUE],
            'filter' => $bef,
          ],
        ]],
        'style' => ['type' => 'default', 'options' => ['row_class' => 'carrot-row', 'default_row_class' => TRUE]],
        'row' => ['type' => 'fields', 'options' => ['default_field_elements' => TRUE, 'inline' => [], 'separator' => '', 'hide_empty' => FALSE]],
        'fields' => [
          'field_carrot_primary_image' => $field('field_carrot_primary_image', '', ['type' => 'image', 'settings' => ['image_style' => 'tile_250w', 'image_link' => 'content', 'image_loading' => ['attribute' => 'lazy']], 'click_sort_column' => 'target_id']),
          'title' => $title('', TRUE),
        ],
        'filters' => $filters,
        'filter_groups' => ['operator' => 'AND', 'groups' => [1 => 'AND']],
        'sorts' => $by_title,
        // D7's button, as a link: it set window.location to the export.
        'header' => ['area_text_custom' => ['id' => 'area_text_custom', 'table' => 'views', 'field' => 'area_text_custom', 'plugin_id' => 'text_custom', 'empty' => FALSE, 'content' => '<a class="button" href="/carrots-export">Download All Data</a>']],
        'empty' => ['area_text_custom' => ['id' => 'area_text_custom', 'table' => 'views', 'field' => 'area_text_custom', 'plugin_id' => 'text_custom', 'empty' => TRUE, 'content' => '<p>No results, please try again.</p>']],
      ],
    ],
    'page_1' => [
      'id' => 'page_1', 'display_title' => 'Page', 'display_plugin' => 'page', 'position' => 1,
      'display_options' => ['path' => 'carrots'],
    ],
  ],
];
$views['carrot_export'] = [
  'id' => 'carrot_export',
  'label' => 'Carrot export',
  'description' => 'Every carrot and its traits as a CSV download ("Download All Data" on the gallery).',
  'base_table' => 'node_field_data',
  'base_field' => 'nid',
  'display' => [
    'default' => [
      'id' => 'default', 'display_title' => 'Default', 'display_plugin' => 'default', 'position' => 0,
      'display_options' => [
        'title' => 'Carrot export',
        'access' => $access,
        'cache' => $cache,
        'query' => ['type' => 'views_query', 'options' => []],
        'pager' => ['type' => 'none', 'options' => ['offset' => 0]],
        'exposed_form' => ['type' => 'basic', 'options' => []],
        'style' => ['type' => 'default', 'options' => []],
        'row' => ['type' => 'fields', 'options' => []],
        // D7 column order and headings.
        'fields' => [
          'title' => $title('Name', FALSE),
          'field_carrot_color' => $field('field_carrot_color', 'Color'),
          'field_carrot_available' => $field('field_carrot_available', 'Commercially available'),
          'field_carrot_resistance' => $field('field_carrot_resistance', 'Disease Resistance'),
          'field_carrot_flavor' => $field('field_carrot_flavor', 'Flavor'),
          'field_carrot_length' => $field('field_carrot_length', 'Length'),
          'field_carrot_origin' => $field('field_carrot_origin', 'Origin'),
          'field_carrot_shape' => $field('field_carrot_shape', 'Shape'),
          'field_carrot_top_size' => $field('field_carrot_top_size', 'Top Size'),
        ],
        'filters' => ['status' => $published, 'type' => $is_carrot],
        'filter_groups' => ['operator' => 'AND', 'groups' => [1 => 'AND']],
        'sorts' => $by_title,
      ],
    ],
    'data_export_1' => [
      'id' => 'data_export_1', 'display_title' => 'Data export', 'display_plugin' => 'data_export', 'position' => 1,
      'display_options' => [
        'path' => 'carrots-export',
        'filename' => 'carrot_export.csv',
        'automatic_download' => FALSE,
        'export_method' => 'standard',
        'style' => ['type' => 'data_export', 'options' => [
          'formats' => ['csv' => 'csv'],
          'csv_settings' => ['delimiter' => ',', 'enclosure' => '"', 'escape_char' => '\\', 'strip_tags' => TRUE, 'trim' => TRUE, 'encoding' => 'utf8', 'utf8_bom' => '0', 'use_serializer_encode_only' => FALSE, 'output_header' => TRUE],
        ]],
        'row' => ['type' => 'data_field', 'options' => ['field_options' => []]],
        'displays' => [],
      ],
    ],
  ],
];
foreach ($views as $id => $definition) {
  if ($existing = View::load($id)) {
    $existing->delete();
  }
  View::create($definition + ['status' => TRUE, 'langcode' => 'en', 'module' => 'views', 'tag' => '', 'core' => '10.x'])->save();
  print "view $id\n";
}

// -- Main menu (D7 links and order). ----------------------------------------
$links = [
  ['Home', 'internal:/', -50],
  ['About', 'entity:node/4', -48],
  ['Contact', 'entity:node/5', -47],
  ['Carrot Improvement on eOrganic', 'http://eorganic.info/group/7645', 0],
];
$storage = \Drupal::entityTypeManager()->getStorage('menu_link_content');
foreach ($links as [$label, $uri, $weight]) {
  if (!$storage->loadByProperties(['menu_name' => 'main', 'title' => $label])) {
    MenuLinkContent::create(['title' => $label, 'link' => ['uri' => $uri], 'menu_name' => 'main', 'weight' => $weight, 'expanded' => FALSE])->save();
    print "menu link $label\n";
  }
}

// -- Block layout. ----------------------------------------------------------
foreach (Block::loadMultiple() as $block) {
  if ($block->getTheme() === 'carrots') {
    $block->delete();
  }
}
// id => [plugin, region, weight, settings]. Not carried over from D7: the
// header log in block (log in at /user/login) and an empty "footer" custom
// block.
$blocks = [
  'carrots_branding' => ['system_branding_block', 'branding', 0, ['label' => 'Site branding', 'label_display' => '0', 'use_site_logo' => FALSE, 'use_site_name' => TRUE, 'use_site_slogan' => TRUE]],
  'carrots_main_menu' => ['system_menu_block:main', 'menu', 0, ['label' => 'Main menu', 'label_display' => '0', 'level' => 1, 'depth' => 1, 'expand_all_items' => FALSE]],
  'carrots_messages' => ['system_messages_block', 'content', -10, ['label' => 'Status messages', 'label_display' => '0']],
  'carrots_page_title' => ['page_title_block', 'content', -8, ['label' => 'Page title', 'label_display' => '0']],
  'carrots_local_tasks' => ['local_tasks_block', 'content', -6, ['label' => 'Tabs', 'label_display' => '0', 'primary' => TRUE, 'secondary' => TRUE]],
  'carrots_local_actions' => ['local_actions_block', 'content', -4, ['label' => 'Primary admin actions', 'label_display' => '0']],
  'carrots_content' => ['system_main_block', 'content', 0, ['label' => 'Main page content', 'label_display' => '0']],
];
$definitions = \Drupal::service('plugin.manager.block')->getDefinitions();
foreach ($blocks as $id => [$plugin, $region, $weight, $settings]) {
  Block::create([
    'id' => $id,
    'theme' => 'carrots',
    'plugin' => $plugin,
    'region' => $region,
    'weight' => $weight,
    'settings' => $settings + ['id' => $plugin, 'provider' => $definitions[$plugin]['provider']],
  ])->save();
}
print "blocks\n";

// -- Permissions (D7 role_permission, by D10 name). -------------------------
// On D7 every logged-in account may add and edit carrots and pages; accounts
// are created by administrators only.
$permissions = [
  'anonymous' => ['access content'],
  'authenticated' => [
    'access content',
    'create carrot content', 'edit own carrot content', 'edit any carrot content', 'delete own carrot content',
    'create page content', 'edit own page content', 'edit any page content', 'delete own page content',
    'view carrot revisions', 'view page revisions', 'revert carrot revisions', 'revert page revisions',
    'use text format filtered_html',
    'access user profiles', 'change own username', 'cancel account',
    'access administration pages', 'access toolbar', 'view the administration theme',
  ],
];
$known = \Drupal::service('user.permissions')->getPermissions();
foreach ($permissions as $rid => $names) {
  $role = Role::load($rid);
  foreach ($names as $permission) {
    if (!isset($known[$permission])) {
      print "UNKNOWN permission: $permission\n";
      continue;
    }
    $role->grantPermission($permission);
  }
  $role->save();
}
print "permissions\ndone\n";
