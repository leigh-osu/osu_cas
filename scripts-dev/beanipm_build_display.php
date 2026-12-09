<?php

/**
 * @file
 * Configure how Bean IPM displays its content.
 *
 * One-shot, idempotent; run after beanipm_build_content_model.php:
 *   ddev drush --uri=https://ddev.beanipm.pbgworks.org \
 *     php:script scripts-dev/beanipm_build_display.php
 * then `cex` the result.
 *
 * Sets: site name/slogan/front page, themes, the picture image style, the
 * page and image displays, the views (D7 views of the same names
 * and paths), the block layout, URL alias patterns, roles and permissions.
 */

use Drupal\block\Entity\Block;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\Serialization\Yaml;
use Drupal\image\Entity\ImageStyle;
use Drupal\pathauto\Entity\PathautoPattern;
use Drupal\user\Entity\Role;
use Drupal\views\Entity\View;

$config = \Drupal::configFactory();

// -- Site settings (D7 variables). ------------------------------------------
$config->getEditable('system.site')
  ->set('name', 'Bean IPM')
  ->set('slogan', 'Legume ipmPIPE Diagnostic Series')
  ->set('mail', 'noreply@mail.drupal.oregonstate.edu')
  ->set('page.front', '/home-page')
  ->save();
$config->getEditable('system.date')->set('timezone.default', 'America/Los_Angeles')->save();
// D7 user_register = 0: administrators only.
$config->getEditable('system.performance')->set('cache.page.max_age', 86400)->save();
$config->getEditable('user.settings')->set('register', 'admin_only')->save();

\Drupal::service('theme_installer')->install(['beanipm', 'claro']);
$config->getEditable('system.theme')->set('default', 'beanipm')->set('admin', 'claro')->save();
$config->getEditable('node.settings')->set('use_admin_theme', TRUE)->save();

// -- Pictures. -------------------------------------------------------------
// D7 used the Picture module with four scaled styles (600 / 520 / 700 / 880
// wide, one per layout width), but printed the 600px "mobile" source first
// with a media query that always matches, so every browser that understands
// <picture> has only ever shown the 600px version. That is what is carried
// over: one image style, under its D7 name.
if (!ImageStyle::load('picture_custom_user_mobile_1x')) {
  $style = ImageStyle::create(['name' => 'picture_custom_user_mobile_1x', 'label' => 'Picture (600 wide)']);
  $style->addImageEffect(['id' => 'image_scale', 'weight' => 0, 'data' => ['width' => 600, 'height' => NULL, 'upscale' => FALSE]]);
  $style->save();
  print "image style picture_custom_user_mobile_1x\n";
}
$picture = fn(string $loading) => ['type' => 'image', 'settings' => ['image_style' => 'picture_custom_user_mobile_1x', 'image_link' => '', 'image_loading' => ['attribute' => $loading]]];

// -- Displays (D7 order and label positions). -------------------------------
$text = fn(string $label) => ['type' => 'text_default', 'label' => $label];
$displays = [
  'paragraph.image' => [
    'show' => [
      'field_picture' => $picture('lazy') + ['label' => 'hidden'],
      'field_caption' => ['type' => 'basic_string', 'label' => 'hidden'],
    ],
    // The link is only used by the home page view, as on D7.
    'hide' => ['field_link'],
  ],
  'node.page' => [
    'show' => [
      'field_secondary_title' => $text('hidden'),
      'field_bean_types' => ['type' => 'entity_reference_label', 'label' => 'inline', 'settings' => ['link' => TRUE]],
      'field_symptoms_text' => $text('above'),
      'body' => $text('hidden'),
      'field_factors_favoring' => $text('above'),
      'field_images' => ['type' => 'entity_reference_revisions_entity_view', 'label' => 'hidden', 'settings' => ['view_mode' => 'default', 'link' => '']],
      'field_diagnostics' => $text('above'),
      'field_authors' => $text('above'),
      'field_photo_credits' => $text('above'),
    ],
    // The three classification fields drive the listings; D7 hid them too.
    'hide' => ['field_diseases', 'field_symptoms', 'field_management', 'links'],
  ],
];
foreach ($displays as $key => $spec) {
  [$entity_type, $bundle] = explode('.', $key);
  $display = EntityViewDisplay::load("$key.default") ?? EntityViewDisplay::create(['targetEntityType' => $entity_type, 'bundle' => $bundle, 'mode' => 'default', 'status' => TRUE]);
  $weight = 0;
  foreach ($spec['show'] as $name => $component) {
    $display->setComponent($name, $component + ['weight' => $weight++]);
  }
  foreach ($spec['hide'] as $name) {
    $display->removeComponent($name);
  }
  $display->save();
  print "display $key\n";
}

// -- Views. -----------------------------------------------------------------
$menu = fn(string $label, int $weight) => ['type' => 'normal', 'title' => $label, 'description' => '', 'weight' => $weight, 'expanded' => FALSE, 'menu_name' => 'main', 'parent' => '', 'context' => '0'];
$access = ['type' => 'perm', 'options' => ['perm' => 'access content']];
$cache = ['type' => 'tag', 'options' => []];
$query = ['type' => 'views_query', 'options' => []];
$no_pager = ['type' => 'none', 'options' => ['offset' => 0]];
$basic_form = ['type' => 'basic', 'options' => []];
$fields_row = ['type' => 'fields', 'options' => ['default_field_elements' => TRUE, 'inline' => [], 'separator' => '', 'hide_empty' => FALSE]];
$grouped = fn(string $field) => ['type' => 'default', 'options' => ['grouping' => [['field' => $field, 'rendered' => TRUE, 'rendered_strip' => TRUE]], 'row_class' => '', 'default_row_class' => TRUE]];
$ungrouped = ['type' => 'default', 'options' => ['grouping' => [], 'row_class' => '', 'default_row_class' => TRUE]];

// Node fields, optionally reached through a relationship.
$title = fn(string $relationship = 'none') => ['id' => 'title', 'table' => 'node_field_data', 'field' => 'title', 'relationship' => $relationship, 'entity_type' => 'node', 'entity_field' => 'title', 'plugin_id' => 'field', 'label' => '', 'element_label_colon' => FALSE, 'type' => 'string', 'settings' => ['link_to_entity' => TRUE]];
$published = fn(string $relationship = 'none') => ['id' => 'status', 'table' => 'node_field_data', 'field' => 'status', 'relationship' => $relationship, 'entity_type' => 'node', 'entity_field' => 'status', 'plugin_id' => 'boolean', 'value' => '1', 'group' => 1];
$by_title = ['id' => 'title', 'table' => 'node_field_data', 'field' => 'title', 'entity_type' => 'node', 'entity_field' => 'title', 'plugin_id' => 'standard', 'order' => 'ASC'];
// Term name, as a hidden field to group on and as a sort.
$term_name = fn(string $relationship = 'none') => ['id' => 'name', 'table' => 'taxonomy_term_field_data', 'field' => 'name', 'relationship' => $relationship, 'entity_type' => 'taxonomy_term', 'entity_field' => 'name', 'plugin_id' => 'term_name', 'label' => '', 'exclude' => TRUE, 'element_label_colon' => FALSE, 'type' => 'string', 'settings' => ['link_to_entity' => FALSE], 'convert_spaces' => FALSE];
$by_term_name = fn(string $relationship = 'none') => ['id' => 'name', 'table' => 'taxonomy_term_field_data', 'field' => 'name', 'relationship' => $relationship, 'entity_type' => 'taxonomy_term', 'entity_field' => 'name', 'plugin_id' => 'standard', 'order' => 'ASC'];
$in_vocabulary = fn(string $vid) => ['id' => 'vid', 'table' => 'taxonomy_term_field_data', 'field' => 'vid', 'entity_type' => 'taxonomy_term', 'entity_field' => 'vid', 'plugin_id' => 'bundle', 'operator' => 'in', 'value' => [$vid => $vid], 'group' => 1];
// Pages that carry a term, from the term (D7 "reverse_field_*_node").
$pages_tagged = fn(string $field) => ['id' => "reverse__node__$field", 'table' => 'taxonomy_term_field_data', 'field' => "reverse__node__$field", 'relationship' => 'none', 'entity_type' => 'taxonomy_term', 'plugin_id' => 'entity_reverse', 'admin_label' => $field, 'required' => TRUE];
// The image items of a page, and the file behind each picture.
$image_items = ['id' => 'field_images', 'table' => 'node__field_images', 'field' => 'field_images', 'relationship' => 'none', 'plugin_id' => 'standard', 'admin_label' => 'image item from field_images', 'required' => TRUE];
$picture_file = ['id' => 'field_picture_target_id', 'table' => 'paragraph__field_picture', 'field' => 'field_picture_target_id', 'relationship' => 'field_images', 'plugin_id' => 'standard', 'admin_label' => 'image from field_picture', 'required' => TRUE];
$file_column = fn(string $name, string $label, array $extra = []) => $extra + ['id' => $name, 'table' => 'file_managed', 'field' => $name, 'relationship' => 'field_picture_target_id', 'entity_type' => 'file', 'entity_field' => $name === 'extension' ? 'filename' : $name, 'plugin_id' => 'field', 'label' => $label, 'element_label_colon' => FALSE];

// A term listing: one card per term of a vocabulary, holding the pages
// tagged with it through $field. Terms run alphabetically and pages in the
// order they were written, as they came out on D7.
$term_listing = fn(string $vid, string $field) => [
  'relationships' => ["reverse__node__$field" => $pages_tagged($field)],
  'fields' => ['name' => $term_name(), 'title' => $title("reverse__node__$field")],
  'filters' => ['vid' => $in_vocabulary($vid), 'status' => $published("reverse__node__$field")],
  'filter_groups' => ['operator' => 'AND', 'groups' => [1 => 'AND']],
  'sorts' => [
    'name' => $by_term_name(),
    'nid' => ['id' => 'nid', 'table' => 'node_field_data', 'field' => 'nid', 'relationship' => "reverse__node__$field", 'entity_type' => 'node', 'entity_field' => 'nid', 'plugin_id' => 'standard', 'order' => 'ASC'],
  ],
];
$display = fn(string $id, string $title, string $plugin, int $position, array $options) => ['id' => $id, 'display_title' => $title, 'display_plugin' => $plugin, 'position' => $position, 'display_options' => $options];
$page = fn(string $path, array $extra = [], string $id = 'page', int $position = 1) => $display($id, 'Page', 'page', $position, ['path' => $path] + $extra);

$views = [];

// Pests: pages under their type of disease or pest.
$views['diseases'] = [
  'id' => 'diseases',
  'label' => 'Diseases',
  'description' => 'Pages grouped by type of disease or pest. The Pests page.',
  'base_table' => 'node_field_data',
  'base_field' => 'nid',
  'display' => [
    'default' => $display('default', 'Default', 'default', 0, [
      'title' => 'Diseases and Pests',
      'css_class' => 'view-diseases',
      'access' => $access,
      'cache' => $cache,
      'query' => $query,
      'pager' => $no_pager,
      'exposed_form' => $basic_form,
      'style' => $grouped('name'),
      'row' => $fields_row,
      // D7 reached the term through the taxonomy index limited to this
      // vocabulary; the field relationship is the same set of rows.
      'relationships' => ['field_diseases' => ['id' => 'field_diseases', 'table' => 'node__field_diseases', 'field' => 'field_diseases', 'relationship' => 'none', 'plugin_id' => 'standard', 'admin_label' => 'term', 'required' => TRUE]],
      'fields' => ['name' => $term_name('field_diseases'), 'title' => $title()],
      'filters' => ['status' => $published()],
      'filter_groups' => ['operator' => 'AND', 'groups' => [1 => 'AND']],
      'sorts' => ['name' => $by_term_name('field_diseases'), 'title' => $by_title],
    ]),
    'page' => $page('pests', ['menu' => $menu('Pests', -49)]),
  ],
];

// Symptoms and Management: the same listing over two vocabularies.
$management = $term_listing('management', 'field_management');
$views['symptoms_vocab'] = [
  'id' => 'symptoms_vocab',
  'label' => 'symptoms vocab',
  'description' => 'Pages grouped by symptom (Symptoms) and by management topic (Management).',
  'base_table' => 'taxonomy_term_field_data',
  'base_field' => 'tid',
  'display' => [
    'default' => $display('default', 'Default', 'default', 0, [
      'title' => 'Symptoms of Disease and Damage',
      'css_class' => 'view-symptoms-vocab',
      'access' => $access,
      'cache' => $cache,
      'query' => $query,
      'pager' => $no_pager,
      'exposed_form' => $basic_form,
      'style' => $grouped('name'),
      'row' => $fields_row,
    ] + $term_listing('symptoms', 'field_symptoms')),
    'page' => $page('symptoms', ['menu' => $menu('Symptoms', -48)]),
    'page_1' => $page('management', [
      'title' => 'Management of Legume',
      'menu' => $menu('Management', -47),
      'defaults' => ['title' => FALSE, 'relationships' => FALSE, 'fields' => FALSE, 'filters' => FALSE, 'filter_groups' => FALSE, 'sorts' => FALSE],
    ] + $management, 'page_1', 2),
  ],
];

// Home: the three banner images of page 1, each linked to its listing.
$views['home_page'] = [
  'id' => 'home_page',
  'label' => 'Home page',
  'description' => 'The banner images held by the "Home page for now" page (node 1), each linked to its listing. The front page.',
  'base_table' => 'node_field_data',
  'base_field' => 'nid',
  'display' => [
    'default' => $display('default', 'Default', 'default', 0, [
      'css_class' => 'view-home-page',
      'access' => $access,
      'cache' => $cache,
      'query' => $query,
      'pager' => ['type' => 'some', 'options' => ['items_per_page' => 10, 'offset' => 0]],
      'exposed_form' => $basic_form,
      'style' => $ungrouped,
      'row' => $fields_row,
      'relationships' => ['field_images' => $image_items],
      'fields' => [
        'field_link' => ['id' => 'field_link', 'table' => 'paragraph__field_link', 'field' => 'field_link', 'relationship' => 'field_images', 'plugin_id' => 'field', 'label' => '', 'exclude' => TRUE, 'element_label_colon' => FALSE, 'type' => 'link', 'settings' => ['trim_length' => NULL, 'url_only' => TRUE, 'url_plain' => TRUE, 'rel' => '0', 'target' => '0']],
        'field_picture' => ['id' => 'field_picture', 'table' => 'paragraph__field_picture', 'field' => 'field_picture', 'relationship' => 'field_images', 'plugin_id' => 'field', 'label' => '', 'element_label_colon' => FALSE, 'alter' => ['make_link' => TRUE, 'path' => '{{ field_link }}']] + $picture('eager'),
      ],
      'filters' => [
        'status' => $published(),
        'nid' => ['id' => 'nid', 'table' => 'node_field_data', 'field' => 'nid', 'entity_type' => 'node', 'entity_field' => 'nid', 'plugin_id' => 'numeric', 'operator' => '=', 'value' => ['value' => '1', 'min' => '', 'max' => ''], 'group' => 1],
      ],
      'filter_groups' => ['operator' => 'AND', 'groups' => [1 => 'AND']],
      'sorts' => ['delta' => ['id' => 'delta', 'table' => 'node__field_images', 'field' => 'delta', 'plugin_id' => 'standard', 'order' => 'ASC']],
    ]),
    'page' => $page('home-page', ['menu' => $menu('Home', -50)]),
  ],
];

// All Content: every page's title and images on one page (unlinked review
// page on D7, kept at the same path).
$views['all_content'] = [
  'id' => 'all_content',
  'label' => 'All Content',
  'description' => 'Every page with its images, numbered, for review.',
  'base_table' => 'node_field_data',
  'base_field' => 'nid',
  'display' => [
    'default' => $display('default', 'Default', 'default', 0, [
      'title' => 'All Content',
      'css_class' => 'view-all-content',
      'access' => $access,
      'cache' => $cache,
      'query' => $query,
      'pager' => $no_pager,
      'exposed_form' => $basic_form,
      'style' => $ungrouped,
      'row' => $fields_row,
      'fields' => [
        'counter' => ['id' => 'counter', 'table' => 'views', 'field' => 'counter', 'plugin_id' => 'counter', 'label' => '', 'element_label_colon' => FALSE, 'counter_start' => 1],
        'title' => $title(),
        'field_images' => ['id' => 'field_images', 'table' => 'node__field_images', 'field' => 'field_images', 'plugin_id' => 'field', 'label' => '', 'element_label_colon' => FALSE, 'type' => 'entity_reference_revisions_entity_view', 'settings' => ['view_mode' => 'default', 'link' => ''], 'group_rows' => TRUE, 'delta_limit' => 0, 'multi_type' => 'separator', 'separator' => ''],
      ],
      'filters' => ['status' => $published()],
      'filter_groups' => ['operator' => 'AND', 'groups' => [1 => 'AND']],
      'sorts' => ['title' => $by_title],
    ]),
    'page' => $page('all-content'),
  ],
];

// image-review: every picture with its file name and size, largest first
// (unlinked review page on D7, kept at the same path).
$views['image_review'] = [
  'id' => 'image_review',
  'label' => 'image-review',
  'description' => 'Every picture with its page, file name and size, largest first.',
  'base_table' => 'node_field_data',
  'base_field' => 'nid',
  'display' => [
    'default' => $display('default', 'Default', 'default', 0, [
      'title' => 'image-review',
      'css_class' => 'view-image-review',
      'access' => $access,
      'cache' => $cache,
      'query' => $query,
      'pager' => $no_pager,
      'exposed_form' => $basic_form,
      'style' => ['type' => 'table', 'options' => ['grouping' => [], 'row_class' => '', 'default_row_class' => TRUE, 'columns' => ['title' => 'title', 'field_picture' => 'field_picture', 'filename' => 'filename', 'extension' => 'extension', 'filesize' => 'filesize', 'edit_node' => 'edit_node'], 'default' => '-1', 'info' => [], 'override' => TRUE, 'sticky' => FALSE, 'summary' => '', 'empty_table' => FALSE, 'caption' => '', 'description' => '']],
      'row' => ['type' => 'fields', 'options' => []],
      // Not required, as on D7: a page without images still gets its row.
      'relationships' => ['field_images' => ['required' => FALSE] + $image_items, 'field_picture_target_id' => ['required' => FALSE] + $picture_file],
      'fields' => [
        'title' => $title(),
        'field_picture' => ['id' => 'field_picture', 'table' => 'paragraph__field_picture', 'field' => 'field_picture', 'relationship' => 'field_images', 'plugin_id' => 'field', 'label' => 'Picture', 'element_label_colon' => FALSE, 'type' => 'image', 'settings' => ['image_style' => 'thumbnail', 'image_link' => '', 'image_loading' => ['attribute' => 'lazy']]],
        'filename' => $file_column('filename', '', ['type' => 'string', 'settings' => ['link_to_entity' => FALSE]]),
        'extension' => $file_column('extension', 'Extension', ['plugin_id' => 'file_extension', 'extension_detect_tar' => FALSE]),
        'filesize' => $file_column('filesize', 'Size', ['type' => 'file_size']),
        'edit_node' => ['id' => 'edit_node', 'table' => 'node', 'field' => 'edit_node', 'entity_type' => 'node', 'plugin_id' => 'entity_link_edit', 'label' => '', 'element_label_colon' => FALSE, 'text' => 'Edit page', 'output_url_as_text' => FALSE, 'absolute' => FALSE],
      ],
      'filters' => ['status' => $published()],
      'filter_groups' => ['operator' => 'AND', 'groups' => [1 => 'AND']],
      'sorts' => ['filesize' => ['id' => 'filesize', 'table' => 'file_managed', 'field' => 'filesize', 'relationship' => 'field_picture_target_id', 'entity_type' => 'file', 'entity_field' => 'filesize', 'plugin_id' => 'standard', 'order' => 'DESC']],
    ]),
    'page' => $page('image-review'),
  ],
];

// Term pages. D7 overrode the stock taxonomy_term view: page titles only,
// under a heading for each classification vocabulary the listed pages are
// tagged in. Core's view is the starting point (argument, access, filters,
// sorts); the row, grouping and pager follow D7. No RSS feed.
$term_view = Yaml::decode(file_get_contents(DRUPAL_ROOT . '/core/modules/taxonomy/config/optional/views.view.taxonomy_term.yml'));
unset($term_view['uuid'], $term_view['_core'], $term_view['display']['feed_1']);
$options = &$term_view['display']['default']['display_options'];
$options['css_class'] = 'view-taxonomy-term';
$options['pager'] = $no_pager;
// Grouped on the vocabulary id. osu_beanipm prints the vocabulary name as
// the heading: the label formatter is empty for visitors, who cannot "view"
// a vocabulary.
$options['style'] = ['type' => 'default', 'options' => ['grouping' => [['field' => 'vid', 'rendered' => FALSE, 'rendered_strip' => FALSE]], 'row_class' => '', 'default_row_class' => TRUE]];
$options['row'] = $fields_row;
$options['header'] = [];
$options['relationships'] = [
  'term_node_tid' => ['id' => 'term_node_tid', 'table' => 'node_field_data', 'field' => 'term_node_tid', 'relationship' => 'none', 'plugin_id' => 'node_term_data', 'admin_label' => 'term', 'required' => FALSE, 'vids' => ['management', 'symptoms', 'diseases_and_pests']],
];
$options['fields'] = [
  'title' => $title(),
  'vid' => ['id' => 'vid', 'table' => 'taxonomy_term_field_data', 'field' => 'vid', 'relationship' => 'term_node_tid', 'entity_type' => 'taxonomy_term', 'entity_field' => 'vid', 'plugin_id' => 'field', 'label' => '', 'exclude' => TRUE, 'element_label_colon' => FALSE, 'type' => 'entity_reference_label', 'settings' => ['link' => FALSE]],
];
unset($options);
$views['taxonomy_term'] = $term_view;

foreach ($views as $id => $definition) {
  if ($existing = View::load($id)) {
    $existing->delete();
  }
  View::create($definition + ['status' => TRUE, 'langcode' => 'en', 'module' => 'views', 'tag' => '', 'core' => '10.x'])->save();
  print "view $id\n";
}

// The stock /node listing keeps its page but loses its RSS feed (/rss.xml).
if ($frontpage = View::load('frontpage')) {
  $displays = $frontpage->get('display');
  if (isset($displays['feed_1'])) {
    unset($displays['feed_1']);
    $frontpage->set('display', $displays)->save();
    print "view frontpage: feed removed\n";
  }
}

// -- Block layout (D7 had the main content block and nothing else). --------
foreach (Block::loadMultiple() as $block) {
  if ($block->getTheme() === 'beanipm') {
    $block->delete();
  }
}
// id => [plugin, region, weight, settings].
$blocks = [
  'beanipm_branding' => ['system_branding_block', 'branding', 0, ['label' => 'Site branding', 'label_display' => '0', 'use_site_logo' => FALSE, 'use_site_name' => TRUE, 'use_site_slogan' => TRUE]],
  'beanipm_main_menu' => ['system_menu_block:main', 'menu', 0, ['label' => 'Main menu', 'label_display' => '0', 'level' => 1, 'depth' => 1, 'expand_all_items' => FALSE]],
  'beanipm_messages' => ['system_messages_block', 'content', -10, ['label' => 'Status messages', 'label_display' => '0']],
  'beanipm_page_title' => ['page_title_block', 'content', -8, ['label' => 'Page title', 'label_display' => '0']],
  'beanipm_local_tasks' => ['local_tasks_block', 'content', -6, ['label' => 'Tabs', 'label_display' => '0', 'primary' => TRUE, 'secondary' => TRUE]],
  'beanipm_local_actions' => ['local_actions_block', 'content', -4, ['label' => 'Primary admin actions', 'label_display' => '0']],
  'beanipm_content' => ['system_main_block', 'content', 0, ['label' => 'Main page content', 'label_display' => '0']],
];
$definitions = \Drupal::service('plugin.manager.block')->getDefinitions();
foreach ($blocks as $id => [$plugin, $region, $weight, $settings]) {
  Block::create([
    'id' => $id,
    'theme' => 'beanipm',
    'plugin' => $plugin,
    'region' => $region,
    'weight' => $weight,
    'settings' => $settings + ['id' => $plugin, 'provider' => $definitions[$plugin]['provider']],
  ])->save();
}
print "blocks\n";

// -- URL alias patterns (D7 Pathauto patterns, verbatim). -------------------
$patterns = [
  'page' => ['Content', 'canonical_entities:node', '[node:title]'],
  'term' => ['Taxonomy term', 'canonical_entities:taxonomy_term', '[term:vocabulary]/[term:name]'],
];
foreach ($patterns as $id => [$label, $type, $pattern]) {
  if (!PathautoPattern::load($id)) {
    PathautoPattern::create(['id' => $id, 'label' => $label, 'type' => $type, 'pattern' => $pattern, 'weight' => 0])->save();
    print "pathauto pattern $id\n";
  }
}

// -- Roles and permissions (D7 role_permission, in D10 terms). --------------
$available = array_keys(\Drupal::service('user.permissions')->getPermissions());
$grant = function (string $rid, array $permissions) use ($available): void {
  $role = Role::load($rid);
  foreach (array_intersect($permissions, $available) as $permission) {
    $role->grantPermission($permission);
  }
  $role->save();
  if ($unknown = array_diff($permissions, $available)) {
    print "  $rid: no such permission: " . implode(', ', $unknown) . "\n";
  }
};
$grant('anonymous', ['access content']);
$grant('authenticated', ['access content', 'use text format filtered_html']);
// The D7 "editor" role. Its one holder is a blocked account that was not
// migrated, so nobody has it yet.
if (!Role::load('editor')) {
  Role::create(['id' => 'editor', 'label' => 'editor', 'weight' => 2])->save();
  print "role editor\n";
}
$grant('editor', [
  'access administration pages', 'access toolbar', 'access content overview', 'access user profiles',
  'administer blocks', 'administer menu', 'administer nodes', 'administer taxonomy', 'change own username',
  'create page content', 'edit any page content', 'edit own page content', 'delete any page content', 'delete own page content',
  'create url aliases', 'view page revisions', 'revert page revisions', 'view own unpublished content',
  'view the administration theme', 'use text format filtered_html',
]);
print "permissions\ndone\n";
