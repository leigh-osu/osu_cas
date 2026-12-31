#!/bin/bash
# Requests every path in scripts-dev/labs_bundle/<lab>/urls.txt as anonymous on the lab hostname
# and prints: HTTP status, count of leftover tokens or error text, path.
# Run in the web container: ddev exec bash scripts-dev/labs_check_urls.sh <lab> <local hostname>
lab=$1; host=$2
cut -f1 /var/www/html/scripts-dev/labs_bundle/$lab/urls.txt | while read -r p; do
  code=$(curl -s -o /tmp/o.html -w '%{http_code}' -H "Host: $host" -H 'X-Forwarded-Proto: https' "http://localhost$(php -r 'echo implode("/", array_map("rawurlencode", explode("/", $argv[1])));' "$p")")
  err=$(grep -c -i -E 'unexpected error|\[\[\{' /tmp/o.html)
  echo "$code $err $p"
done
for p in / ; do echo "front $(curl -s -o /tmp/o.html -w '%{http_code}' -H "Host: $host" -H 'X-Forwarded-Proto: https' http://localhost/) $(grep -o '<title>[^<]*' /tmp/o.html)"; done
