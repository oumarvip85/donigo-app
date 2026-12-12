#!/usr/bin/env python3
"""Pilote de recette Android (adb + uiautomator) pour la persistance de session des applications Donigo.

Usage : driver.py <commande> [args]  — chaque commande affiche un résultat sur stdout.
  state <pkg>                      : login | restoring | in | unknown
  wait <pkg> <états,séparés> <s>   : attend un des états (code 0) sinon code 1
  login <pkg> <email> <mot_de_passe>
  logout <pkg>                     : passe par l'onglet Compte et « Se déconnecter »
Aucun secret de production : comptes de recette créés par « php artisan e2e:accounts » (environnement e2e).
"""
import re
import subprocess
import sys
import time
import xml.etree.ElementTree as ET


def adb(*a, check=False, timeout=60):
    try:
        r = subprocess.run(['adb', *a], capture_output=True, text=True, timeout=timeout)
    except subprocess.TimeoutExpired:
        return ''
    if check and r.returncode != 0:
        raise RuntimeError(r.stderr)
    return r.stdout


def dump():
    for _ in range(4):
        adb('shell', 'rm', '-f', '/sdcard/w.xml')
        adb('shell', 'uiautomator', 'dump', '/sdcard/w.xml', timeout=40)
        x = adb('exec-out', 'cat', '/sdcard/w.xml')
        if x.strip().startswith('<?xml'):
            try:
                return ET.fromstring(x)
            except ET.ParseError:
                pass
        time.sleep(1.5)
    return None


def nodes(root, pkg=None):
    if root is None:
        return []
    return [n for n in root.iter('node') if pkg is None or n.get('package') == pkg]


def label(n):
    return ((n.get('text') or '') + ' ' + (n.get('content-desc') or '')).strip()


def center(n):
    a, b, c, d = map(int, re.findall(r'\d+', n.get('bounds')))
    return (a + c) // 2, (b + d) // 2


ANR = ("isn't responding", "ne répond pas")


def dismiss(root):
    """Ferme un dialogue système « ne répond pas » (émulateur lent) : bouton Attendre."""
    if root is None:
        return root
    if any(a in label(n) for n in root.iter('node') for a in ANR):
        for n in root.iter('node'):
            if label(n) in ('Wait', 'Attendre'):
                x, y = center(n)
                adb('shell', 'input', 'tap', str(x), str(y))
                time.sleep(2)
                return dump()
    return root


def state(pkg):
    root = dismiss(dump())
    all_ = ' | '.join(label(n) for n in nodes(root))
    if 'Mot de passe oublié' in all_ and 'Se connecter' in all_:
        return 'login'
    if 'Restauration de votre session' in all_ or 'Votre session est conservée' in all_:
        return 'restoring'
    if nodes(root, pkg):
        return 'in'
    return 'unknown'


def wait(pkg, want, secs):
    end = time.time() + secs
    s = 'unknown'
    while time.time() < end:
        s = state(pkg)
        if s == 'in':  # écran transitoire (chargement) : confirmer la stabilité
            time.sleep(3)
            s = state(pkg)
        if s in want:
            return s
        time.sleep(2)
    return s


def tap_label(root, pkg, text, exact=False, last=False):
    hits = [n for n in nodes(root, pkg) if (label(n) == text if exact else text in label(n))]
    if not hits:
        return False
    x, y = center(hits[-1] if last else hits[0])
    adb('shell', 'input', 'tap', str(x), str(y))
    return True


def login(pkg, email, pw):
    if wait(pkg, {'login'}, 60) != 'login':
        print('pas d\'écran de connexion')
        return 1
    for i, v in enumerate((email, pw)):
        ok = False
        for _ in range(4):
            root = dismiss(dump())  # la mise en page bouge quand le clavier s'ouvre : relire avant chaque champ
            edits = [n for n in nodes(root, pkg) if n.get('class') == 'android.widget.EditText']
            if len(edits) < 2:
                time.sleep(1.5)
                continue
            if edits[i].get('focused') != 'true':
                x, y = center(edits[i])
                adb('shell', 'input', 'tap', str(x), str(y))
                time.sleep(1.2)
                continue
            ok = True
            break
        if not ok:
            print('champ %d non sélectionnable' % i)
            return 1
        adb('shell', 'input', 'keyevent', '123', *(['67'] * 40))  # vider le champ
        adb('shell', 'input', 'text', v)
        time.sleep(0.8)
    adb('shell', 'input', 'keyevent', '111')  # fermer le clavier (ESC)
    time.sleep(1)
    root = dump()
    if not tap_label(root, pkg, 'Se connecter', exact=False, last=False):
        print('bouton introuvable')
        return 1
    s = wait(pkg, {'in'}, 60)
    if s != 'in':
        print('écran : ' + ' | '.join(label(n) for n in nodes(dump()) if label(n))[:600], file=sys.stderr)
    print(s)
    return 0 if s == 'in' else 1


def logout(pkg):
    for _ in range(3):
        root = dump()
        if tap_label(root, pkg, 'Compte') or tap_label(root, pkg, 'Mon compte') or tap_label(root, pkg, 'Profil'):
            break
        time.sleep(2)
    time.sleep(2)
    for _ in range(8):
        root = dump()
        if tap_label(root, pkg, 'Se déconnecter'):
            time.sleep(2)
            root = dump()
            # confirmation : bouton « Se déconnecter » de la boîte de dialogue (dernier trouvé)
            tap_label(root, pkg, 'Se déconnecter', last=True)
            s = wait(pkg, {'login'}, 30)
            print(s)
            return 0 if s == 'login' else 1
        adb('shell', 'input', 'swipe', '540', '1700', '540', '500', '400')
        time.sleep(1.2)
    print('bouton de déconnexion introuvable')
    return 1


if __name__ == '__main__':
    cmd, pkg = sys.argv[1], sys.argv[2]
    if cmd == 'screen':
        print(' | '.join(label(n) for n in nodes(dismiss(dump())) if label(n)))
    elif cmd == 'state':
        print(state(pkg))
    elif cmd == 'wait':
        s = wait(pkg, set(sys.argv[3].split(',')), int(sys.argv[4]))
        print(s)
        sys.exit(0 if s in sys.argv[3].split(',') else 1)
    elif cmd == 'login':
        sys.exit(login(pkg, sys.argv[3], sys.argv[4]))
    elif cmd == 'logout':
        sys.exit(logout(pkg))
