<?php

/**
 * @file
 * Configure how Organic Variety Trial Reports displays its content.
 *
 * One-shot, idempotent; run after varietytrials_build_content_model.php:
 *   ddev drush --uri=https://ddev.varietytrials.eorganic.info \
 *     php:script scripts-dev/varietytrials_build_display.php
 * then `cex` the result.
 *
 * Sets: site name/slogan/front page, themes, the trial report display, the
 * Reports and Projects views (D7 views of the same names and paths), the
 * block layout, search and anonymous permissions.
 */

use Drupal\block\Entity\Block;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\user\Entity\Role;
use Drupal\views\Entity\View;

$config = \Drupal::configFactory();

// -- Site settings (D7 variables). ------------------------------------------
$config->getEditable('system.site')
  ->set('name', 'Organic Variety Trial Reports')
  ->set('slogan', 'Collected reports from around the U.S. on organic crop performance')
  ->set('mail', 'noreply@mail.drupal.oregonstate.edu')
  ->set('page.front', '/reports')
  ->save();
$config->getEditable('system.date')->set('timezone.default', 'America/Los_Angeles')->save();
// D7 user_register = 0: administrators only.
$config->getEditable('user.settings')->set('register', 'admin_only')->save();

\Drupal::service('theme_installer')->install(['varietytrials', 'claro']);
$config->getEditable('system.theme')->set('default', 'varietytrials')->set('admin', 'claro')->save();
$config->getEditable('node.settings')->set('use_admin_theme', TRUE)->save();

// -- Trial report display (D7 order and label positions). -------------------
$terms = ['type' => 'entity_reference_label', 'label' => 'inline', 'settings' => ['link' => TRUE]];
$components = [
  'field_description' => ['type' => 'text_default', 'label' => 'hidden'],
  'field_tags' => $terms,
  'field_location' => ['type' => 'list_default', 'label' => 'inline'],
  'field_publication_date' => ['type' => 'number_integer', 'label' => 'inline', 'settings' => ['thousand_separator' => '', 'prefix_suffix' => TRUE]],
  'field_report' => ['type' => 'file_default', 'label' => 'inline', 'settings' => ['use_description_as_link_text' => TRUE]],
  'field_project' => $terms,
  'field_institution' => $terms,
];
$display = EntityViewDisplay::load('node.trial_report.default') ?? EntityViewDisplay::create(['targetEntityType' => 'node', 'bundle' => 'trial_report', 'mode' => 'default', 'status' => TRUE]);
$weight = 0;
foreach ($components as $name => $component) {
  $display->setComponent($name, $component + ['weight' => $weight++]);
}
$display->removeComponent('links');
$display->save();
print "node display\n";

// -- Views. -----------------------------------------------------------------
$field = fn(string $name, array $extra = []) => $extra + [
  'id' => $name,
  'table' => "node__$name",
  'field' => $name,
  'plugin_id' => 'field',
  'label' => '',
  'element_label_colon' => FALSE,
];
$title = ['id' => 'title', 'table' => 'node_field_data', 'field' => 'title', 'entity_type' => 'node', 'entity_field' => 'title', 'plugin_id' => 'field', 'label' => '', 'element_label_colon' => FALSE, 'type' => 'string', 'settings' => ['link_to_entity' => TRUE]];
$location = $field('field_location', [
  'label' => 'Location(s)',
  'element_label_colon' => TRUE,
  'element_label_type' => 'div',
  'element_label_class' => 'location-label',
  'element_wrapper_type' => 'div',
  'element_wrapper_class' => 'location-entry',
  'type' => 'list_default',
  'group_rows' => TRUE,
  'multi_type' => 'separator',
  'separator' => ', ',
]);
$report = $field('field_report', ['type' => 'file_default', 'settings' => ['use_description_as_link_text' => TRUE], 'group_rows' => TRUE, 'multi_type' => 'separator', 'separator' => ', ']);
$published = ['id' => 'status', 'table' => 'node_field_data', 'field' => 'status', 'entity_type' => 'node', 'entity_field' => 'status', 'plugin_id' => 'boolean', 'value' => '1', 'group' => 1];
$is_report = ['id' => 'type', 'table' => 'node_field_data', 'field' => 'type', 'entity_type' => 'node', 'entity_field' => 'type', 'plugin_id' => 'bundle', 'value' => ['trial_report' => 'trial_report'], 'group' => 1];
$by_title = ['title' => ['id' => 'title', 'table' => 'node_field_data', 'field' => 'title', 'entity_type' => 'node', 'entity_field' => 'title', 'plugin_id' => 'standard', 'order' => 'ASC']];
$expose = fn(string $id, string $label, string $identifier) => [
  'operator_id' => "{$id}_op",
  'label' => $label,
  'description' => '',
  'use_operator' => FALSE,
  'operator' => "{$id}_op",
  'operator_limit_selection' => FALSE,
  'operator_list' => [],
  // D7 query-string names, so bookmarked filter URLs keep working.
  'identifier' => $identifier,
  'required' => FALSE,
  'remember' => FALSE,
  'multiple' => FALSE,
  'remember_roles' => ['authenticated' => 'authenticated'],
  'reduce' => FALSE,
];
$bef_filter = ['plugin_id' => 'default', 'advanced' => ['sort_options' => FALSE, 'rewrite' => ['filter_rewrite_values' => ''], 'collapsible' => FALSE, 'is_secondary' => FALSE, 'no_reset' => FALSE]];
$menu = fn(string $label, int $weight) => ['type' => 'normal', 'title' => $label, 'description' => '', 'weight' => $weight, 'expanded' => FALSE, 'menu_name' => 'main', 'parent' => '', 'context' => '0'];
$access = ['type' => 'perm', 'options' => ['perm' => 'access content']];
$cache = ['type' => 'tag', 'options' => []];

$views = [];
$views['reports'] = [
  'id' => 'reports',
  'label' => 'Reports',
  'description' => 'Every trial report, filterable by crop and location. The front page.',
  'base_table' => 'node_field_data',
  'base_field' => 'nid',
  'display' => [
    'default' => [
      'id' => 'default', 'display_title' => 'Default', 'display_plugin' => 'default', 'position' => 0,
      'display_options' => [
        'title' => 'Reports',
        'css_class' => 'view-reports report-page',
        'access' => $access,
        'cache' => $cache,
        'query' => ['type' => 'views_query', 'options' => []],
        'pager' => ['type' => 'none', 'options' => ['offset' => 0]],
        // D7: Better Exposed Filters, auto-submitting with the Filter button
        // hidden and an always-present "Clear".
        'exposed_form' => ['type' => 'bef', 'options' => [
          'submit_button' => 'Filter',
          'reset_button' => TRUE,
          'reset_button_label' => 'Clear',
          'exposed_sorts_label' => 'Sort by',
          'expose_sort_order' => TRUE,
          'sort_asc_label' => 'Asc',
          'sort_desc_label' => 'Desc',
          'bef' => [
            'general' => ['autosubmit' => TRUE, 'autosubmit_exclude_textfield' => FALSE, 'autosubmit_textfield_delay' => 500, 'autosubmit_hide' => TRUE, 'input_required' => FALSE, 'allow_secondary' => FALSE, 'secondary_label' => 'Advanced options', 'secondary_open' => FALSE, 'reset_button_always_show' => TRUE],
            'filter' => ['field_tags_target_id' => $bef_filter, 'field_location_value' => $bef_filter],
          ],
        ]],
        // Each row is one accordion panel headed by the report title; the
        // template is osu_varietytrials' accordion.
        'style' => ['type' => 'default', 'options' => ['row_class' => '', 'default_row_class' => TRUE]],
        'row' => ['type' => 'fields', 'options' => ['default_field_elements' => TRUE, 'inline' => ['title' => 'title', 'view_node' => 'view_node'], 'separator' => ' &mdash; ', 'hide_empty' => FALSE]],
        'fields' => [
          'title' => $title,
          // D7 said "See more and comment"; the comments were Disqus, which
          // is not carried over.
          'view_node' => ['id' => 'view_node', 'table' => 'node', 'field' => 'view_node', 'entity_type' => 'node', 'plugin_id' => 'entity_link', 'label' => '', 'element_label_colon' => FALSE, 'text' => 'See more', 'output_url_as_text' => FALSE, 'absolute' => FALSE],
          'field_location' => $location,
          'field_report' => $report,
        ],
        'filters' => [
          'status' => $published,
          'type' => $is_report,
          'field_tags_target_id' => ['id' => 'field_tags_target_id', 'table' => 'node__field_tags', 'field' => 'field_tags_target_id', 'plugin_id' => 'taxonomy_index_tid', 'operator' => 'or', 'value' => [], 'group' => 1, 'exposed' => TRUE, 'expose' => $expose('field_tags_target_id', 'Crops', 'field_tags_tid'), 'type' => 'select', 'limit' => TRUE, 'vid' => 'variety_trial_tags', 'hierarchy' => FALSE, 'error_message' => TRUE, 'reduce_duplicates' => TRUE],
          'field_location_value' => ['id' => 'field_location_value', 'table' => 'node__field_location', 'field' => 'field_location_value', 'plugin_id' => 'list_field', 'operator' => 'or', 'value' => [], 'group' => 1, 'exposed' => TRUE, 'expose' => $expose('field_location_value', 'Location', 'field_location_value'), 'reduce_duplicates' => TRUE],
        ],
        'filter_groups' => ['operator' => 'AND', 'groups' => [1 => 'AND']],
        'sorts' => $by_title,
        'empty' => ['area_text_custom' => ['id' => 'area_text_custom', 'table' => 'views', 'field' => 'area_text_custom', 'plugin_id' => 'text_custom', 'empty' => TRUE, 'content' => 'No results']],
      ],
    ],
    'page' => [
      'id' => 'page', 'display_title' => 'Page', 'display_plugin' => 'page', 'position' => 1,
      'display_options' => ['path' => 'reports', 'menu' => $menu('Reports', 0)],
    ],
    'feed' => [
      'id' => 'feed', 'display_title' => 'Feed', 'display_plugin' => 'feed', 'position' => 2,
      'display_options' => [
        'path' => 'reports.xml',
        'pager' => ['type' => 'some', 'options' => ['items_per_page' => 10, 'offset' => 0]],
        'style' => ['type' => 'rss', 'options' => ['grouping' => [], 'uses_fields' => FALSE, 'description' => '']],
        'row' => ['type' => 'node_rss', 'options' => ['relationship' => 'none', 'view_mode' => 'default']],
        'sorts' => ['created' => ['id' => 'created', 'table' => 'node_field_data', 'field' => 'created', 'entity_type' => 'node', 'entity_field' => 'created', 'plugin_id' => 'date', 'order' => 'DESC']],
        'defaults' => ['sorts' => FALSE],
        'displays' => ['default' => 'default', 'page' => 'page'],
      ],
    ],
  ],
];
$views['projects'] = [
  'id' => 'projects',
  'label' => 'Projects',
  'description' => 'Trial reports that belong to a project, grouped by project.',
  'base_table' => 'node_field_data',
  'base_field' => 'nid',
  'display' => [
    'default' => [
      'id' => 'default', 'display_title' => 'Default', 'display_plugin' => 'default', 'position' => 0,
      'display_options' => [
        'title' => 'Projects',
        'css_class' => 'view-projects',
        'access' => $access,
        'cache' => $cache,
        'query' => ['type' => 'views_query', 'options' => []],
        'pager' => ['type' => 'none', 'options' => ['offset' => 0]],
        'exposed_form' => ['type' => 'basic', 'options' => []],
        // One accordion panel per project (the grouping field), headed by
        // the project name.
        'style' => ['type' => 'default', 'options' => ['grouping' => [['field' => 'field_project', 'rendered' => TRUE, 'rendered_strip' => TRUE]], 'row_class' => '', 'default_row_class' => TRUE]],
        'row' => ['type' => 'fields', 'options' => ['default_field_elements' => TRUE, 'inline' => [], 'separator' => '', 'hide_empty' => FALSE]],
        'fields' => [
          'field_project' => $field('field_project', ['exclude' => TRUE, 'type' => 'entity_reference_label', 'settings' => ['link' => FALSE], 'group_rows' => TRUE, 'multi_type' => 'separator', 'separator' => ', ']),
          'title' => $title,
          'field_location' => $location,
          'field_report' => $report,
        ],
        'filters' => [
          'status' => $published,
          'type' => $is_report,
          'field_project_target_id' => ['id' => 'field_project_target_id', 'table' => 'node__field_project', 'field' => 'field_project_target_id', 'plugin_id' => 'taxonomy_index_tid', 'operator' => 'not empty', 'value' => [], 'group' => 1, 'type' => 'select', 'limit' => TRUE, 'vid' => 'project', 'hierarchy' => FALSE],
        ],
        'filter_groups' => ['operator' => 'AND', 'groups' => [1 => 'AND']],
        'sorts' => $by_title,
      ],
    ],
    'page_1' => [
      'id' => 'page_1', 'display_title' => 'By project', 'display_plugin' => 'page', 'position' => 1,
      'display_options' => ['path' => 'projects', 'menu' => $menu('Projects', 1)],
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

// -- Block layout. ----------------------------------------------------------
foreach (Block::loadMultiple() as $block) {
  if ($block->getTheme() === 'varietytrials') {
    $block->delete();
  }
}
// id => [plugin, region, weight, settings].
$blocks = [
  'varietytrials_search' => ['search_form_block', 'user_second', 0, ['label' => 'Search', 'label_display' => '0', 'page_id' => 'node_search']],
  'varietytrials_branding' => ['system_branding_block', 'branding', 0, ['label' => 'Site branding', 'label_display' => '0', 'use_site_logo' => FALSE, 'use_site_name' => TRUE, 'use_site_slogan' => TRUE]],
  'varietytrials_main_menu' => ['system_menu_block:main', 'menu', 0, ['label' => 'Main menu', 'label_display' => '0', 'level' => 1, 'depth' => 1, 'expand_all_items' => FALSE]],
  'varietytrials_messages' => ['system_messages_block', 'content', -10, ['label' => 'Status messages', 'label_display' => '0']],
  'varietytrials_page_title' => ['page_title_block', 'content', -8, ['label' => 'Page title', 'label_display' => '0']],
  'varietytrials_local_tasks' => ['local_tasks_block', 'content', -6, ['label' => 'Tabs', 'label_display' => '0', 'primary' => TRUE, 'secondary' => TRUE]],
  'varietytrials_local_actions' => ['local_actions_block', 'content', -4, ['label' => 'Primary admin actions', 'label_display' => '0']],
  'varietytrials_content' => ['system_main_block', 'content', 0, ['label' => 'Main page content', 'label_display' => '0']],
  'varietytrials_footer' => ['osu_varietytrials_footer', 'footer_first', 0, ['label' => 'Footer', 'label_display' => '0']],
  'varietytrials_logo' => ['osu_varietytrials_logo', 'footer_second', 0, ['label' => 'Logo', 'label_display' => '0']],
];
$definitions = \Drupal::service('plugin.manager.block')->getDefinitions();
foreach ($blocks as $id => [$plugin, $region, $weight, $settings]) {
  Block::create([
    'id' => $id,
    'theme' => 'varietytrials',
    'plugin' => $plugin,
    'region' => $region,
    'weight' => $weight,
    'settings' => $settings + ['id' => $plugin, 'provider' => $definitions[$plugin]['provider']],
  ])->save();
}
print "blocks\n";

// -- Permissions. -----------------------------------------------------------
foreach (['anonymous', 'authenticated'] as $rid) {
  $role = Role::load($rid);
  foreach (['access content', 'search content'] as $permission) {
    $role->grantPermission($permission);
  }
  $role->save();
}
print "permissions\ndone\n";
