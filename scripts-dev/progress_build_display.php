<?php

/**
 * @file
 * Configure how the Progress Archive displays its content.
 *
 * One-shot, idempotent; run after progress_build_content_model.php and after
 * the content migrations (the footer and Subscribe blocks are content):
 *   ddev drush --uri=https://ddev.archive.progress.oregonstate.edu \
 *     php:script scripts-dev/progress_build_display.php
 * then `cex` the result.
 *
 * Sets: node view displays (full and teaser), paragraph displays, the
 * manzanita block layout, site name/front page/404, the issue outline (book)
 * settings, and the two custom blocks carried over from D7.
 */

use Drupal\block\Entity\Block;
use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\Core\Entity\Entity\EntityViewDisplay;

$config = \Drupal::configFactory();

// -- Site settings. ---------------------------------------------------------
$config->getEditable('system.site')
  ->set('name', 'Progress Archive')
  ->set('page.front', '/back-issues')
  // D7's site_404.
  ->set('page.404', '/node/2881')
  ->save();

// Every type that sits in an issue outline may be placed in one.
$config->getEditable('book.settings')
  ->set('allowed_types', ['article', 'depth_of_field', 'food_curriculum', 'food_issue_menu_item', 'multimedia_lightbox', 'oap_focus_subject', 'oap_magazine', 'oap_sections', 'timeline_date'])
  ->set('child_type', 'article')
  ->set('block.navigation.mode', 'book pages')
  ->save();

// -- Node displays. ---------------------------------------------------------
$image = fn(string $style = '', string $link = '') => ['type' => 'image', 'label' => 'hidden', 'settings' => ['image_style' => $style, 'image_link' => $link]];
$text = ['type' => 'text_default', 'label' => 'hidden'];
$string = ['type' => 'string', 'label' => 'hidden'];
$terms = ['type' => 'entity_reference_label', 'label' => 'hidden', 'settings' => ['link' => TRUE]];
$paragraphs = ['type' => 'entity_reference_revisions_entity_view', 'label' => 'hidden', 'settings' => ['view_mode' => 'default']];

// Story types share one full layout: header, deck, sub title, byline, body,
// sidebars, topics, then the related videos and the outline navigation.
$story = [
  'field_story_header' => $image(),
  'field_deck' => $text,
  'field_sub_title' => $string,
  'field_author' => $terms,
  'body' => $text,
  'field_sidebar' => $paragraphs,
  'field_article_url' => ['type' => 'link', 'label' => 'hidden'],
  'field_magazine_file' => ['type' => 'file_default', 'label' => 'hidden'],
  'field_topics' => $terms,
  'progress_children' => [],
  'progress_timeline' => [],
  'progress_curriculum' => [],
  'progress_videos' => [],
];
$full = [
  'article' => $story,
  'oap_sections' => $story,
  'oap_focus_subject' => $story,
  'food_issue_menu_item' => $story,
  'oap_magazine' => [
    'progress_carousel' => [],
    'progress_depth_of_field' => [],
    'progress_stories' => [],
    'progress_videos' => [],
  ],
  'depth_of_field' => [
    'field_depth_photo' => $image('900x900'),
    'field_photo_credit' => $string,
    'field_deck' => $text,
    'field_depth_description' => $text,
  ],
  'food_curriculum' => [
    'field_curriculum_category' => ['type' => 'list_default', 'label' => 'inline'],
    'field_curriculum_file' => ['type' => 'file_default', 'label' => 'hidden'],
  ],
  'multimedia_lightbox' => [
    'field_multimedia_deck' => $string,
    'field_youtube_video' => ['type' => 'link', 'label' => 'hidden'],
  ],
  'timeline_date' => [
    'field_timeline_dates' => ['type' => 'datetime_custom', 'label' => 'hidden', 'settings' => ['date_format' => 'Y']],
    'field_timeline_media_image' => $image('timeline_nojs'),
    'field_timeline_caption_text' => $string,
    'field_timeline_credit_text' => $string,
    'body' => $text,
    'field_timeline_media_link' => ['type' => 'link', 'label' => 'hidden'],
  ],
  'page' => ['body' => $text],
];
// Teasers (topic and author listings): thumbnail and deck; the node template
// prints the linked title.
$teaser = [
  'field_teaser_image' => $image('issue_thumbnail', 'content'),
  'field_deck' => $text,
];

$apply = function (string $entity_type, string $bundle, string $mode, array $components) {
  $display = EntityViewDisplay::load("$entity_type.$bundle.$mode")
    ?? EntityViewDisplay::create(['targetEntityType' => $entity_type, 'bundle' => $bundle, 'mode' => $mode, 'status' => TRUE]);
  foreach (array_keys($display->getComponents()) as $name) {
    if (!isset($components[$name])) {
      $display->removeComponent($name);
    }
  }
  $weight = 0;
  foreach ($components as $name => $options) {
    // Only fields the bundle has (the story layout is shared by four types).
    $definitions = \Drupal::service('entity_field.manager')->getFieldDefinitions($entity_type, $bundle);
    $extra = \Drupal::service('entity_field.manager')->getExtraFields($entity_type, $bundle)['display'] ?? [];
    if (!isset($definitions[$name]) && !isset($extra[$name])) {
      continue;
    }
    $display->setComponent($name, $options + ['weight' => $weight++]);
  }
  $display->save();
};
foreach ($full as $bundle => $components) {
  $apply('node', $bundle, 'default', $components);
}
foreach (['article', 'oap_sections', 'oap_focus_subject', 'food_issue_menu_item'] as $bundle) {
  $apply('node', $bundle, 'teaser', $teaser);
}
$apply('paragraph', 'sidebar', 'default', [
  'field_sidebar_sub_title' => $string,
  'field_sidebar_body' => $text,
]);
$apply('paragraph', 'gallery', 'default', [
  'field_gallery_image' => $image('gallery_preview'),
  'field_gallery_caption' => $text,
  'field_gallery_attribution' => $string,
]);
print "displays\n";

// -- Custom blocks carried over from D7. ------------------------------------
if (!BlockContentType::load('basic')) {
  BlockContentType::create(['id' => 'basic', 'label' => 'Basic block', 'revision' => FALSE])->save();
  block_content_add_body_field('basic');
}
$content_blocks = [
  // D7 extension_footer_contact.
  'e7a3c1d2-5b64-4f0e-9a51-0c6f2b7d1a01' => ['Contact Info', '<p><strong>Contact Info</strong></p><p>Extension &amp; Experiment<br>Station Communications<br>422 Kerr Administration<br>Corvallis, OR 97331</p><p>(541) 737-3311</p>'],
  // D7 block 4.
  'e7a3c1d2-5b64-4f0e-9a51-0c6f2b7d1a02' => ['Subscribe', '<p><a class="btn btn-primary" href="/subscribe">Subscribe to the Progress email list</a></p>'],
];
$repository = \Drupal::service('entity.repository');
foreach ($content_blocks as $uuid => [$info, $body]) {
  if (!$repository->loadEntityByUuid('block_content', $uuid)) {
    BlockContent::create([
      'uuid' => $uuid,
      'type' => 'basic',
      'info' => $info,
      'body' => ['value' => $body, 'format' => 'full_html'],
    ])->save();
    print "block content $info\n";
  }
}

// -- manzanita block layout. ------------------------------------------------
foreach (['manzanita_admin', 'manzanita_tools'] as $id) {
  if ($block = Block::load($id)) {
    $block->delete();
  }
}
$story_pages = ['id' => 'entity_bundle:node', 'negate' => FALSE, 'context_mapping' => ['node' => '@node.node_route_context:node'], 'bundles' => array_combine(
  ['article', 'depth_of_field', 'food_curriculum', 'food_issue_menu_item', 'oap_focus_subject', 'oap_sections', 'timeline_date'],
  ['article', 'depth_of_field', 'food_curriculum', 'food_issue_menu_item', 'oap_focus_subject', 'oap_sections', 'timeline_date'],
)];
$blocks = [
  'manzanita_main_menu' => ['system_menu_block:main', 'primary_menu', 0, ['label' => 'Main navigation', 'label_display' => '0', 'level' => 1, 'depth' => 2, 'expand_all_items' => TRUE], []],
  'manzanita_content' => ['system_main_block', 'content', 0, ['label' => 'Main page content', 'label_display' => '0'], []],
  'manzanita_issue_cover' => ['osu_progress_issue_cover', 'sidebar', 0, ['label' => 'Issue cover', 'label_display' => '0'], []],
  'manzanita_subscribe' => ['block_content:e7a3c1d2-5b64-4f0e-9a51-0c6f2b7d1a02', 'sidebar', 1, ['label' => 'Subscribe', 'label_display' => '0'], []],
  'manzanita_issue_contents' => ['osu_progress_issue_contents', 'sidebar', 2, ['label' => 'In this issue', 'label_display' => '0'], ['entity_bundle:node' => $story_pages]],
  'manzanita_footer_contact' => ['block_content:e7a3c1d2-5b64-4f0e-9a51-0c6f2b7d1a01', 'footer', 0, ['label' => 'Contact Info', 'label_display' => '0'], []],
];
foreach ($blocks as $id => [$plugin, $region, $weight, $settings, $visibility]) {
  $block = Block::load($id) ?? Block::create(['id' => $id, 'theme' => 'manzanita', 'plugin' => $plugin]);
  $block->setRegion($region)->setWeight($weight);
  $block->set('settings', $settings + ['id' => $plugin, 'provider' => explode(':', $plugin)[0] === 'block_content' ? 'block_content' : ($block->getPlugin()->getPluginDefinition()['provider'] ?? 'system')]);
  $block->set('visibility', $visibility);
  $block->save();
}
print "blocks\n";

print "done\n";
