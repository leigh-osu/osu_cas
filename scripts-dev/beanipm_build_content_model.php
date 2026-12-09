<?php

/**
 * @file
 * Build the Bean IPM content model.
 *
 * One-shot, idempotent. Mirrors the D7 pbg-beanipm7 model (machine names,
 * labels, cardinality, widgets): the page type, the four vocabularies it
 * references, and the image items each page carries.
 *
 * D7 held the image items in a field collection (field_images: picture,
 * caption, link). Field Collection has no D10 release; the same three fields
 * sit on an "image" paragraph type here, referenced from the same
 * field_images field.
 *
 * Run with:
 *   ddev drush --uri=https://ddev.beanipm.pbgworks.org \
 *     php:script scripts-dev/beanipm_build_content_model.php
 * then `cex` the result.
 */

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\node\Entity\NodeType;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\taxonomy\Entity\Vocabulary;

// -- Text formats. ----------------------------------------------------------
// Every formatted field is filtered_html on D7 (one body is plain_text). The
// D7 filter order is kept: HTML filter first, then line breaks, then URLs.
// D7 allowed any attribute on an allowed tag; the content only ever uses
// href, so the D10 list names the usual ones.
if (!FilterFormat::load('filtered_html')) {
  FilterFormat::create([
    'format' => 'filtered_html',
    'name' => 'Filtered HTML',
    'weight' => 0,
    'filters' => [
      'filter_html' => ['status' => TRUE, 'weight' => -10, 'settings' => [
        'allowed_html' => '<a href hreflang> <em> <strong> <cite> <blockquote cite> <code> <ul type> <ol start type> <li> <dl> <dt> <dd> <p> <h2 id> <h3 id> <h4 id> <img src alt height width>',
        'filter_html_help' => TRUE,
        'filter_html_nofollow' => FALSE,
      ]],
      'filter_autop' => ['status' => TRUE, 'weight' => 0],
      'filter_url' => ['status' => TRUE, 'weight' => 1, 'settings' => ['filter_url_length' => 72]],
      'filter_htmlcorrector' => ['status' => TRUE, 'weight' => 10],
    ],
  ])->save();
  print "format filtered_html\n";
}

// -- Vocabularies (D7 machine names and labels, verbatim). -----------------
foreach (['bean_types' => 'Bean Types', 'diseases_and_pests' => 'Types of Disease', 'symptoms' => 'Symptoms', 'management' => 'Management'] as $vid => $label) {
  if (!Vocabulary::load($vid)) {
    Vocabulary::create(['vid' => $vid, 'name' => $label])->save();
    print "vocab $vid\n";
  }
}

// -- Content type and paragraph type. ---------------------------------------
if (!NodeType::load('page')) {
  NodeType::create([
    'type' => 'page',
    'name' => 'Page',
    'description' => 'A general page on the site that is static.',
    'display_submitted' => FALSE,
    'new_revision' => TRUE,
  ])->save();
  print "type page\n";
}
if (!ParagraphsType::load('image')) {
  ParagraphsType::create([
    'id' => 'image',
    'label' => 'Image',
    'description' => 'A picture with its caption (D7 field collection "field_images").',
  ])->save();
  print "paragraph type image\n";
}

// -- Fields. ----------------------------------------------------------------
$term = fn(string $vid) => ['handler' => 'default:taxonomy_term', 'handler_settings' => ['target_bundles' => [$vid => $vid], 'auto_create' => FALSE]];
$terms = ['target_type' => 'taxonomy_term'];

// [entity type, bundle, name, type, cardinality, storage settings, label, field settings].
$fields = [
  ['paragraph', 'image', 'field_picture', 'image', 1, ['target_type' => 'file', 'uri_scheme' => 'public'], 'Picture', ['file_directory' => '', 'file_extensions' => 'png gif jpg jpeg', 'max_filesize' => '25 MB', 'alt_field' => TRUE, 'alt_field_required' => FALSE, 'title_field' => FALSE]],
  // Unformatted on D7 (text_processing off).
  ['paragraph', 'image', 'field_caption', 'string_long', 1, [], 'Caption', []],
  ['paragraph', 'image', 'field_link', 'link', 1, [], 'Link', ['link_type' => 17, 'title' => 0]],
  ['node', 'page', 'body', 'text_with_summary', 1, [], 'Body', ['display_summary' => TRUE]],
  ['node', 'page', 'field_secondary_title', 'text_long', 1, [], 'Secondary title', []],
  ['node', 'page', 'field_bean_types', 'entity_reference', -1, $terms, 'Tags', $term('bean_types')],
  ['node', 'page', 'field_symptoms_text', 'text_long', 1, [], 'Symptoms', []],
  ['node', 'page', 'field_factors_favoring', 'text_long', 1, [], 'Factors favoring', []],
  ['node', 'page', 'field_images', 'entity_reference_revisions', -1, ['target_type' => 'paragraph'], 'Images', ['handler' => 'default:paragraph', 'handler_settings' => ['negate' => 0, 'target_bundles' => ['image' => 'image'], 'target_bundles_drag_drop' => ['image' => ['enabled' => TRUE, 'weight' => 0]]]]],
  ['node', 'page', 'field_diagnostics', 'text_long', 1, [], 'Additional Resources', []],
  ['node', 'page', 'field_authors', 'text_long', 1, [], 'Authors', []],
  ['node', 'page', 'field_photo_credits', 'text_long', 1, [], 'Photo credits', []],
  ['node', 'page', 'field_symptoms', 'entity_reference', -1, $terms, 'Symptom tags', $term('symptoms')],
  ['node', 'page', 'field_diseases', 'entity_reference', 1, $terms, 'Diseases and pests', $term('diseases_and_pests')],
  ['node', 'page', 'field_management', 'entity_reference', -1, $terms, 'Management', $term('management')],
];
foreach ($fields as [$entity_type, $bundle, $name, $type, $cardinality, $storage_settings, $label, $settings]) {
  if (!FieldStorageConfig::loadByName($entity_type, $name)) {
    FieldStorageConfig::create(['field_name' => $name, 'entity_type' => $entity_type, 'type' => $type, 'cardinality' => $cardinality, 'settings' => $storage_settings])->save();
    print "storage $entity_type.$name\n";
  }
  if (!FieldConfig::loadByName($entity_type, $bundle, $name)) {
    FieldConfig::create(['field_name' => $name, 'entity_type' => $entity_type, 'bundle' => $bundle, 'label' => $label, 'required' => FALSE, 'settings' => $settings])->save();
    print "field $entity_type.$bundle.$name\n";
  }
}

// -- Edit forms (D7 widgets and order). -------------------------------------
$textarea = ['type' => 'text_textarea', 'settings' => ['rows' => 5]];
$buttons = ['type' => 'options_buttons'];
$forms = [
  'paragraph.image' => [
    'field_picture' => ['type' => 'image_image', 'settings' => ['preview_image_style' => 'thumbnail', 'progress_indicator' => 'throbber']],
    'field_caption' => ['type' => 'string_textarea', 'settings' => ['rows' => 5]],
    'field_link' => ['type' => 'link_default'],
  ],
  'node.page' => [
    'title' => ['type' => 'string_textfield'],
    'field_secondary_title' => $textarea,
    'field_bean_types' => $buttons,
    'field_symptoms_text' => $textarea,
    'body' => ['type' => 'text_textarea_with_summary', 'settings' => ['rows' => 20, 'summary_rows' => 5]],
    'field_factors_favoring' => $textarea,
    'field_images' => ['type' => 'paragraphs', 'settings' => ['title' => 'Image', 'title_plural' => 'Images', 'edit_mode' => 'open', 'add_mode' => 'button', 'form_display_mode' => 'default', 'default_paragraph_type' => 'image']],
    'field_diagnostics' => $textarea,
    'field_authors' => $textarea,
    'field_photo_credits' => $textarea,
    'field_symptoms' => $buttons,
    'field_diseases' => $buttons,
    'field_management' => $buttons,
    'path' => ['type' => 'path'],
  ],
];
foreach ($forms as $key => $widgets) {
  [$entity_type, $bundle] = explode('.', $key);
  $form = EntityFormDisplay::load("$key.default") ?? EntityFormDisplay::create(['targetEntityType' => $entity_type, 'bundle' => $bundle, 'mode' => 'default', 'status' => TRUE]);
  $weight = 0;
  foreach ($widgets as $name => $widget) {
    $form->setComponent($name, $widget + ['weight' => $weight++]);
  }
  foreach (['promote', 'sticky', 'created', 'uid'] as $hidden) {
    $form->removeComponent($hidden);
  }
  $form->save();
  print "form display $key\n";
}
print "done\n";
