<?php

/**
 * @file
 * Build the Progress Archive content model.
 *
 * One-shot, idempotent. Mirrors the D7 oap-archive field model (machine names,
 * cardinality, lengths, allowed values, vocabulary targets) for every field
 * that actually holds data in D7. Differences from D7, all deliberate:
 *   - field collections (field_sidebar, field_gallery) become paragraph types
 *     of the same names;
 *   - YouTube references (file_entity youtube:// files on field_article_videos
 *     and video_embed_field on field_youtube_video) become link fields;
 *   - field_magazine_ref (node_reference) becomes an entity reference;
 *   - empty D7 fields (abstract, coverage, story_source), the constant
 *     field_language ("en" everywhere) and the unused book/feed/video types
 *     are not built; stylesheet_overlay nodes become module CSS.
 *
 * Run with:
 *   ddev drush --uri=https://ddev.archive.progress.oregonstate.edu \
 *     php:script scripts-dev/progress_build_content_model.php
 * then `cex` the result.
 */

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\image\Entity\ImageStyle;
use Drupal\node\Entity\NodeType;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\taxonomy\Entity\Vocabulary;

// -- Vocabularies (D7 machine names and labels, verbatim). -----------------
$vocabularies = [
  'issue' => 'Issue',
  'topics' => 'Topics',
  'authors' => 'Authors',
  'sections' => 'Sections',
  'menu_page' => 'Menu Page',
];
foreach ($vocabularies as $vid => $label) {
  if (!Vocabulary::load($vid)) {
    Vocabulary::create(['vid' => $vid, 'name' => $label])->save();
    print "vocab $vid\n";
  }
}

// -- Content types (D7 machine names and labels, verbatim). -----------------
$types = [
  'oap_magazine' => ['OAP Magazine', 'One issue of the magazine: cover, volume and number. The root of the issue outline.'],
  'article' => ['OAP Article', 'A feature story in an issue.'],
  'oap_sections' => ['OAP Sections', 'A department piece in an issue: Update, Profile, Editor\'s Note and so on.'],
  'oap_focus_subject' => ['Focus Subjects', 'A focus-subject landing piece in an issue.'],
  'food_issue_menu_item' => ['Food Issue Menu Item', 'A dish on the Winter 2014 food issue menu.'],
  'food_curriculum' => ['Food for Thought Curriculum', 'A downloadable classroom activity from the food issue.'],
  'depth_of_field' => ['Depth of Field', 'The full-page photograph that closes an issue.'],
  'multimedia_lightbox' => ['Multimedia Lightbox', 'A video shown in a lightbox on an issue.'],
  'timeline_date' => ['Timeline Date', 'One entry on the land-grant legacy timeline.'],
  'page' => ['Basic page', 'Static content such as About Us.'],
];
foreach ($types as $type => [$name, $description]) {
  if (!NodeType::load($type)) {
    NodeType::create([
      'type' => $type,
      'name' => $name,
      'description' => $description,
      'display_submitted' => FALSE,
      'new_revision' => TRUE,
    ])->save();
    print "type $type\n";
  }
}

// -- Paragraph types (were D7 field collections). ---------------------------
foreach (['sidebar' => 'Sidebar', 'gallery' => 'Gallery image'] as $id => $label) {
  if (!ParagraphsType::load($id)) {
    ParagraphsType::create(['id' => $id, 'label' => $label])->save();
    print "paragraph type $id\n";
  }
}

// -- Field storages. --------------------------------------------------------
// name => [entity type, field type, cardinality, storage settings].
$term = fn(string $vid) => ['target_type' => 'taxonomy_term'];
$storages = [
  // node.
  'field_deck' => ['node', 'text_long', 1, []],
  'field_sub_title' => ['node', 'string', 1, ['max_length' => 1000]],
  'field_teaser_image' => ['node', 'image', 1, []],
  'field_story_header' => ['node', 'image', 1, []],
  'field_story_header_include' => ['node', 'boolean', 1, []],
  'field_article_image' => ['node', 'image', -1, []],
  'field_article_videos' => ['node', 'link', -1, []],
  'field_article_url' => ['node', 'link', 1, []],
  'field_magazine_file' => ['node', 'file', 1, []],
  'field_magazine_ref' => ['node', 'entity_reference', 1, ['target_type' => 'node']],
  'field_issue' => ['node', 'entity_reference', 1, ['target_type' => 'taxonomy_term']],
  'field_topics' => ['node', 'entity_reference', -1, ['target_type' => 'taxonomy_term']],
  'field_author' => ['node', 'entity_reference', -1, ['target_type' => 'taxonomy_term']],
  'field_menu_page' => ['node', 'entity_reference', 1, ['target_type' => 'taxonomy_term']],
  'field_release_date' => ['node', 'timestamp', 1, []],
  'field_keywords' => ['node', 'string_long', 1, []],
  'field_sidebar' => ['node', 'entity_reference_revisions', -1, ['target_type' => 'paragraph']],
  'field_gallery' => ['node', 'entity_reference_revisions', -1, ['target_type' => 'paragraph']],
  'field_gallery_description' => ['node', 'text_long', 1, []],
  'field_section_header' => ['node', 'list_string', 1, ['allowed_values' => [
    'Update' => 'Update',
    'Profile' => 'Profile',
    "Editor's Note" => "Editor's Note",
    'Looking Ahead' => 'Looking Ahead',
    'Depth of Field' => 'Depth of Field',
    'Those Who Feed Us' => 'Those Who Feed Us',
    'Food for Thought Curriculum' => 'Food for Thought Curriculum',
  ]]],
  'field_cover_image' => ['node', 'image', 1, []],
  'field_current_issue' => ['node', 'list_string', 1, ['allowed_values' => ['yes' => 'yes', 'no' => 'no']]],
  'field_volume' => ['node', 'integer', 1, []],
  'field_number' => ['node', 'list_integer', 1, ['allowed_values' => [1 => '1', 2 => '2', 3 => '3', 4 => '4']]],
  'field_curriculum_category' => ['node', 'list_string', -1, ['allowed_values' => [
    'Agricultural Sciences' => 'Agricultural Sciences',
    'Art' => 'Art',
    'Food Science' => 'Food Science',
    'General Science' => 'General Science',
    'Language Arts' => 'Language Arts',
    'Reading Comp' => 'Reading Comp',
  ]]],
  'field_curriculum_display_order' => ['node', 'integer', 1, []],
  'field_curriculum_file' => ['node', 'file', 1, []],
  'field_depth_photo' => ['node', 'image', 1, []],
  'field_depth_thumbnail' => ['node', 'image', 1, []],
  'field_depth_description' => ['node', 'text_long', 1, []],
  'field_photo_credit' => ['node', 'string', 1, ['max_length' => 1000]],
  'field_multimedia_deck' => ['node', 'string', 1, ['max_length' => 120]],
  'field_youtube_video' => ['node', 'link', 1, []],
  'field_timeline_dates' => ['node', 'datetime', 1, ['datetime_type' => 'date']],
  'field_timeline_caption_text' => ['node', 'string', 1, ['max_length' => 255]],
  'field_timeline_credit_text' => ['node', 'string', 1, ['max_length' => 255]],
  'field_timeline_media_image' => ['node', 'image', 1, []],
  'field_timeline_media_link' => ['node', 'link', 1, []],
  // paragraph.
  'field_sidebar_sub_title' => ['paragraph', 'string', 1, ['max_length' => 255]],
  'field_sidebar_body' => ['paragraph', 'text_long', 1, []],
  'field_gallery_image' => ['paragraph', 'image', 1, []],
  'field_gallery_caption' => ['paragraph', 'text_long', 1, []],
  'field_gallery_attribution' => ['paragraph', 'string', 1, ['max_length' => 255]],
];
foreach ($storages as $name => [$entity_type, $type, $cardinality, $settings]) {
  if (!FieldStorageConfig::loadByName($entity_type, $name)) {
    FieldStorageConfig::create([
      'field_name' => $name,
      'entity_type' => $entity_type,
      'type' => $type,
      'cardinality' => $cardinality,
      'settings' => $settings,
    ])->save();
    print "storage $entity_type.$name\n";
  }
}

// -- Field instances. -------------------------------------------------------
// Labels are the D7 instance labels. Per-field handler settings by name.
$labels = [
  'body' => 'Body',
  'field_deck' => 'Deck',
  'field_sub_title' => 'Sub Title',
  'field_teaser_image' => 'Teaser Image',
  'field_story_header' => 'Story Header',
  'field_story_header_include' => 'Include story header',
  'field_article_image' => 'Article Image',
  'field_article_videos' => 'Article Videos',
  'field_article_url' => 'Article URL',
  'field_magazine_file' => 'Magazine File',
  'field_magazine_ref' => 'Magazine',
  'field_issue' => 'Issue',
  'field_topics' => 'Topics',
  'field_author' => 'Author',
  'field_menu_page' => 'Menu Page',
  'field_release_date' => 'Release Date',
  'field_keywords' => 'Keywords',
  'field_sidebar' => 'Sidebar',
  'field_gallery' => 'Gallery',
  'field_gallery_description' => 'Gallery Description',
  'field_section_header' => 'Section Header',
  'field_cover_image' => 'Cover Image',
  'field_current_issue' => 'Current Issue',
  'field_volume' => 'Volume',
  'field_number' => 'Number',
  'field_curriculum_category' => 'Category',
  'field_curriculum_display_order' => 'Display Order',
  'field_curriculum_file' => 'File',
  'field_depth_photo' => 'Photo',
  'field_depth_thumbnail' => 'Thumbnail',
  'field_depth_description' => 'Description',
  'field_photo_credit' => 'Photo Credit',
  'field_multimedia_deck' => 'Deck',
  'field_youtube_video' => 'YouTube Video',
  'field_timeline_dates' => 'Date',
  'field_timeline_caption_text' => 'Caption',
  'field_timeline_credit_text' => 'Credit',
  'field_timeline_media_image' => 'Media Image',
  'field_timeline_media_link' => 'Media Link',
  'field_sidebar_sub_title' => 'Sub Title',
  'field_sidebar_body' => 'Body',
  'field_gallery_image' => 'Image',
  'field_gallery_caption' => 'Caption',
  'field_gallery_attribution' => 'Attribution',
];
$handler = [
  'field_magazine_ref' => ['handler' => 'default:node', 'handler_settings' => ['target_bundles' => ['oap_magazine' => 'oap_magazine']]],
  'field_issue' => ['handler' => 'default:taxonomy_term', 'handler_settings' => ['target_bundles' => ['issue' => 'issue']]],
  'field_topics' => ['handler' => 'default:taxonomy_term', 'handler_settings' => ['target_bundles' => ['topics' => 'topics']]],
  'field_author' => ['handler' => 'default:taxonomy_term', 'handler_settings' => ['target_bundles' => ['authors' => 'authors']]],
  'field_menu_page' => ['handler' => 'default:taxonomy_term', 'handler_settings' => ['target_bundles' => ['menu_page' => 'menu_page']]],
  'field_sidebar' => ['handler' => 'default:paragraph', 'handler_settings' => ['target_bundles' => ['sidebar' => 'sidebar']]],
  'field_gallery' => ['handler' => 'default:paragraph', 'handler_settings' => ['target_bundles' => ['gallery' => 'gallery']]],
  'field_magazine_file' => ['file_extensions' => 'pdf', 'file_directory' => 'issue'],
  'field_curriculum_file' => ['file_extensions' => 'pdf doc docx', 'file_directory' => 'curriculum'],
];
// The D7 instances, minus fields that hold no data there.
$instances = [
  'node' => [
    'article' => ['body', 'field_deck', 'field_sub_title', 'field_teaser_image', 'field_story_header', 'field_story_header_include', 'field_article_image', 'field_article_videos', 'field_article_url', 'field_magazine_file', 'field_magazine_ref', 'field_issue', 'field_topics', 'field_author', 'field_release_date', 'field_keywords', 'field_sidebar', 'field_gallery', 'field_gallery_description'],
    'oap_sections' => ['body', 'field_deck', 'field_sub_title', 'field_teaser_image', 'field_story_header', 'field_article_image', 'field_section_header', 'field_magazine_ref', 'field_issue', 'field_topics', 'field_author'],
    'oap_focus_subject' => ['body', 'field_deck', 'field_sub_title', 'field_teaser_image', 'field_story_header', 'field_magazine_ref', 'field_issue', 'field_topics', 'field_author'],
    'food_issue_menu_item' => ['body', 'field_deck', 'field_teaser_image', 'field_story_header', 'field_magazine_ref', 'field_issue', 'field_topics', 'field_author', 'field_menu_page'],
    'food_curriculum' => ['field_curriculum_category', 'field_curriculum_display_order', 'field_curriculum_file'],
    'depth_of_field' => ['field_deck', 'field_depth_photo', 'field_depth_thumbnail', 'field_depth_description', 'field_photo_credit', 'field_issue'],
    'multimedia_lightbox' => ['field_multimedia_deck', 'field_youtube_video', 'field_issue'],
    'oap_magazine' => ['field_cover_image', 'field_current_issue', 'field_volume', 'field_number', 'field_issue'],
    'timeline_date' => ['body', 'field_timeline_dates', 'field_timeline_caption_text', 'field_timeline_credit_text', 'field_timeline_media_image', 'field_timeline_media_link', 'field_magazine_ref', 'field_issue'],
    'page' => ['body'],
  ],
  'paragraph' => [
    'sidebar' => ['field_sidebar_sub_title', 'field_sidebar_body'],
    'gallery' => ['field_gallery_image', 'field_gallery_caption', 'field_gallery_attribution'],
  ],
];
foreach ($instances as $entity_type => $bundles) {
  foreach ($bundles as $bundle => $fields) {
    foreach ($fields as $name) {
      if ($name === 'body') {
        if (!FieldConfig::loadByName('node', $bundle, 'body')) {
          node_add_body_field(NodeType::load($bundle));
          print "field node.$bundle.body\n";
        }
        continue;
      }
      if (FieldConfig::loadByName($entity_type, $bundle, $name)) {
        continue;
      }
      $settings = $handler[$name] ?? [];
      $type = $storages[$name][1];
      if ($type === 'image') {
        $settings += ['file_extensions' => 'png gif jpg jpeg webp', 'alt_field_required' => FALSE, 'title_field' => TRUE, 'file_directory' => 'issue'];
      }
      if ($type === 'link') {
        $settings += ['link_type' => 16, 'title' => 1];
      }
      FieldConfig::create([
        'field_name' => $name,
        'entity_type' => $entity_type,
        'bundle' => $bundle,
        'label' => $labels[$name],
        'settings' => $settings,
      ])->save();
      print "field $entity_type.$bundle.$name\n";
    }
  }
}

// -- Default form and view displays: every field, sensible core widgets. ----
$widgets = [
  'image' => 'image_image',
  'file' => 'file_generic',
  'link' => 'link_default',
  'text_long' => 'text_textarea',
  'text_with_summary' => 'text_textarea_with_summary',
  'string' => 'string_textfield',
  'string_long' => 'string_textarea',
  'boolean' => 'boolean_checkbox',
  'integer' => 'number',
  'list_string' => 'options_select',
  'list_integer' => 'options_select',
  'timestamp' => 'datetime_timestamp',
  'datetime' => 'datetime_default',
  'entity_reference' => 'options_select',
  'entity_reference_revisions' => 'paragraphs',
];
foreach ($instances as $entity_type => $bundles) {
  foreach ($bundles as $bundle => $fields) {
    $form = EntityFormDisplay::load("$entity_type.$bundle.default")
      ?? EntityFormDisplay::create(['targetEntityType' => $entity_type, 'bundle' => $bundle, 'mode' => 'default', 'status' => TRUE]);
    $view = EntityViewDisplay::load("$entity_type.$bundle.default")
      ?? EntityViewDisplay::create(['targetEntityType' => $entity_type, 'bundle' => $bundle, 'mode' => 'default', 'status' => TRUE]);
    $weight = 1;
    foreach ($fields as $name) {
      $type = $name === 'body' ? 'text_with_summary' : $storages[$name][1];
      if (!$form->getComponent($name)) {
        $widget = $widgets[$type];
        // Author and topic lists are long or multi-valued: autocomplete.
        if (in_array($name, ['field_author', 'field_magazine_ref'], TRUE)) {
          $widget = 'entity_reference_autocomplete';
        }
        $form->setComponent($name, ['type' => $widget, 'weight' => $weight]);
      }
      if (!$view->getComponent($name)) {
        $view->setComponent($name, ['label' => 'hidden', 'weight' => $weight]);
      }
      $weight++;
    }
    $form->save();
    $view->save();
  }
}

// -- Image styles (D7 definitions; machine names without hyphens). ----------
// Story bodies carry hard-coded derivative URLs for 260x260, 900x900,
// gallery_preview and full_width_image, so those names must not change.
$styles = [
  '260x260' => ['260x260 Article Images', 'image_scale', ['width' => 260, 'height' => 260, 'upscale' => FALSE]],
  '900x900' => ['900x900', 'image_scale', ['width' => 900, 'height' => 900, 'upscale' => FALSE]],
  'issue_thumbnail' => ['Issue thumbnail', 'image_scale', ['width' => 109, 'height' => 73, 'upscale' => FALSE]],
  'video_thumbnail' => ['Video thumbnail', 'image_scale_and_crop', ['width' => 195, 'height' => 105]],
  'gallery_image' => ['Gallery image', 'image_scale', ['width' => 900, 'height' => 900, 'upscale' => FALSE]],
  'gallery_preview' => ['Gallery preview', 'image_scale', ['width' => 260, 'height' => NULL, 'upscale' => FALSE]],
  'full_width_image' => ['Full-width image', 'image_scale', ['width' => 860, 'height' => 860, 'upscale' => FALSE]],
  'timeline_nojs' => ['Timeline', 'image_scale', ['width' => 320, 'height' => NULL, 'upscale' => FALSE]],
];
foreach ($styles as $id => [$label, $effect, $data]) {
  if (!ImageStyle::load($id)) {
    $style = ImageStyle::create(['name' => $id, 'label' => $label]);
    $style->addImageEffect(['id' => $effect, 'weight' => 1, 'data' => $data]);
    $style->save();
    print "image style $id\n";
  }
}

print "done\n";
