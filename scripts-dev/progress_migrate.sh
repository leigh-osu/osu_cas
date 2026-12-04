#!/usr/bin/env bash
#
# progress_migrate.sh [all|import|rollback|status|files]
#
# Runs the Progress Archive (D7 oap-archive -> D10) migrations in dependency
# order on the local site. Each migration runs on its own so that expected
# row failures (D7 file rows whose file no longer exists on disk) do not stop
# the ones after it; the summary at the end lists every migration's result.
#
# "all" is the whole build on a freshly installed site, in order: content
# model, migrations, unmanaged files, display configuration, post-migration
# fix-ups. Every step is idempotent, so it is also safe on an existing build.
#
# Refresh the D7 source first, in the agscid7 project:
#   localscripts/sync_d7_backup.sh --site oap
#
set -uo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
URI="${URI:-https://ddev.archive.progress.oregonstate.edu}"
drush() { ddev drush --uri="$URI" "$@"; }

MIGRATIONS=(
  progress_user
  progress_file
  progress_term
  progress_paragraph_sidebar
  progress_paragraph_gallery
  progress_node_oap_magazine
  progress_node_article
  progress_node_oap_sections
  progress_node_oap_focus_subject
  progress_node_food_issue_menu_item
  progress_node_food_curriculum
  progress_node_depth_of_field
  progress_node_multimedia_lightbox
  progress_node_timeline_date
  progress_node_page
  progress_book
  progress_alias
  progress_redirect
  progress_menu_link
)

case "${1:-import}" in
  all)
    drush php:script scripts-dev/progress_build_content_model.php 2>&1 | grep -v -i deprecat
    "$0" import
    "$0" files
    drush cache:rebuild 2>&1 | grep -v -i deprecat
    drush php:script scripts-dev/progress_build_display.php 2>&1 | grep -v -i deprecat | grep -v "^$"
    drush php:script scripts-dev/progress_post_migrate.php 2>&1 | grep -v -i deprecat
    drush php:script scripts-dev/progress_build_search.php 2>&1 | grep -v -i deprecat | grep -v "^$"
    drush php:script scripts-dev/progress_enable_cas.php 2>&1 | grep -v -i deprecat | grep -v "^$"
    drush php:script scripts-dev/progress_roles.php 2>&1 | grep -v -i deprecat | grep -v "^$"
    drush php:script scripts-dev/progress_topics_page.php 2>&1 | grep -v -i deprecat | grep -v "^$"
    drush cache:rebuild 2>&1 | grep -v -i deprecat
    ;;
  import)
    for m in "${MIGRATIONS[@]}"; do
      drush migrate:import "$m" 2>&1 | grep -E "Processed|\[error\]" | sed "s/^.*\[notice\] //"
    done
    drush migrate:status --tag=progress 2>&1 | grep -E "progress_|Migration ID"
    ;;
  rollback)
    drush migrate:rollback --tag=progress 2>&1 | grep -E "Rolled back|\[error\]" | sed "s/^.*\[notice\] //"
    ;;
  files)
    # Article bodies link straight to files that D7 never registered in
    # file_managed (html_upload/, Flash-era issue assets, YouTube thumbnails),
    # so the file migration alone leaves those links dead. Copy the rest of
    # the D7 public tree across, minus generated directories. Additive.
    rsync -a --ignore-existing --stats \
      --exclude=/styles --exclude=/css --exclude=/js --exclude=/ctools \
      --exclude=/languages --exclude=/xmlsitemap --exclude=/tmp --exclude=/.htaccess \
      --exclude=/css_injector --exclude=/googleanalytics --exclude=/honeypot --exclude=/bootstrap \
      --exclude=/filefield_paths --exclude=/acquia_purge_state.raw --exclude=/adminimal-custom.css \
      "${D7_FILES:-$HOME/Sites/osu/agscid7/docroot/sites/oap-archive/files}/" \
      docroot/sites/archive.progress.oregonstate.edu/files/ | grep -E "Number of|Total file size|Total transferred file size"
    ;;
  status)
    drush migrate:status --tag=progress 2>&1 | grep -E "progress_|Migration ID"
    ;;
  *)
    echo "usage: $0 [all|import|rollback|status|files]" >&2; exit 1 ;;
esac
