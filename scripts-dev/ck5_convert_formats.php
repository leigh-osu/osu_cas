<?php

/**
 * @file
 * Converts text formats from CKEditor 4 to CKEditor 5, one format at a time.
 *
 * Usage:
 *   drush scr scripts-dev/ck5_convert_formats.php -- text_and_links basic_html
 *   drush scr scripts-dev/ck5_convert_formats.php -- --apply basic_html
 *
 * Without --apply nothing is saved: the script prints the editor settings,
 * the allowed-HTML change and any validation errors. The toolbars are the
 * CAS ones defined below, not core's guess and not the osu_standard profile's
 * (its update 10036 skips any format already on CKEditor 5).
 *
 * The allowed-HTML list of a filtered format is rebuilt from what the enabled
 * plugins provide, which is what the CKEditor 5 admin form does on save and
 * what its validation demands.
 */

use Drupal\ckeditor5\HTMLRestrictions;
use Drupal\ckeditor5\Plugin\Editor\CKEditor5;
use Drupal\Component\Serialization\Yaml;
use Drupal\editor\Entity\Editor;

$args = $extra ?? [];
$apply = in_array('--apply', $args, TRUE);
$ids = array_values(array_diff($args, ['--apply']));

$linkit = ['linkit_enabled' => TRUE, 'linkit_profile' => 'default'];

$definitions = [
  // Bold, italic and links, nothing else. No source editing: the format has
  // never had it.
  'text_and_links' => [
    'modules' => ['ckeditor_link_styles'],
    'image_upload' => ['status' => FALSE],
    'settings' => [
      'toolbar' => [
        'items' => ['bold', 'italic', 'removeFormat', '|', 'link'],
      ],
      'plugins' => [
        'linkit_extension' => $linkit,
        // Advanced links is on for every format with a link button; no
        // extra link attributes here.
        'editor_advanced_link_link' => ['enabled_attributes' => []],
        // Link styles is likewise on wherever there is a link button; this
        // format offers none.
        'ckeditor_link_styles_linkStyles' => ['styles' => []],
      ],
    ],
  ],
  // The CKEditor 4 toolbar button for button, minus what has no CKEditor 5
  // counterpart (Scayt; DrupalFile, which no installed module provided).
  // Tags the old allowed-HTML list carried without a button stay editable in
  // source view so stored content keeps rendering as it does now.
  'basic_html' => [
    'modules' => ['ckeditor5_plugin_pack', 'ckeditor5_plugin_pack_bookmark', 'ckeditor_link_styles'],
    'image_upload' => ['status' => FALSE],
    'settings' => [
      'toolbar' => [
        'items' => [
          'bold', 'italic', 'superscript', 'subscript', 'removeFormat',
          '|', 'undo', 'redo',
          '|', 'alignment',
          '|', 'link', 'bookmark',
          '|', 'bulletedList', 'numberedList', 'outdent', 'indent',
          '|', 'blockQuote', 'horizontalLine',
          '|', 'heading',
          '|', 'sourceEditing',
        ],
      ],
      'plugins' => [
        'linkit_extension' => $linkit,
        'ckeditor5_alignment' => [
          'enabled_alignments' => ['left', 'center', 'right', 'justify'],
        ],
        'ckeditor5_heading' => [
          'enabled_headings' => ['heading2', 'heading3', 'heading4', 'heading5', 'heading6'],
        ],
        'ckeditor5_list' => [
          'properties' => ['reversed' => FALSE, 'startIndex' => TRUE],
          'multiBlock' => TRUE,
        ],
        'editor_advanced_link_link' => [
          'enabled_attributes' => ['title', 'id', 'target'],
        ],
        // On wherever there is a link button; no button styles here, the
        // format has never allowed classes on links.
        'ckeditor_link_styles_linkStyles' => ['styles' => []],
        'ckeditor5_sourceEditing' => [
          'allowed_tags' => [
            '<cite>',
            '<dl>',
            '<dt>',
            '<dd>',
            '<span>',
            '<img src alt height width data-entity-type data-entity-uuid data-align data-caption>',
            '<blockquote cite>',
            '<ul type>',
            '<ol type>',
            '<h2 id>',
            '<h3 id>',
            '<h4 id>',
            '<h5 id>',
            '<h6 id>',
            '<a hreflang target name>',
          ],
        ],
      ],
    ],
  ],
];

// Full HTML and Profile HTML share one toolbar, as they did in CKEditor 4.
// Neither limits HTML, so CKEditor 5 keeps markup it has no plugin for and
// the source view edits anything.
//
// What replaced what:
// - Justify buttons   -> alignment
// - Anchor            -> bookmark
// - CAS buttons       -> link styles (Light button / Dark button on a link)
// - Maximize          -> fullscreen
// - Styles, Format    -> style, heading
// - Scayt             -> nothing (the browser's own spell-check)
// - CreateDiv         -> nothing (divs are kept and editable in source view)
// - osu_icons         -> nothing yet; existing icons are kept
$rich = [
  'modules' => [
    'ckeditor5_plugin_pack',
    'ckeditor5_plugin_pack_bookmark',
    'ckeditor5_plugin_pack_fullscreen',
    'ckeditor_link_styles',
  ],
  'image_upload' => ['status' => FALSE],
  'settings' => [
    'toolbar' => [
      'items' => [
        'bold', 'italic', 'superscript', 'subscript', 'removeFormat',
        '|', 'undo', 'redo',
        '|', 'alignment',
        '|', 'link', 'bookmark',
        '|', 'bulletedList', 'numberedList', 'outdent', 'indent',
        '-',
        'blockQuote', 'drupalMedia', 'insertTable', 'specialCharacters', 'osuCasIcon', 'horizontalLine',
        '|', 'style', 'heading',
        '|', 'showBlocks', 'sourceEditing', 'fullscreen',
      ],
    ],
    'plugins' => [
      'linkit_extension' => $linkit,
      'ckeditor5_alignment' => [
        'enabled_alignments' => ['left', 'center', 'right', 'justify'],
      ],
      'ckeditor5_heading' => [
        'enabled_headings' => ['heading2', 'heading3', 'heading4', 'heading5', 'heading6'],
      ],
      'ckeditor5_list' => [
        'properties' => ['reversed' => TRUE, 'startIndex' => TRUE],
        'multiBlock' => TRUE,
      ],
      'ckeditor5_sourceEditing' => ['allowed_tags' => []],
      // Class is left to link styles below.
      'editor_advanced_link_link' => [
        'enabled_attributes' => ['aria-label', 'title', 'id', 'target', 'rel'],
      ],
      'ckeditor_link_styles_linkStyles' => [
        'styles' => [
          ['label' => 'Light button', 'element' => '<a class="btn cas-button-light">'],
          ['label' => 'Dark button', 'element' => '<a class="btn cas-button-dark">'],
        ],
      ],
      'ckeditor5_style' => [
        'styles' => [
          ['label' => 'Dark Table', 'element' => '<table class="osu-table">'],
          ['label' => 'Beaver Orange Table', 'element' => '<table class="osu-table-orange">'],
          ['label' => 'Display 1', 'element' => '<p class="display-1">'],
          ['label' => 'Display 2', 'element' => '<p class="display-2">'],
          ['label' => 'Display 3', 'element' => '<p class="display-3">'],
          ['label' => 'Display 4', 'element' => '<p class="display-4">'],
          ['label' => 'Display 5', 'element' => '<p class="display-5">'],
          ['label' => 'Display 6', 'element' => '<p class="display-6">'],
          ['label' => 'Font Size 1', 'element' => '<p class="fs-1">'],
          ['label' => 'Font Size 2', 'element' => '<p class="fs-2">'],
          ['label' => 'Font Size 3', 'element' => '<p class="fs-3">'],
          ['label' => 'Font Size 4', 'element' => '<p class="fs-4">'],
          ['label' => 'Font Size 5', 'element' => '<p class="fs-5">'],
          ['label' => 'Font Size 6', 'element' => '<p class="fs-6">'],
        ],
      ],
      'media_media' => ['allow_view_mode_override' => TRUE],
    ],
  ],
];
$definitions['full_html'] = $rich;
$definitions['profile_html'] = $rich;

if (!$ids) {
  print "Name the formats to convert: " . implode(', ', array_keys($definitions)) . "\n";
  return;
}

$plugin_manager = \Drupal::service('plugin.manager.ckeditor5.plugin');
$installer = \Drupal::service('module_installer');
$failed = FALSE;

foreach ($ids as $id) {
  if (!isset($definitions[$id])) {
    print "== $id: no CKEditor 5 definition in this script yet, skipped\n";
    $failed = TRUE;
    continue;
  }
  $editor = Editor::load($id);
  if (!$editor) {
    print "== $id: no editor entity, skipped\n";
    $failed = TRUE;
    continue;
  }
  $was = $editor->getEditor();
  $def = $definitions[$id];

  $missing = array_filter($def['modules'], fn($m) => !\Drupal::moduleHandler()->moduleExists($m));
  if ($missing) {
    if (!$apply) {
      print "== $id: needs modules not yet installed (" . implode(', ', $missing) . "); install them or run with --apply\n";
      $failed = TRUE;
      continue;
    }
    $installer->install($missing);
    $plugin_manager = \Drupal::service('plugin.manager.ckeditor5.plugin');
    $editor = Editor::load($id);
  }

  $format = $editor->getFilterFormat();
  $editor->setEditor('ckeditor5');
  $editor->setSettings($def['settings']);
  $editor->setImageUploadSettings($def['image_upload']);

  // Filtered formats: allowed HTML must equal what the plugins provide.
  $before = NULL;
  $after = NULL;
  $filters = $format->filters();
  if ($filters->has('filter_html') && $filters->get('filter_html')->status) {
    $config = $filters->get('filter_html')->getConfiguration();
    $before = $config['settings']['allowed_html'];
    $provided = new HTMLRestrictions($plugin_manager->getProvidedElements(array_keys($plugin_manager->getEnabledDefinitions($editor)), $editor));
    $after = $provided->toFilterHtmlAllowedTagsString();
    $config['settings']['allowed_html'] = $after;
    $format->setFilterConfig('filter_html', $config);
  }

  $errors = [];
  foreach (CKEditor5::validatePair($editor, $format) as $violation) {
    $errors[] = $violation->getPropertyPath() . ': ' . strip_tags((string) $violation->getMessage());
  }

  print "== $id ($was -> ckeditor5)\n";
  print Yaml::encode($editor->getSettings());
  if ($before !== NULL) {
    $b = HTMLRestrictions::fromString($before);
    $a = HTMLRestrictions::fromString($after);
    print "allowed HTML now:     $after\n";
    print "no longer allowed:    " . (implode(' ', $b->diff($a)->toCKEditor5ElementsArray()) ?: '(nothing)') . "\n";
    print "newly allowed:        " . (implode(' ', $a->diff($b)->toCKEditor5ElementsArray()) ?: '(nothing)') . "\n";
  }
  if ($errors) {
    $failed = TRUE;
    print "INVALID, not saved:\n  - " . implode("\n  - ", $errors) . "\n";
    continue;
  }
  if ($apply) {
    $format->save();
    $editor->save();
    print "saved\n";
  }
  else {
    print "valid; dry run, nothing saved\n";
  }
}

if ($failed) {
  print "\nSome formats were skipped or invalid, see above.\n";
}
