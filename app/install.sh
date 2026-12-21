#!/usr/bin/env bash
# Installation complète en UNE commande (Raspberry Pi, PC Linux, macOS, Windows avec Git Bash) :
#   ./install.sh
#
# Partout :
#   1. installe Docker s'il manque (Linux / Raspberry ; sur Windows et macOS : Docker Desktop) ;
#   2. crée .env avec des mots de passe aléatoires (s'il n'existe pas) ;
#   3. construit et démarre l'application, puis attend que le site réponde.
# Sur un Raspberry Pi, en plus (internet par câble Ethernet) :
#   4. récepteur Bluetooth, Wi-Fi du tournoi avec portail, fond d'écran, raccourci,
#      démarrage automatique du site.
#
# Options :
#   --sans-wifi            Raspberry : seulement l'application (étapes 1 à 3)
#   autres options         transmises à raspberry/install_wifi.sh, ex. --ssid "Tournoi" --pays CH
# Le script peut être relancé sans risque : ce qui est déjà fait est conservé.
set -euo pipefail
cd "$(dirname "$0")"

die() { echo "❌ $*" >&2; exit 1; }

AVEC_WIFI=1; OPTIONS_WIFI=()
for a in "$@"; do
    case $a in
        --sans-wifi) AVEC_WIFI=0 ;;
        -h|--help) sed -n '2,17p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) OPTIONS_WIFI+=("$a") ;;
    esac
done

LINUX=0; [ "$(uname -s)" = Linux ] && LINUX=1
PI=0; grep -qsai 'raspberry pi' /proc/device-tree/model && PI=1
if (( ! PI )) && (( ${#OPTIONS_WIFI[@]} )); then die "option inconnue : ${OPTIONS_WIFI[0]} (voir --help)"; fi

# Utilisateur normal, même si le script est lancé avec sudo
UTILISATEUR=${SUDO_USER:-$(id -un)}
en_root() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo "$@"; fi; }

# ── 1. Docker ────────────────────────────────────────────────────────────────
if (( LINUX )) && { ! command -v docker >/dev/null || ! docker compose version >/dev/null 2>&1; }; then
    command -v apt-get >/dev/null || die "Docker n'est pas installé : https://docs.docker.com/engine/install/"
    echo "⏳ Installation de Docker (script officiel get.docker.com, quelques minutes)…"
    command -v curl >/dev/null || { en_root apt-get update -qq; en_root apt-get install -y -qq curl ca-certificates; }
    script=$(mktemp)
    curl -fsSL https://get.docker.com -o "$script" || die "téléchargement de Docker impossible : vérifiez la connexion internet."
    en_root sh "$script"
    rm -f "$script"
    [ "$UTILISATEUR" = root ] || en_root usermod -aG docker "$UTILISATEUR"
    echo "✅ Docker installé"
fi
command -v docker >/dev/null || die "Docker n'est pas installé : https://docs.docker.com/get-docker/"

DOCKER=(docker)
if ! docker info >/dev/null 2>&1; then
    (( LINUX )) || die "Docker est installé mais pas démarré (lancer Docker Desktop)."
    # Service arrêté, ou groupe « docker » pas encore actif dans cette session : on passe par sudo
    if command -v systemctl >/dev/null; then en_root systemctl enable --now docker >/dev/null 2>&1 || true; fi
    en_root docker info >/dev/null 2>&1 || die "Docker ne démarre pas : sudo systemctl status docker"
    if [ "$(id -u)" != 0 ]; then DOCKER=(sudo docker); fi
fi

# Application déjà installée depuis un autre dossier : ne pas créer une 2e base vide à côté
ICI=$(pwd -P)
if command -v cygpath >/dev/null; then ICI=$(cygpath -w "$ICI"); fi
for conteneur in sabre_db sabre_web; do
    AUTRE=$("${DOCKER[@]}" inspect -f '{{index .Config.Labels "com.docker.compose.project.working_dir"}}' "$conteneur" 2>/dev/null || true)
    if [ -n "$AUTRE" ] && [ "$AUTRE" != "$ICI" ]; then
        die "l'application est déjà installée dans « $AUTRE » (avec sa base de données).
   Relancez l'installation depuis ce dossier, ou retirez d'abord l'ancienne :
   cd \"$AUTRE\" && docker compose down     (la base de données est conservée)"
    fi
done

# ── 2. Configuration ─────────────────────────────────────────────────────────
mdp() { openssl rand -hex 16 2>/dev/null || od -An -N16 -tx1 /dev/urandom | tr -d ' \n'; }

if [ ! -f .env ]; then
    ( umask 077
      sed -e "s/^DB_ROOT_PASSWORD=.*/DB_ROOT_PASSWORD=$(mdp)/" \
          -e "s/^DB_PASS=.*/DB_PASS=$(mdp)/" .env.example > .env )
    if [ "$(id -u)" = 0 ] && [ "$UTILISATEUR" != root ]; then chown "$UTILISATEUR": .env; fi
    echo "✅ .env créé avec des mots de passe aléatoires"
else
    echo "ℹ️  .env existe déjà : il est conservé"
fi

# Puce Bluetooth du Raspberry : récepteur des sabres et télécommandes
if (( PI )) && [ -d /sys/class/bluetooth/hci0 ]; then
    PROFILS=$(grep -E '^COMPOSE_PROFILES=' .env | tail -1 | cut -d= -f2 || true)
    case ",$PROFILS," in
        *,ble,*) ;;
        *) sed -i '/^COMPOSE_PROFILES=/d' .env; echo "COMPOSE_PROFILES=${PROFILS:+$PROFILS,}ble" >> .env
           echo "✅ récepteur Bluetooth activé" ;;
    esac
fi

# ── 3. Application ───────────────────────────────────────────────────────────
"${DOCKER[@]}" compose up -d --build

PORT=$(grep -E '^APP_PORT=' .env | tail -1 | cut -d= -f2 | tr -d '\r' || true)
URL="http://localhost:${PORT:-8080}"
echo "⏳ Démarrage de l'application…"
PRET=0
for _ in $(seq 1 90); do
    if curl -fs -o /dev/null "$URL/login.php"; then PRET=1; break; fi
    sleep 2
done
(( PRET )) || die "le site ne répond pas. Voir les journaux : docker compose logs web db"
echo "✅ Application prête : $URL"

# ── 4. Raspberry Pi : Wi-Fi du tournoi, écran, raccourci ─────────────────────
WIFI_FAIT=0
if (( PI && AVEC_WIFI )); then
    if [ ! -d /sys/class/net/wlan0 ]; then
        echo "ℹ️  Pas de puce Wi-Fi (wlan0) : Wi-Fi du tournoi non installé."
    elif ! grep -qv 'dev wlan0' <<< "$(ip route show default | grep . || echo 'dev wlan0')"; then
        echo "⚠️  Ce Raspberry n'a pas internet par câble : le Wi-Fi du tournoi n'a pas été installé"
        echo "   (il couperait la connexion). Branchez un câble Ethernet, puis relancez ./install.sh"
    else
        en_root bash raspberry/install_wifi.sh --oui ${OPTIONS_WIFI[@]+"${OPTIONS_WIFI[@]}"}
        WIFI_FAIT=1
        if [ "$UTILISATEUR" != root ] && command -v pcmanfm >/dev/null; then
            en_root bash raspberry/install_ecran.sh --sans-maj
            if [ "$(id -u)" = 0 ]; then sudo -H -u "$UTILISATEUR" bash raspberry/install_raccourci.sh
            else bash raspberry/install_raccourci.sh; fi
        else
            echo "ℹ️  Pas de bureau graphique : fond d'écran et raccourci non installés."
        fi
    fi
fi

echo
echo "✅ Installation terminée"
echo "   Site           : $URL"
if (( LINUX )); then
    IP=$(hostname -I 2>/dev/null | awk '{print $1}' || true)
    if [ -n "$IP" ]; then echo "   Réseau local   : http://$IP:${PORT:-8080}"; fi
fi
echo "   Écran de salle : $URL/ecran.php"
echo "   Compte système : admin / Super (mot de passe imposé, non modifiable)"
if (( WIFI_FAIT )); then echo "   Dernière étape : sudo reboot (fond d'écran et démarrage automatique)"; fi
