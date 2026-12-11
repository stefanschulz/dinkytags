#!/usr/bin/env bash
# Provision (or repair) the local DinkyTags test stack. Idempotent.
set -euo pipefail
cd "$(dirname "$0")"

COMPOSE="docker compose -f docker-compose.yml"
J() { $COMPOSE exec -T joomla sh -c "$1"; }

docker network inspect dev-proxy >/dev/null 2>&1 || docker network create dev-proxy

echo "==> docker compose up -d"
$COMPOSE up -d

# Apache only starts once the image has finished copying Joomla into the volume;
# single files such as libraries/src/Version.php show up long before that.
echo "==> waiting for Apache"
deadline=$((SECONDS + 300))
until J 'curl --silent --output /dev/null http://localhost/' 2>/dev/null; do
  if (( SECONDS > deadline )); then
    echo "Joomla did not start in time." >&2
    $COMPOSE logs --tail=60 joomla >&2
    exit 1
  fi
  sleep 2
done

if J '[ -s /var/www/html/configuration.php ]' 2>/dev/null; then
  echo "==> Joomla already installed"
else
  echo "==> installing Joomla (headless)"
  J 'cd /var/www/html && php installation/joomla.php install \
       --site-name="Dinky Test Site" \
       --admin-user="Admin User" --admin-username=admin --admin-password="admin1234secure" --admin-email=admin@example.com \
       --db-type=mysqli --db-host=db --db-user=joomla --db-pass=joomlapw --db-name=joomla --db-prefix=jos_ \
       -n'
fi

echo "==> symlinking plugin source from /repo"
J '
  set -e
  cd /var/www/html/plugins/system
  rm -rf dinkytags && mkdir dinkytags
  ln -s /repo/dinkytags.xml dinkytags/dinkytags.xml
  ln -s /repo/src           dinkytags/src
  ln -s /repo/services      dinkytags/services
  ln -s /repo/language      dinkytags/language
  chown -h www-data:www-data dinkytags dinkytags/dinkytags.xml dinkytags/src dinkytags/services dinkytags/language
'

if J 'cd /var/www/html && php cli/joomla.php extension:list 2>/dev/null | grep -q plg_system_dinkytags'; then
  echo "==> plugin already registered"
else
  echo "==> discovering + installing the plugin"
  J '
    set -e
    cd /var/www/html
    php cli/joomla.php extension:discover -n >/dev/null
    eid=$(php cli/joomla.php extension:discover:list -n 2>/dev/null | awk "/plg_system_dinkytags/ {print \$2}")
    [ -n "$eid" ] || { echo "could not determine discovered extension id" >&2; exit 1; }
    php cli/joomla.php extension:discover:install --eid="$eid" -n
  '
fi

echo "==> generating placeholder test images"
J 'cd /var/www/html && php -r "
foreach ([[\"images/og-default.png\",1200,630,[40,80,160]],[\"images/fx-full.jpg\",1200,675,[200,60,60]],[\"images/fx-intro.jpg\",800,600,[60,160,90]],[\"images/fx-inline.jpg\",600,400,[160,120,40]],[\"images/fx-small.png\",200,200,[120,120,120]]] as \$s) {
  [\$p,\$w,\$h,\$c]=\$s; if (is_file(\$p)) continue;
  \$im=imagecreatetruecolor(\$w,\$h); imagefill(\$im,0,0,imagecolorallocate(\$im,\$c[0],\$c[1],\$c[2]));
  substr(\$p,-3)===\"png\" ? imagepng(\$im,\$p) : imagejpeg(\$im,\$p,85);
}" && chown -R www-data:www-data images'

echo "==> loading fixtures + enabling/configuring the plugin"
$COMPOSE exec -T db sh -c 'mariadb -ujoomla -pjoomlapw joomla' < fixtures.sql

echo "==> clearing cache"
# No argument: any argument means "expired entries only".
J 'cd /var/www/html && php cli/joomla.php cache:clean -n'

# The CLI steps above ran as root; hand what they created back to Apache.
J 'cd /var/www/html && rm -f administrator/cache/autoload_psr4.php &&
   chown -R www-data:www-data cache administrator/cache tmp administrator/logs &&
   chown www-data:www-data configuration.php'

cat <<'EOF'

Ready.

  Site    http://dinkytags.localhost/
  Admin   http://dinkytags.localhost/administrator/   (admin / admin1234secure)

  Plugin source is symlinked from the working tree: edit src/*.php and just reload
  (opcache revalidates within ~2s). After changing dinkytags.xml, run:
      docker compose -f .docker/docker-compose.yml exec joomla \
        php /var/www/html/cli/joomla.php extension:discover
EOF
