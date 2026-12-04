<?php

/**
 * @file
 * Restore the list of topics on the Topics page (node 2272). Idempotent.
 *
 *   drush --uri=<progress host> php:script scripts-dev/progress_topics_page.php
 *
 * On D7 the page body was PHP code that printed the links beneath "Topics" in
 * the main menu. The PHP did not (and must not) migrate, which left only the
 * intro sentence. This writes the same links into the body as a plain list,
 * in the menu's order.
 */

use Drupal\node\Entity\Node;

$node = Node::load(2272);
if (!$node || $node->bundle() !== 'page') {
  print "node 2272 is not the Topics page; nothing done\n";
  return;
}

$storage = \Drupal::entityTypeManager()->getStorage('menu_link_content');
$parents = $storage->loadByProperties(['menu_name' => 'main', 'link__uri' => 'entity:node/2272']);
$parent = reset($parents);
if (!$parent) {
  print "no Topics menu link; nothing done\n";
  return;
}
$children = $storage->loadByProperties(['menu_name' => 'main', 'parent' => $parent->getPluginId(), 'enabled' => 1]);
uasort($children, fn($a, $b) => [$a->getWeight(), $a->getTitle()] <=> [$b->getWeight(), $b->getTitle()]);

$items = '';
foreach ($children as $link) {
  $url = $link->getUrlObject()->toString();
  $items .= '<li><a href="' . htmlspecialchars($url) . '">' . htmlspecialchars($link->getTitle()) . "</a></li>\n";
}
if ($items === '') {
  print "no topic links under the Topics menu item; nothing done\n";
  return;
}

$body = "<p>Critical public issues are explored in <em>Oregon's Agricultural Progress</em>. View articles by topic:</p>\n<ul class=\"progress-topics\">\n$items</ul>\n";
if ($node->get('body')->value === $body) {
  print "Topics page already lists " . count($children) . " topics\n";
  return;
}
$node->set('body', ['value' => $body, 'format' => 'full_html']);
$node->setNewRevision(FALSE);
$node->save();
print "Topics page now lists " . count($children) . " topics\n";
