#!/usr/bin/env bash
# Recette de persistance de session sur émulateur Android (builds release signés).
# Usage : e2e/run.sh <b|l|d> <package> <old.apk> <new.apk> <new2.apk> <dossier_résultats>
# Le backend de recette (SQLite, APP_ENV=e2e) tourne sur l'hôte : http://10.0.2.2:8000 depuis l'émulateur.
set -u
P=$1 PKG=$2 OLD=$3 NEW=$4 NEW2=$5 OUT=$6
EMAIL="recette.$P@e2e.test" PW="Recette2026Passw0rdX"
D="python3 $(dirname "$0")/driver.py"
mkdir -p "$OUT"; : > "$OUT/results.tsv"

res() { printf '%s\t%s\t%s\n' "$1" "$2" "$3" >> "$OUT/results.tsv"; echo "== $1 $2 — $3"; }
shot() { adb exec-out screencap -p > "$OUT/$1.png" 2>/dev/null || true; }
launch() { adb shell monkey -p "$PKG" -c android.intent.category.LAUNCHER 1 > /dev/null 2>&1; }
stop() { adb shell am force-stop "$PKG"; sleep 1; }
st() { $D wait "$PKG" "$1" "${2:-60}"; }
grant() {
  for p in POST_NOTIFICATIONS ACCESS_FINE_LOCATION ACCESS_COARSE_LOCATION CAMERA; do adb shell pm grant "$PKG" android.permission.$p > /dev/null 2>&1 || true; done
}
login() { $D login "$PKG" "$EMAIL" "$PW"; }
relaunch_expect() { # $1 états attendus ; affiche l'état obtenu
  stop; launch; st "$1" "${2:-60}"
}
backend_start() { (cd "$GITHUB_WORKSPACE" && nohup php artisan serve --host 0.0.0.0 --port 8000 > "$OUT/../backend-$P.log" 2>&1 &) ; for i in $(seq 30); do curl -s -o /dev/null http://127.0.0.1:8000/up && break; sleep 1; done; }
backend_stop() { pkill -f "artisan serve --host 0.0.0.0 --port 8000" ; pkill -f "0.0.0.0:8000" ; sleep 2; }
fake_start() { # API en panne : 500 sur toutes les routes
  nohup python3 - "$1" > /dev/null 2>&1 <<'PY' &
import http.server, json, sys
code = int(sys.argv[1])
class H(http.server.BaseHTTPRequestHandler):
    def _r(self):
        b = json.dumps({'error': {'code': 'server_error' if code >= 500 else 'too_many_requests', 'message': 'Panne simulée'}}).encode()
        self.send_response(code); self.send_header('Content-Type', 'application/json'); self.send_header('Content-Length', str(len(b))); self.end_headers(); self.wfile.write(b)
    do_GET = do_POST = do_PUT = do_DELETE = _r
http.server.ThreadingHTTPServer(('0.0.0.0', 8000), H).serve_forever()
PY
  sleep 2
}
fake_stop() { pkill -f "python3 - 500" ; pkill -f "python3 - 429"; sleep 2; }
tokens() { (cd "$GITHUB_WORKSPACE" && php artisan tinker --execute="echo DB::table('personal_access_tokens')->where('name','like','$P:%')->count();" 2>/dev/null | tail -1); }

adb logcat -c
# émulateur sur runner 2 cœurs : pas de dialogues « ne répond pas », temps de chauffe
adb shell settings put global hide_error_dialogs 1
adb shell settings put global anr_show_background 0 > /dev/null 2>&1
adb shell settings put system screen_off_timeout 2147483647
adb shell svc power stayon true
sleep 60; adb shell input keyevent KEYCODE_HOME; sleep 10
backend_start

# ---------- Version précédente (android-18) : reproduction de la cause racine, puis mise à jour ----------
adb install "$OLD" > /dev/null && grant
launch
if login | grep -q '^in$'; then
  shot old-connecte
  s=$(relaunch_expect login,in,restoring 60)
  shot old-apres-arret-force
  res R0 "$([ "$s" = login ] && echo REPRODUIT || echo NON_REPRODUIT)" "ancienne version : connexion, arrêt forcé, relance -> état « $s » (attendu avec le défaut : login)"
  [ "$s" = login ] || { stop; launch; }
  # nouvelle connexion avec l'ancienne version, puis mise à jour PAR-DESSUS sans relance intermédiaire
  [ "$(st login,in 30)" = in ] || login > /dev/null
  adb install -r "$NEW" > "$OUT/install-new.txt" 2>&1
  launch; s=$(st in,login 150); shot T12
  res T12 "$([ "$s" = in ] && echo PASS || echo FAIL)" "ancienne APK connectée -> adb install -r nouvelle : état « $s » ($(tr -d '\n' < "$OUT/install-new.txt"))"
else
  echo "--- diagnostic connexion ancienne version"; $D screen "$PKG"; tail -20 "$OUT/../backend-$P.log"; shot old-echec-connexion
  res R0 FAIL "connexion impossible avec l'ancienne version"
  adb install -r "$NEW" > /dev/null; launch; login > /dev/null
  res T12 "NON TESTÉ" "connexion initiale de l'ancienne version impossible"
fi
[ "$(st in 20)" = in ] || login > /dev/null
if [ "$(st in 30)" != in ]; then
  echo "--- diagnostic connexion nouvelle version"; $D screen "$PKG"; tail -30 "$OUT/../backend-$P.log"; shot new-echec-connexion
  res T01 FAIL "connexion impossible avec la nouvelle version : recette interrompue"; backend_stop; exit 1
fi

# ---------- Nouvelle version ----------
# « restoring » n'est jamais un état final, sauf hors ligne (T06) : on attend « in » ou « login ».
up() { [ "$(adb get-state 2>/dev/null | tr -d '\r')" = device ]; }
skip() { res "$1" "NON TESTÉ" "émulateur indisponible (plantage de l'émulateur du runner), scénario non exécuté"; }
run() { if up; then "$1"; else skip "$2"; fi; }

t02() { adb shell input keyevent KEYCODE_HOME; sleep 4; launch; local s; s=$(st in,login 60)
  res T02 "$([ "$s" = in ] && echo PASS || echo FAIL)" "accueil puis retour : « $s »"; }
t03() { adb shell input keyevent KEYCODE_APP_SWITCH; sleep 3; adb shell input swipe 540 1300 540 200 300; sleep 2
  adb shell input keyevent KEYCODE_HOME; adb shell am kill "$PKG"; sleep 2; local a s; a=$(adb shell pidof "$PKG" | tr -d '\r')
  launch; s=$(st in,login 90)
  res T03 "$([ "$s" = in ] && echo PASS || echo FAIL)" "retrait des récents + destruction en arrière-plan (processus restant : « ${a:-aucun} », service au premier plan éventuel) puis relance : « $s »"; }
t04() { local ok=0 i s; for i in $(seq 10); do s=$(relaunch_expect in,login 90); [ "$s" = in ] && ok=$((ok+1)); done; shot T04
  res T04 "$([ $ok = 10 ] && echo PASS || echo FAIL)" "arrêt forcé + relance x10 : $ok/10 connecté"; }
t15() { adb shell pm trim-caches 999G > /dev/null 2>&1; local s; s=$(relaunch_expect in,login 90)
  res T15 "$([ "$s" = in ] && echo PASS || echo FAIL)" "cache vidé (pm trim-caches) : « $s »"; }
t06() { stop; adb shell cmd connectivity airplane-mode enable; sleep 4; launch; local s; s=$(st in,login,restoring 60); shot T06
  res T06 "$([ "$s" = in ] || [ "$s" = restoring ] && echo PASS || echo FAIL)" "mode avion avant lancement : « $s » (session conservée)"
  adb shell cmd connectivity airplane-mode disable; sleep 8; s=$(st in 150); shot T07
  res T07 "$([ "$s" = in ] && echo PASS || echo FAIL)" "réseau rétabli : « $s » sans saisie"; }
t08() { local r1 r2 r3 r4
  backend_stop; r1=$(relaunch_expect in,login,restoring 60); shot T08-panne
  fake_start 500; r2=$(relaunch_expect in,login,restoring 60); fake_stop
  fake_start 429; r3=$(relaunch_expect in,login,restoring 60); fake_stop
  backend_start; r4=$(st in 150); [ "$r4" = in ] || r4=$(relaunch_expect in,login 90)
  res T08 "$([ "$r1" != login ] && [ "$r2" != login ] && [ "$r3" != login ] && [ "$r4" = in ] && echo PASS || echo FAIL)" "API arrêtée : « $r1 » ; 500 : « $r2 » ; 429 : « $r3 » ; API rétablie : « $r4 »"; }
t14() { backend_stop; backend_start; local s; s=$(relaunch_expect in,login 90)
  res T14 "$([ "$s" = in ] && echo PASS || echo FAIL)" "redémarrage du backend sans révocation : « $s »"; }
t13() { adb install -r "$NEW2" > "$OUT/install-new2.txt" 2>&1; launch; local s; s=$(st in,login 150); shot T13
  res T13 "$([ "$s" = in ] && echo PASS || echo FAIL)" "nouvelle -> version suivante (install -r, versionCode +1) : « $s » ($(tr -d '\n' < "$OUT/install-new2.txt"))"; }
t28() { local AS c1 c2 c3; AS=$(ls -d "$ANDROID_HOME"/build-tools/*/ | sort -V | tail -1)apksigner
  c1=$($AS verify --print-certs "$OLD" | grep -i 'SHA-256' | head -1); c2=$($AS verify --print-certs "$NEW" | grep -i 'SHA-256' | head -1); c3=$($AS verify --print-certs "$NEW2" | grep -i 'SHA-256' | head -1)
  res T28 "$([ -n "$c1" ] && [ "$c1" = "$c2" ] && [ "$c2" = "$c3" ] && grep -q Success "$OUT/install-new.txt" && grep -q Success "$OUT/install-new2.txt" && echo PASS || echo FAIL)" "même certificat (${c2##*: }) pour les 3 builds, installations par-dessus réussies"; }
t16() { local n0 n1 s s2; n0=$(tokens); s=$($D logout "$PKG" | tail -1); shot T16; n1=$(tokens); s2=$(relaunch_expect login,in 90)
  res T16 "$([ "$s" = login ] && [ "$s2" = login ] && [ "${n1:-9}" -lt "${n0:-0}" ] && echo PASS || echo FAIL)" "déconnexion volontaire : « $s », relance : « $s2 », jetons serveur $n0 -> $n1"; }
t17() { login > /dev/null; (cd "$GITHUB_WORKSPACE" && php artisan e2e:accounts --revoke="$P" > /dev/null); local s; s=$(relaunch_expect login,in 90); shot T17
  res T17 "$([ "$s" = login ] && echo PASS || echo FAIL)" "session révoquée côté serveur : « $s » (reconnexion demandée)"; }
t18() { login > /dev/null; adb shell pm clear "$PKG" > /dev/null; grant; launch; local s; s=$(st login,in 90)
  res T18 "$([ "$s" = login ] && echo PASS || echo FAIL)" "effacement des données de l'application : « $s »"; }
t01() { local s s2; s=$(login | tail -1); stop; launch; s2=$(st in,login 90); shot T01
  res T01 "$([ "$s" = in ] && [ "$s2" = in ] && echo PASS || echo FAIL)" "première connexion : « $s » ; arrêt immédiat puis relance : « $s2 »"; }
t27() { local b s; adb shell bmgr enable true > /dev/null 2>&1; b=$(adb shell bmgr backupnow "$PKG" 2>&1 | tr -d '\r' | tail -2 | tr '\n' ' ')
  adb uninstall "$PKG" > /dev/null; adb install "$NEW2" > /dev/null; grant; launch; s=$(st login,in 90)
  res T27 "$([ "$s" = login ] && echo PASS || echo FAIL)" "sauvegarde (« $b ») + désinstallation/réinstallation : « $s » (aucun secret restauré)"; }
t05() { login > /dev/null; adb reboot; adb wait-for-device; local i s
  for i in $(seq 150); do [ "$(adb shell getprop sys.boot_completed 2>/dev/null | tr -d '\r')" = 1 ] && break; sleep 2; done
  sleep 20; adb shell input keyevent 82; adb shell wm dismiss-keyguard > /dev/null 2>&1; launch; s=$(st in,login 180); shot T05
  res T05 "$([ "$s" = in ] && echo PASS || echo FAIL)" "redémarrage du téléphone (adb reboot) : « $s »"; }

run t02 T02; run t03 T03; run t04 T04; run t15 T15; run t06 T06
up || skip T07
run t08 T08; run t14 T14; run t13 T13; t28
run t16 T16; run t17 T17; run t18 T18; run t01 T01; run t27 T27
run t05 T05   # en dernier : le redémarrage peut déstabiliser l'émulateur logiciel

up && adb logcat -d | grep -E "auth: " > "$OUT/auth-logcat.txt" || true
backend_stop
echo "Résultats : $OUT/results.tsv"
