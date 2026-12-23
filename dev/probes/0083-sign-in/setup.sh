#!/bin/sh
# Start throwaway Nextcloud 33 and 35 with this worktree's app mounted, configured for the probe.
# Names, ports and volumes are the probe's own: tp-probe-nc33 (:18433), tp-probe-nc35 (:18435).
set -e
APP="$(cd "$(dirname "$0")/../../../taskpath" && pwd)"
for spec in 33:nextcloud:33.0.9-apache:18433 35:nextcloud:35-apache:18435; do
  n=${spec%%:*}; rest=${spec#*:}; img=${rest%:*}; port=${rest##*:}
  docker run -d --name tp-probe-nc$n -p 127.0.0.1:$port:80 \
    -e SQLITE_DATABASE=nextcloud -e NEXTCLOUD_ADMIN_USER=admin -e NEXTCLOUD_ADMIN_PASSWORD=admin \
    -e NEXTCLOUD_TRUSTED_DOMAINS="localhost nc$n.test" \
    -v tp-probe-nc$n-data:/var/www/html -v "$APP":/var/www/html/custom_apps/taskpath:ro \
    --add-host host.docker.internal:host-gateway \
    --entrypoint sh $img -c "mkdir -p /var/www/html/custom_apps && chown www-data:www-data /var/www/html/custom_apps && exec /entrypoint.sh apache2-foreground"
done
for n in 33 35; do
  occ() { docker exec -u www-data tp-probe-nc$n php occ "$@"; }
  until curl -sf http://127.0.0.1:184$n/status.php 2>/dev/null | grep -q '"installed":true'; do sleep 3; done
  occ app:enable taskpath
  occ app:disable firstrunwizard || true
  occ config:system:set overwriteprotocol --value https
  occ config:system:set overwritehost --value nc$n.test
  occ config:system:set overwrite.cli.url --value https://nc$n.test
  occ config:system:set allow_local_remote_servers --value true --type boolean
  occ config:app:set taskpath url --value https://taskpath.test
  occ config:app:set taskpath server_url --value http://host.docker.internal:18490
  for u in alice bob carol; do
    OC_PASS=probe-pass-$u docker exec -e OC_PASS -u www-data tp-probe-nc$n php occ user:add --password-from-env --display-name "$u probe" $u
  done
  occ group:add staff
  occ group:adduser staff alice
  occ group:adduser staff bob
  occ group:adduser admin carol
done
