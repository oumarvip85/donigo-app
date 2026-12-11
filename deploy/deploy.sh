#!/usr/bin/env bash
# Déploiement Donigo sur hébergement mutualisé Hostinger (sans SSH).
# Prérequis (jamais versionnés) dans $SECRETS (fichier chmod 600) :
#   URL, AK, RK  : identifiants TUS de hosting_files_generate-upload-url (domaine donigo.prix2gros.fr)
#   STAGE        : nom du dossier de transit (_stage_<aléatoire>)
#   INSTALL_TOKEN: jeton de l'installateur
#   ENV_FILE     : (facultatif) .env de production à installer ; sinon le .env en place est conservé
# Usage : deploy.sh build | upload | install | env | rollback | finish
set -euo pipefail
: "${SECRETS:?}"; . "$SECRETS"
ROOT=$(cd "$(dirname "$0")/.." && pwd); WORK=${WORK:-$(mktemp -d)}; SITE=https://donigo.prix2gros.fr
up() { local SIZE; SIZE=$(stat -c%s "$1")
  curl -sf -o /dev/null -X POST "$URL/$2?override=true" -H "X-Auth: $AK" -H "X-Auth-Rest: $RK" -H "Tus-Resumable: 1.0.0" -H "Upload-Length: $SIZE" -H "Upload-Offset: 0"
  curl -sf -o /dev/null -X PATCH "$URL/$2?override=true" -H "X-Auth: $AK" -H "X-Auth-Rest: $RK" -H "Tus-Resumable: 1.0.0" -H "Content-Type: application/offset+octet-stream" -H "Upload-Offset: 0" --data-binary "@$1"; echo "envoyé $2"; }
inst() { curl -sf -m 900 -H "X-Install-Token: $INSTALL_TOKEN" "$SITE/install-$STAGE.php?step=$1"; echo; }
case "${1:-}" in
  build)
    rm -rf "$WORK/app" && mkdir -p "$WORK/app" && (cd "$ROOT" && npm ci --silent && npm run build --silent && git archive HEAD | tar -x -C "$WORK/app" && rm -rf "$WORK/app/apps" && cp -r public/build "$WORK/app/public/" \
      && if [ -d "${APK_DIR:-}" ]; then mkdir -p "$WORK/app/public/telechargement" && cp "$APK_DIR"/*.apk "$APK_DIR"/SHA256SUMS "$WORK/app/public/telechargement/" && cp deploy/telechargement.htaccess "$WORK/app/public/telechargement/.htaccess"; fi)
    (cd "$WORK/app" && rm -rf tests && composer install --no-dev --optimize-autoloader --no-interaction --no-scripts -q && php artisan package:discover -q && find vendor -name .git -type d -prune -exec rm -rf {} +)
    (cd "$WORK/app" && rm -f ../app.zip && zip -qr ../app.zip . -x '.env' 'storage/logs/*') && echo "archive $WORK/app.zip" ;;
  upload)
    printf 'Require all denied\n' > "$WORK/deny" && up "$WORK/deny" "$STAGE/.htaccess"
    [ "$(curl -s -o /dev/null -w '%{http_code}' "$SITE/$STAGE/.htaccess")" = 403 ] || { echo "dossier de transit non protégé"; exit 1; }
    up "$WORK/app.zip" "$STAGE/app.zip"
    [ -n "${ENV_FILE:-}" ] && up "$ENV_FILE" "$STAGE/env.prod"
    H=$(printf %s "$INSTALL_TOKEN" | sha256sum | cut -d' ' -f1)
    sed "s/__HASH__/$H/; s/__STAGE__/$STAGE/" "$ROOT/deploy/installer.php.tpl" > "$WORK/installer.php" && up "$WORK/installer.php" "install-$STAGE.php" ;;
  install)
    inst check; inst extract
    curl -sf -m 600 -H "X-Install-Token: $INSTALL_TOKEN" "$SITE/install-$STAGE.php?step=artisan&cmd=migrate"; echo
    curl -sf -m 600 -H "X-Install-Token: $INSTALL_TOKEN" "$SITE/install-$STAGE.php?step=artisan&cmd=seed"; echo
    curl -sf -m 600 -H "X-Install-Token: $INSTALL_TOKEN" "$SITE/install-$STAGE.php?step=artisan&cmd=optimize"; echo
    for p in / /admin/connexion /api/v1/auth/csrf; do printf '%s %s\n' "$(curl -s -o /dev/null -w '%{http_code}' "$SITE$p")" "$p"; done ;;
  env) # ENV_FILE requis : remplace le .env serveur puis reconstruit le cache
    up "$ENV_FILE" "$STAGE/env.prod"; inst env
    curl -sf -m 600 -H "X-Install-Token: $INSTALL_TOKEN" "$SITE/install-$STAGE.php?step=artisan&cmd=clear"; echo
    curl -sf -m 600 -H "X-Install-Token: $INSTALL_TOKEN" "$SITE/install-$STAGE.php?step=artisan&cmd=optimize"; echo
    inst smtp ;;
  public) # republie les fichiers publics (build, telechargement) de la version en place
    H=$(printf %s "$INSTALL_TOKEN" | sha256sum | cut -d' ' -f1)
    sed "s/__HASH__/$H/; s/__STAGE__/$STAGE/" "$ROOT/deploy/installer.php.tpl" > "$WORK/installer.php" && up "$WORK/installer.php" "install-$STAGE.php" && inst public ;;
  rollback) inst rollback ;;
  finish) inst finish ;;
  *) echo "usage: $0 build|upload|install|public|env|rollback|finish"; exit 1 ;;
esac
