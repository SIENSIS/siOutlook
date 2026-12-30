#!/usr/bin/env bash
#
# install.sh — instal·la o ACTUALITZA el tema si_outlook_fluent i el plugin si_outlook_fluent_prefs
#              en una instal·lació de Roundcube 1.7.x ja funcionant.
#
# El mateix script serveix per a les dues coses: si detecta que ja està instal·lat,
# compara versions i, si n'hi ha una de nova, actualitza els fitxers SENSE tocar la
# configuració (ni config/config.inc.php ni la del plugin).
#
# Seguretat: executat com a root (sudo), l'script no escriu ni executa PHP dins de la carpeta de
# Roundcube com a root. Si la carpeta és d'un altre usuari (normalment el del servidor web), torna a
# executar-se com a aquest usuari (runuser) per copiar i modificar els fitxers, i root només escriu
# /etc/cron.d/si_send_later. El PHP de Roundcube (taula, migració, lectura del transport) s'executa
# sempre com a l'usuari web; si no es pot, aquell pas se salta i s'avisa.
#
# Ús (des de l'arrel de Roundcube, la carpeta que conté config/, skins/ i plugins/):
#
#   curl -fsSL https://raw.githubusercontent.com/siensis/siOutlook/main/install.sh | sudo bash
#
#   o bé, amb el fitxer descarregat:
#
#   sudo bash install.sh [opcions]
#
# Opcions:
#   --check             Només diu quina versió hi ha instal·lada i si n'hi ha una de nova.
#   --update            Força el mode actualització (error si no està instal·lat).
#   --force             Actualitza encara que la versió sigui la mateixa (o anterior).
#   --reconfigure       En una instal·lació existent, torna a escriure el bloc de configuració
#                       amb les opcions indicades (--force-skin / --no-default-skin).
#   --force-skin        Imposa el tema a tots els usuaris (afegeix 'skin' a dont_override).
#   --no-default-skin   No canvia el tema per defecte (només instal·la; cada usuari el pot triar).
#   --send-later        Instal·la també el plugin d'enviament programat si_send_later (taula a la
#                       base de dades, carpeta "Programats" i tasca de cron cada minut).
#   --no-send-later     No l'instal·la ni el pregunta.
#   --calendar          Instal·la també el plugin de calendari si_calendar (CalDAV, p. ex. Synology).
#   --no-calendar       No l'instal·la ni el pregunta.
#   --calendar-url URL  Servidor CalDAV per defecte (https://...) per al config.inc.php del calendari
#                       (si no s'indica, l'script el pregunta en instal·lar-lo).
#   --branch NOM        Branca del repositori (per defecte: main).
#   --source CARPETA    Fa servir una còpia local del repositori en lloc de descarregar-lo.
#   --dry-run           Mostra què faria sense canviar res.
#   --uninstall         Treu la configuració afegida (torna a 'elastic') i esborra el tema i el plugin.
#   -y, --yes           No demana confirmació.
#   -h, --help          Mostra aquesta ajuda.
#
# Què fa (instal·lació nova):
#   1. Comprova que és una instal·lació de Roundcube 1.7.x amb el tema Elastic.
#   2. Fa còpia de seguretat de config/config.inc.php i de les versions anteriors del tema/plugin
#      a si_outlook_fluent-backups/<data>/ (fora de skins/ i plugins/).
#   3. Descarrega el repositori públic (o fa servir --source) i copia
#      skins/si_outlook_fluent i plugins/si_outlook_fluent_prefs (sense enllaços simbòlics).
#   4. Crea plugins/si_outlook_fluent_prefs/config.inc.php a partir del .dist si no existeix
#      (no sobreescriu mai la configuració existent).
#   5. Afegeix al final de config/config.inc.php un bloc delimitat que activa el plugin
#      i posa el tema per defecte. El bloc es pot tornar a generar o treure (idempotent).
#   6. Valida la sintaxi PHP de la configuració; si falla, restaura la còpia de seguretat.
#
# Què fa (actualització, si ja està instal·lat):
#   1. Compara la versió instal·lada (skins/si_outlook_fluent/VERSION, que l'script hi escriu en
#      instal·lar) amb el fitxer VERSION de l'arrel del repositori.
#   2. Si n'hi ha una de nova: desa la versió anterior a si_outlook_fluent-backups/<data>/,
#      copia el tema i el plugin nous i conserva plugins/si_outlook_fluent_prefs/config.inc.php.
#   3. No modifica config/config.inc.php (es manté l'opció triada en instal·lar, p. ex. --force-skin).
#
set -euo pipefail

REPO="siensis/siOutlook"
BRANCH="main"
SKIN="si_outlook_fluent"
LEGACY_SKIN="outlook_fluent"     # nom del tema fins a la 1.3.0: es migra automàticament
PLUGIN="si_outlook_fluent_prefs"
LEGACY_PLUGIN="outlook_fluent_prefs" # nom del plugin fins a la 1.4.0: es migra automàticament
MARK_BEGIN="// >>> si_outlook_fluent (install.sh) — no editar aquest bloc a mà"
MARK_END="// <<< si_outlook_fluent (install.sh)"
LEGACY_BEGIN="// >>> outlook_fluent (install.sh) — no editar aquest bloc a mà"
LEGACY_END="// <<< outlook_fluent (install.sh)"

FORCE_SKIN=0
DEFAULT_SKIN=1
SOURCE=""
DRY_RUN=0
UNINSTALL=0
ASSUME_YES=0
CHECK_ONLY=0
FORCE_UPDATE=0
WANT_UPDATE=0
RECONFIGURE=0
SEND_LATER=""          # "" = preguntar (o actualitzar si ja hi és), 1 = sí, 0 = no
CALENDAR=""            # "" = preguntar (o actualitzar si ja hi és), 1 = sí, 0 = no
CAL_URL=""             # --calendar-url
CHILD_RESULT=""        # intern: fase sense privilegis llançada per root (fitxer on deixa la petició de cron)
ORIG_ARGS=("$@")

SL_PLUGIN="si_send_later"
SL_BEGIN="// >>> si_send_later (install.sh) — no editar aquest bloc a mà"
SL_END="// <<< si_send_later (install.sh)"
SL_CRON="/etc/cron.d/si_send_later"
# La tasca de cron porta sempre -d ffi.enable=0 (FFI crida biblioteques del sistema sense passar per
# disable_functions). Amb el transport 'smtp' tampoc no pot executar programes ni enviar amb mail():
# disable_functions=$SL_DISABLE i sendmail_path=/bin/false. putenv només el fa servir Roundcube per a
# l'autenticació GSSAPI, que la tasca no fa servir (l'SMTP és sense autenticar).
SL_DISABLE="exec,shell_exec,system,passthru,popen,proc_open,pcntl_exec,mail,mb_send_mail,putenv"
SL_LOCKDOWN=0          # 1 = la tasca de cron porta disable_functions i sendmail_path=/bin/false

CAL_PLUGIN="si_calendar"
CAL_BEGIN="// >>> si_calendar (install.sh) — no editar aquest bloc a mà"
CAL_END="// <<< si_calendar (install.sh)"

# --- utilitats ------------------------------------------------------------------
if [ -t 1 ]; then
    C_OK=$'\e[32m'; C_WARN=$'\e[33m'; C_ERR=$'\e[31m'; C_B=$'\e[1m'; C_0=$'\e[0m'
else
    C_OK=""; C_WARN=""; C_ERR=""; C_B=""; C_0=""
fi

info()  { printf '%s\n' "${C_B}==>${C_0} $*"; }
ok()    { printf '%s\n' "${C_OK}  ✔${C_0} $*"; }
warn()  { printf '%s\n' "${C_WARN}  !${C_0} $*" >&2; }
die()   { printf '%s\n' "${C_ERR}ERROR:${C_0} $*" >&2; exit 1; }
run()   { if [ "$DRY_RUN" -eq 1 ]; then printf '    [dry-run] %s\n' "$*"; else "$@"; fi; }

usage() { sed -n '2,/^set -euo/p' "$0" 2>/dev/null | grep '^#' | sed 's/^# \{0,1\}//'; exit 0; }

# Pregunta al terminal. Si s'executa amb "curl | bash", stdin és el script: es pregunta a /dev/tty.
# A la fase sense privilegis (llançada per root amb runuser), l'usuari web no pot obrir el terminal
# de qui ha fet sudo: root li passa obert al descriptor OF_TTY_FD.
tty_answer() {
    TTY_ANSWER=""
    if [ -n "${OF_TTY_FD:-}" ]; then
        printf '%s [s/N] ' "$1" >&"$OF_TTY_FD" || return 1
        read -r TTY_ANSWER <&"$OF_TTY_FD" || TTY_ANSWER=""
        return 0
    fi
    [ -r /dev/tty ] || return 1
    printf '%s [s/N] ' "$1" > /dev/tty
    read -r TTY_ANSWER < /dev/tty || TTY_ANSWER=""
}

# Resposta de text (una línia) al terminal; buida si no n'hi ha
tty_input() {
    TTY_ANSWER=""
    if [ -n "${OF_TTY_FD:-}" ]; then
        printf '%s ' "$1" >&"$OF_TTY_FD" || return 1
        read -r TTY_ANSWER <&"$OF_TTY_FD" || TTY_ANSWER=""
        return 0
    fi
    [ -r /dev/tty ] || return 1
    printf '%s ' "$1" > /dev/tty
    read -r TTY_ANSWER < /dev/tty || TTY_ANSWER=""
}

confirm() {
    [ "$ASSUME_YES" -eq 1 ] && return 0
    [ "$DRY_RUN" -eq 1 ] && return 0
    tty_answer "$1" || die "Cal confirmació però no hi ha terminal. Torna-ho a executar amb --yes."
    case "$TTY_ANSWER" in s|S|si|SI|sí|Sí|y|Y|yes) return 0 ;; *) die "Cancel·lat." ;; esac
}

ask() {
    # Pregunta sí/no; retorna 0 si la resposta és sí (sense terminal: no)
    tty_answer "$1" || return 1
    case "$TTY_ANSWER" in s|S|si|SI|sí|Sí|y|Y|yes) return 0 ;; *) return 1 ;; esac
}

# --- arguments ------------------------------------------------------------------
while [ $# -gt 0 ]; do
    case "$1" in
        --force-skin) FORCE_SKIN=1 ;;
        --no-default-skin) DEFAULT_SKIN=0 ;;
        --branch) BRANCH="${2:?falta el nom de la branca}"; shift ;;
        --source) SOURCE="${2:?falta la carpeta}"; shift ;;
        --dry-run) DRY_RUN=1 ;;
        --uninstall) UNINSTALL=1 ;;
        --check) CHECK_ONLY=1 ;;
        --update) WANT_UPDATE=1 ;;
        --force) FORCE_UPDATE=1 ;;
        --reconfigure) RECONFIGURE=1 ;;
        --send-later) SEND_LATER=1 ;;
        --no-send-later) SEND_LATER=0 ;;
        --calendar) CALENDAR=1 ;;
        --no-calendar) CALENDAR=0 ;;
        --calendar-url) CAL_URL="${2:?falta la URL}"; CALENDAR="${CALENDAR:-1}"; shift ;;
        -y|--yes) ASSUME_YES=1 ;;
        --_child-result) CHILD_RESULT="${2:?}"; shift ;;
        -h|--help) usage ;;
        *) die "Opció desconeguda: $1 (fes servir --help)" ;;
    esac
    shift
done

RC_ROOT="$(pwd)"
CONFIG="$RC_ROOT/config/config.inc.php"
STAMP="$(date +%Y%m%d-%H%M%S)-$$"
# Les còpies de les versions anteriors van fora de skins/ i plugins/: Roundcube mostraria
# una carpeta "skins/si_outlook_fluent.bak" com un tema més al selector d'aparença.
BACKUP_DIR="$RC_ROOT/si_outlook_fluent-backups/$STAMP"

# --- 1. comprovacions ------------------------------------------------------------
info "Comprovant la instal·lació de Roundcube a $RC_ROOT"

[ -f "$RC_ROOT/program/include/iniset.php" ] && [ -d "$RC_ROOT/skins" ] && [ -d "$RC_ROOT/plugins" ] \
    || die "No sembla l'arrel de Roundcube (falten program/include/iniset.php, skins/ o plugins/). Executa l'script des de la carpeta de Roundcube."
[ -f "$CONFIG" ] || die "No existeix $CONFIG"
if [ -n "$CHILD_RESULT" ]; then
    [ -w "$CONFIG" ] || [ "$DRY_RUN" -eq 1 ] || die "L'usuari $(id -un) no pot escriure $CONFIG: revisa'n el propietari i els permisos."
    for d in "$RC_ROOT/skins" "$RC_ROOT/plugins"; do
        [ -w "$d" ] || [ "$DRY_RUN" -eq 1 ] || die "L'usuari $(id -un) no pot escriure a $d: revisa'n el propietari i els permisos."
    done
else
    [ -w "$CONFIG" ] || [ "$DRY_RUN" -eq 1 ] || die "No es pot escriure $CONFIG (executa-ho com a root o amb sudo)."
fi

# Propietari dels fitxers (el mateix que els de skins/elastic, o el de la carpeta). stat no segueix
# enllaços simbòlics: és el propietari de l'entrada mateixa.
OWNER="$(stat -c '%U:%G' "$RC_ROOT/skins/elastic" 2>/dev/null || stat -c '%U:%G' "$RC_ROOT/skins")"
IS_ROOT=0
if [ "$(id -u)" -eq 0 ]; then IS_ROOT=1; fi

# Canvia el propietari només si som root (un usuari normal ja és el propietari del que crea)
own() {
    if [ "$IS_ROOT" -eq 1 ] && [ "$DRY_RUN" -eq 0 ]; then
        chown -h "$@" 2> /dev/null || return 1
    fi
    return 0
}

# --- privilegis -------------------------------------------------------------------
# La carpeta de Roundcube sol ser de l'usuari del servidor web, que en pot modificar els fitxers i
# posar-hi enllaços simbòlics. Executat com a root, l'script no ha d'executar PHP de dins de la carpeta
# ni escriure-hi: ho fa tot com a l'usuari que la controla (runuser) i root només escriu
# /etc/cron.d/si_send_later.

# Usuari que controla la carpeta de Roundcube:
#   ""          ningú més que root (tot és de root i no és modificable pel grup ni per altres)
#   <usuari>    l'únic usuari (no root) propietari d'alguna de les rutes que l'script toca
#   MULTI:<...> més d'un usuari diferent
#   NOWEB       rutes de root modificables pel grup o per altres, sense usuari web conegut
rc_controller() {
    local p o owners="" gw=0
    for p in "$RC_ROOT" "$RC_ROOT/config" "$CONFIG" "$RC_ROOT/skins" "$RC_ROOT/skins/elastic" "$RC_ROOT/plugins" \
        "$RC_ROOT/skins/$SKIN" "$RC_ROOT/plugins/$PLUGIN" "$RC_ROOT/plugins/$SL_PLUGIN" "$RC_ROOT/plugins/$CAL_PLUGIN" \
        "$RC_ROOT/skins/$LEGACY_SKIN" "$RC_ROOT/plugins/$LEGACY_PLUGIN" "$RC_ROOT/si_outlook_fluent-backups"; do
        if [ ! -e "$p" ] && [ ! -L "$p" ]; then continue; fi
        o="$(stat -c '%U' "$p" 2> /dev/null || true)"
        if [ -n "$o" ] && [ "$o" != "root" ]; then
            case " $owners " in *" $o "*) ;; *) owners="$owners $o" ;; esac
        elif [ ! -L "$p" ] && [ -n "$(find "$p" -maxdepth 0 -perm /022 2> /dev/null)" ]; then
            gw=1
        fi
    done
    owners="${owners# }"
    case "$owners" in
        *" "*) printf 'MULTI:%s' "$owners" ;;
        ?*) printf '%s' "$owners" ;;
        *) if [ "$gw" -eq 1 ]; then o="$(web_user)"; printf '%s' "${o:-NOWEB}"; fi ;;
    esac
}

# Descarrega el repositori (o en copia --source) a una carpeta temporal: SRC
fetch_source() {
    if [ -n "$SOURCE" ] && [ "${1:-}" != "copy" ]; then
        SRC="$(cd "$SOURCE" && pwd)"
        info "Fent servir la còpia local $SRC"
        return 0
    fi
    WORK="$(mktemp -d)"
    chmod 755 "$WORK"
    mkdir -p "$WORK/src"
    if [ -n "$SOURCE" ]; then
        (cd "$SOURCE" && tar --exclude=.git -cf - .) | tar -xf - -C "$WORK/src" || die "No s'ha pogut copiar $SOURCE"
        info "Fent servir la còpia local $SOURCE"
    else
        URL="https://codeload.github.com/$REPO/tar.gz/refs/heads/$BRANCH"
        info "Descarregant $REPO ($BRANCH)"
        if command -v curl > /dev/null; then
            curl -fsSL "$URL" -o "$WORK/src.tar.gz" || die "No s'ha pogut descarregar $URL"
        elif command -v wget > /dev/null; then
            wget -q "$URL" -O "$WORK/src.tar.gz" || die "No s'ha pogut descarregar $URL"
        else
            die "Cal curl o wget (o fes servir --source amb una còpia local del repositori)."
        fi
        tar -xzf "$WORK/src.tar.gz" -C "$WORK/src" --strip-components=1 || die "El fitxer descarregat no és vàlid."
        rm -f "$WORK/src.tar.gz"
        ok "Descarregat"
    fi
    chmod -R a+rX,go-w "$WORK/src"
    SRC="$WORK/src"
}

WORK=""
cleanup() { if [ -n "$WORK" ]; then rm -rf "$WORK"; fi; if [ -n "${ROOT_RESULT:-}" ]; then rm -f "$ROOT_RESULT"; fi; }
trap cleanup EXIT

# Root: fase sense privilegis amb l'usuari que controla la carpeta i, després, la tasca de cron
drop_privileges() {
    local u="$1" rc=0 arg skip=0 child=() line action="" lockdown=""
    command -v runuser > /dev/null || die "Cal l'ordre runuser (util-linux) per no treballar com a root dins de $RC_ROOT. Instal·la-la o executa l'script com a $u: sudo -u $u bash install.sh"
    id "$u" > /dev/null 2>&1 || die "L'usuari $u (propietari de fitxers de Roundcube) no existeix."
    info "La carpeta de Roundcube és de l'usuari $u: els fitxers es copien i es modifiquen com a $u (root només escriu $SL_CRON)"

    # Codi a instal·lar: una còpia de root, que l'usuari pot llegir però no modificar
    fetch_source copy
    [ -f "$SRC/install.sh" ] || die "La còpia del repositori no té install.sh"

    # Arguments originals, sense --source/--branch (la fase sense privilegis fa servir la còpia de root)
    for arg in "${ORIG_ARGS[@]}"; do
        if [ "$skip" -eq 1 ]; then skip=0; continue; fi
        case "$arg" in
            --source|--branch) skip=1 ;;
            --_child-result) skip=1 ;;
            *) child+=("$arg") ;;
        esac
    done

    ROOT_RESULT="$(mktemp)"
    chown "$u" "$ROOT_RESULT"
    chmod 600 "$ROOT_RESULT"

    PHP_BIN="$(command -v php || true)"
    if { exec 3<> /dev/tty; } 2> /dev/null; then
        runuser -u "$u" -- env HOME=/tmp OF_TTY_FD=3 PATH="$PATH" bash "$SRC/install.sh" \
            "${child[@]}" --source "$SRC" --_child-result "$ROOT_RESULT" || rc=$?
        exec 3>&-
    else
        runuser -u "$u" -- env HOME=/tmp PATH="$PATH" bash "$SRC/install.sh" \
            "${child[@]}" --source "$SRC" --_child-result "$ROOT_RESULT" < /dev/null || rc=$?
    fi
    [ "$rc" -eq 0 ] || exit "$rc"

    # Petició de la fase sense privilegis: només es fan servir valors fixos. L'usuari, l'ordre i
    # les rutes de la tasca de cron les decideix root.
    while IFS= read -r line; do
        case "$line" in
            CRON=install|CRON=remove|CRON=keep) action="${line#CRON=}" ;;
            LOCKDOWN=0|LOCKDOWN=1) lockdown="${line#LOCKDOWN=}" ;;
        esac
    done < "$ROOT_RESULT"

    case "$action" in
        install)
            SL_LOCKDOWN="${lockdown:-0}"
            # El bloqueig no es treu mai d'una tasca nostra que ja el porti
            if [ -f "$SL_CRON" ] && grep -qF "$RC_ROOT/plugins/$SL_PLUGIN/" "$SL_CRON" && grep -qF 'disable_functions' "$SL_CRON"; then
                SL_LOCKDOWN=1
            fi
            install_cron ;;
        remove) remove_cron ;;
        keep) ok "Tasca de cron: sense canvis" ;;
    esac
    exit 0
}


RC_VERSION="$(sed -n "s/.*define('RCMAIL_VERSION', *'\([^']*\)').*/\1/p" "$RC_ROOT/program/include/iniset.php" | head -n1)"
[ -n "$RC_VERSION" ] || die "No s'ha pogut llegir la versió de Roundcube."
case "$RC_VERSION" in
    1.7.*) ok "Roundcube $RC_VERSION" ;;
    *) warn "Roundcube $RC_VERSION: el tema s'ha provat amb la 1.7.7."; confirm "Vols continuar igualment?" ;;
esac

PHP_BIN="$(command -v php || true)"
[ -n "$PHP_BIN" ] || die "No es troba l'ordre 'php' (cal per validar la configuració)."


# --- bloc de configuració ---------------------------------------------------------
remove_block() {
    # Treu el bloc delimitat (si existeix) del fitxer indicat ($2/$3: marques, per defecte les del tema)
    local file="$1" begin="${2:-$MARK_BEGIN}" end="${3:-$MARK_END}" tmp
    tmp="$(mktemp)"
    awk -v b="$begin" -v e="$end" '
        index($0, b) == 1 { skip = 1; next }
        skip && index($0, e) == 1 { skip = 0; next }
        !skip { print }
    ' "$file" > "$tmp"
    cat "$tmp" > "$file"
    rm -f "$tmp"
}

strip_trailing_blank() {
    # Treu les línies en blanc del final (perquè reinstal·lar no les acumuli)
    local file="$1" tmp
    tmp="$(mktemp)"
    awk '{ lines[NR] = $0 } END { n = NR; while (n > 0 && lines[n] ~ /^[[:space:]]*$/) n--; for (i = 1; i <= n; i++) print lines[i] }' "$file" > "$tmp"
    cat "$tmp" > "$file"
    rm -f "$tmp"
}

config_block() {
    printf '%s\n' "$MARK_BEGIN"
    printf '%s\n' "\$config['plugins'] = array_values(array_unique(array_merge((array) (\$config['plugins'] ?? []), ['$PLUGIN'])));"
    if [ "$DEFAULT_SKIN" -eq 1 ]; then
        printf '%s\n' "\$config['skin'] = '$SKIN';"
    fi
    if [ "$FORCE_SKIN" -eq 1 ]; then
        printf '%s\n' "\$config['dont_override'] = array_values(array_unique(array_merge((array) (\$config['dont_override'] ?? []), ['skin'])));"
    fi
    printf '%s\n' "$MARK_END"
}

sl_config_block() {
    printf '%s\n' "$SL_BEGIN"
    printf '%s\n' "\$config['plugins'] = array_values(array_unique(array_merge((array) (\$config['plugins'] ?? []), ['$SL_PLUGIN'])));"
    printf '%s\n' "$SL_END"
}

cal_config_block() {
    printf '%s\n' "$CAL_BEGIN"
    printf '%s\n' "\$config['plugins'] = array_values(array_unique(array_merge((array) (\$config['plugins'] ?? []), ['$CAL_PLUGIN'])));"
    printf '%s\n' "$CAL_END"
}

write_config() {
    # $1 = 1 per afegir el bloc, 0 per només treure'l
    # $2 = "sl" per al bloc de si_send_later, "cal" per al de si_calendar (per defecte, el del tema)
    local add="$1" backup="$BACKUP_DIR/config.inc.php" tmp begin="$MARK_BEGIN" end="$MARK_END" blockfn=config_block
    if [ "${2:-}" = "sl" ]; then
        begin="$SL_BEGIN"; end="$SL_END"; blockfn=sl_config_block
    elif [ "${2:-}" = "cal" ]; then
        begin="$CAL_BEGIN"; end="$CAL_END"; blockfn=cal_config_block
    elif [ "${2:-}" = "legacy" ]; then
        begin="$LEGACY_BEGIN"; end="$LEGACY_END"
    fi
    if [ "$DRY_RUN" -eq 1 ]; then
        printf '    [dry-run] còpia de seguretat: %s\n' "$backup"
        [ "$add" -eq 1 ] && { printf '    [dry-run] bloc que s'"'"'afegiria a config.inc.php:\n'; "$blockfn" | sed 's/^/      /'; }
        return 0
    fi

    ensure_backup_dir
    # Només una còpia per execució: la de l'estat original
    if [ ! -f "$backup" ]; then
        cp -p "$CONFIG" "$backup"
        ok "Còpia de seguretat: $backup"
    fi

    remove_block "$CONFIG" "$begin" "$end"
    strip_trailing_blank "$CONFIG"

    if [ "$add" -eq 1 ]; then
        tmp="$(mktemp)"
        # Si el fitxer acaba amb "?>", el bloc va just abans
        if tail -c 200 "$CONFIG" | grep -q '?>[[:space:]]*$'; then
            OF_BLOCK="$("$blockfn")" awk '
                { lines[NR] = $0 }
                END {
                    last = 0
                    for (i = NR; i >= 1; i--) if (lines[i] ~ /\?>[[:space:]]*$/) { last = i; break }
                    for (i = 1; i <= NR; i++) { if (i == last) print ENVIRON["OF_BLOCK"]; print lines[i] }
                }' "$CONFIG" > "$tmp"
        else
            { cat "$CONFIG"; echo; "$blockfn"; } > "$tmp"
        fi
        cat "$tmp" > "$CONFIG"
        rm -f "$tmp"
    fi

    if ! "$PHP_BIN" -l "$CONFIG" > /dev/null 2>&1; then
        cp -p "$backup" "$CONFIG"
        die "La configuració resultant té errors de sintaxi PHP. S'ha restaurat la còpia de seguretat."
    fi
    ok "config/config.inc.php actualitzat i validat (php -l)"
}

# --- si_send_later: cron ------------------------------------------------------------
# Usuari del servidor web: el propietari de temp/ o logs/ de Roundcube (hi ha d'escriure).
# Mai root: el cron executaria Roundcube com a root i podria deixar registres que el web
# ja no podria escriure.
web_user() {
    local d u
    for d in "$RC_ROOT/temp" "$RC_ROOT/logs"; do
        if [ -d "$d" ]; then
            u="$(stat -c '%U' "$d" 2> /dev/null || true)"
            if [ -n "$u" ] && [ "$u" != "root" ] && [ "$u" != "UNKNOWN" ]; then
                printf '%s' "$u"
                return 0
            fi
        fi
    done
    u="${OWNER%%:*}"
    if [ "$u" != "root" ]; then
        printf '%s' "$u"
    fi
}

# Funcions bloquejades: les nostres i, per no treure mai cap protecció, les que ja hi hagués a la
# tasca nostra existent (p. ex. afegides a mà)
sl_disable_list() {
    local list="$SL_DISABLE" old f
    if [ -f "$SL_CRON" ] && grep -qF "$RC_ROOT/plugins/$SL_PLUGIN/" "$SL_CRON"; then
        old="$(sed -n "s/.*disable_functions=\([A-Za-z0-9_,]*\).*/\1/p" "$SL_CRON" | head -n1)"
        for f in ${old//,/ }; do
            case ",$list," in *",$f,"*) ;; *) list="$list,$f" ;; esac
        done
    fi
    printf '%s' "$list"
}

sl_cron_cmd() {
    # Rutes entre cometes simples (poden tenir espais)
    if [ "$SL_LOCKDOWN" -eq 1 ]; then
        printf "'%s' -d 'ffi.enable=0' -d 'disable_functions=%s' -d 'sendmail_path=/bin/false' '%s' > /dev/null 2>&1" \
            "$PHP_BIN" "$(sl_disable_list)" "$RC_ROOT/plugins/$SL_PLUGIN/bin/send_due.php"
    else
        printf "'%s' -d 'ffi.enable=0' '%s' > /dev/null 2>&1" "$PHP_BIN" "$RC_ROOT/plugins/$SL_PLUGIN/bin/send_due.php"
    fi
}

# El servidor de correu local respon a localhost:25 (salutació SMTP 220)?
smtp25_ok() {
    "$PHP_BIN" -r '
        $s = @fsockopen("localhost", 25, $errno, $errstr, 5);
        if (!$s) { exit(1); }
        stream_set_timeout($s, 5);
        $line = (string) fgets($s, 512);
        @fwrite($s, "QUIT\r\n");
        fclose($s);
        exit(strncmp($line, "220", 3) === 0 ? 0 : 1);
    ' > /dev/null 2>&1
}

# Transport configurat a plugins/si_send_later/config.inc.php (el que farà servir el plugin;
# si no hi és, 'sendmail', com el valor per defecte del codi)
sl_configured_transport() {
    # Mai com a root: el fitxer és modificable per l'usuari web. Si no es pot executar com a
    # l'usuari web, "?" (no se sap).
    rc_php env SL_CFG_FILE="$1" "$PHP_BIN" -r '
        error_reporting(0);
        $config = [];
        ob_start();
        include getenv("SL_CFG_FILE");
        ob_end_clean();
        $t = isset($config["si_send_later_transport"]) ? (string) $config["si_send_later_transport"] : "sendmail";
        echo $t === "" ? "sendmail" : $t;
    ' 2> /dev/null || printf '?'
}

# La línia de cron existent ($1) equival a la que es generaria ara ($2)? Han de ser iguals, amb una
# excepció: el camí de PHP pot ser diferent si és el mateix binari (p. ex. /bin/php i /usr/bin/php quan
# /bin és un enllaç a /usr/bin, com a Debian i Ubuntu). Es compara amb readlink -f, de manera que un altre
# PHP de debò diferent no hi passa, i la resta de la línia (opcions incloses) ha de ser idèntica.
sl_cron_same() {
    local have="$1" want="$2" hp wp hr wr
    [ "$have" = "$want" ] && return 0
    # PHP = la primera ruta entre cometes simples de cada línia
    hp="$(printf '%s\n' "$have" | sed -n "s/^[^']*'\([^']*\)'.*/\1/p")"
    wp="$(printf '%s\n' "$want" | sed -n "s/^[^']*'\([^']*\)'.*/\1/p")"
    [ -n "$hp" ] && [ -n "$wp" ] && [ "$hp" != "$wp" ] || return 1
    hr="$(readlink -f -- "$hp" 2> /dev/null || true)"
    wr="$(readlink -f -- "$wp" 2> /dev/null || true)"
    [ -n "$hr" ] && [ "$hr" = "$wr" ] || return 1
    [ "${have/"'$hp'"/"'$wp'"}" = "$want" ]
}

# Alguna línia (no comentada) de l'entrada estàndard equival a $1?
sl_cron_has() {
    local want="$1" line
    while IFS= read -r line; do
        case "$line" in ''|'#'*) continue ;; esac
        if sl_cron_same "$line" "$want"; then
            return 0
        fi
    done
    return 1
}

sl_cron_line() {
    printf '* * * * * %s %s\n' "$WEB_USER" "$(sl_cron_cmd)"
}

install_cron() {
    WEB_USER="$(web_user)"
    case "$RC_ROOT$PHP_BIN" in
        *"'"*)
            warn "La ruta de Roundcube o de php té cometes simples: afegeix la tasca de cron a mà (vegeu plugins/$SL_PLUGIN/README.md)."
            return 0 ;;
    esac
    if [ -z "$WEB_USER" ]; then
        # Una tasca nostra anterior que s'executava com a root es treu
        if [ -f "$SL_CRON" ] && grep -qF "$RC_ROOT/plugins/$SL_PLUGIN/" "$SL_CRON" \
            && grep -qE '^[^#]*[*] root ' "$SL_CRON"; then
            run rm -f "$SL_CRON"
            warn "S'ha tret $SL_CRON perquè s'executava com a root."
        fi
        warn "No s'ha pogut saber l'usuari del servidor web (temp/ i logs/ són de root): la tasca de cron NO s'instal·la."
        warn "No l'executis com a root. Afegeix aquesta línia al cron de l'usuari del servidor web (p. ex. sudo crontab -u www-data -e):"
        printf '      * * * * * %s\n' "$(sl_cron_cmd)"
        return 0
    fi
    if [ -d "$(dirname "$SL_CRON")" ] && { [ -w "$(dirname "$SL_CRON")" ] || [ "$DRY_RUN" -eq 1 ]; }; then
        if [ -f "$SL_CRON" ] && ! grep -qF "$RC_ROOT/plugins/$SL_PLUGIN/" "$SL_CRON"; then
            warn "$SL_CRON ja existeix i és d'una altra instal·lació de Roundcube: no es toca."
            warn "Afegeix aquesta línia al cron de l'usuari $WEB_USER (crontab -u $WEB_USER -e):"
            printf '      * * * * * %s\n' "$(sl_cron_cmd)"
            return 0
        fi
        if [ "$DRY_RUN" -eq 1 ]; then
            printf '    [dry-run] %s:\n      %s' "$SL_CRON" "$(sl_cron_line)"; echo
        else
            # La línia es calcula abans d'obrir el fitxer: la redirecció el buidaria i es perdrien les
            # funcions bloquejades que ja tenia
            local new_line
            new_line="$(sl_cron_line)"
            { printf '# si_send_later: envia els correus programats (instal·lat per install.sh)\n'; printf '%s\n' "$new_line"; } > "$SL_CRON"
            chmod 644 "$SL_CRON"
        fi
        if [ "$SL_LOCKDOWN" -eq 1 ]; then
            ok "Tasca de cron: $SL_CRON (cada minut, usuari $WEB_USER, sense FFI ni poder executar programes del sistema)"
        else
            ok "Tasca de cron: $SL_CRON (cada minut, usuari $WEB_USER, sense FFI)"
        fi
    elif [ -f "$SL_CRON" ] && sl_cron_has "$(sl_cron_line)" < "$SL_CRON"; then
        ok "Tasca de cron: $SL_CRON ja hi és i és correcta (cada minut, usuari $WEB_USER)"
    elif [ -f "$SL_CRON" ] && grep -qF "$RC_ROOT/plugins/$SL_PLUGIN/" "$SL_CRON"; then
        # Tasca nostra d'una versió anterior: s'ha de SUBSTITUIR (dues tasques enviarien en paral·lel)
        warn "La tasca de cron actual ($SL_CRON) és d'una versió anterior i cal root per canviar-la."
        warn "Torna a executar l'script amb sudo, o SUBSTITUEIX la línia que hi ha a $SL_CRON per aquesta"
        warn "(no n'afegeixis una altra al costat ni en un altre crontab: s'executarien totes dues):"
        printf '      * * * * * %s %s\n' "$WEB_USER" "$(sl_cron_cmd)"
    elif [ "$IS_ROOT" -eq 0 ] && crontab -l 2> /dev/null | grep -qF "$RC_ROOT/plugins/$SL_PLUGIN/bin/send_due.php"; then
        # La tasca és al crontab d'aquest usuari (afegida a mà)
        if crontab -l 2> /dev/null | sl_cron_has "* * * * * $(sl_cron_cmd)"; then
            ok "Tasca de cron: al crontab de $(id -un), correcta"
        else
            warn "La tasca de cron del crontab de $(id -un) és d'una versió anterior. Amb crontab -e, SUBSTITUEIX la línia"
            warn "de send_due.php per aquesta (no n'afegeixis una altra: s'executarien totes dues):"
            printf '      * * * * * %s\n' "$(sl_cron_cmd)"
        fi
    else
        warn "No es pot escriure $SL_CRON (cal root). Afegeix aquesta línia al cron de l'usuari $WEB_USER (crontab -u $WEB_USER -e),"
        warn "o torna a executar l'script amb sudo perquè la creï:"
        printf '      * * * * * %s\n' "$(sl_cron_cmd)"
    fi
}

as_owner() {
    # Executa l'ordre amb l'usuari del servidor web, com farà el cron. Si som root i no es pot
    # (sense usuari web o sense runuser), NO s'executa: mai PHP de dins de Roundcube com a root.
    local u
    if [ "$(id -u)" -ne 0 ]; then
        "$@"
        return
    fi
    u="$(web_user)"
    if [ -z "$u" ] || ! command -v runuser > /dev/null; then
        return 126
    fi
    runuser -u "$u" -- env HOME=/tmp "$@"
}

# Executa PHP de Roundcube (codi que l'usuari web pot modificar) com a l'usuari web i, a més, separat
# del terminal de qui ha fet sudo: nova sessió sense terminal de control (setsid, no pot obrir /dev/tty
# ni injectar-hi tecles), sense el descriptor 3 (el terminal que root passa a la fase sense privilegis)
# i amb stdin des de /dev/null. Les sortides les redirigeix qui el crida. Sense setsid, no s'executa.
rc_php() {
    if ! command -v setsid > /dev/null; then
        return 125
    fi
    as_owner setsid -w "$@" < /dev/null 3>&-
}

# Fitxers que una tasca de cron anterior executada com a root va deixar de root dins de temp/ i
# logs/: l'usuari web no els pot obrir i el cron no enviaria res. L'usuari web els substitueix per
# una còpia seva (la carpeta és seva). Sense chown de root: seguiria enllaços simbòlics.
LEFTOVERS_SH='
for f; do
    if [ -f "$f" ] && [ ! -L "$f" ] && [ "$(stat -c %U "$f" 2> /dev/null)" = "root" ]; then
        t="$f.new.$$"
        if cat "$f" > "$t" 2> /dev/null && mv -f "$t" "$f" 2> /dev/null; then
            echo "  ✔ ${f##*/} era de root (d'"'"'una tasca de cron anterior): ara és de $(id -un)"
        else
            rm -f "$t"
            echo "  ! ${f##*/} és de root i $(id -un) no el pot substituir: sudo rm $f" >&2
        fi
    fi
done'
fix_root_leftovers() {
    local files=("$RC_ROOT/temp/si_send_later.lock" "$RC_ROOT/logs/si_send_later.log" "$RC_ROOT/logs/si_send_later")
    [ "$DRY_RUN" -eq 1 ] && return 0
    if [ "$IS_ROOT" -eq 1 ]; then
        as_owner bash -c "$LEFTOVERS_SH" _ "${files[@]}" 3>&- || true
    else
        bash -c "$LEFTOVERS_SH" _ "${files[@]}" || true
    fi
}

# Tasca de cron: a la fase sense privilegis es demana a root; si no, es fa aquí mateix
cron_request() {
    if [ -n "$CHILD_RESULT" ]; then
        if [ "$DRY_RUN" -eq 0 ] || [ "$1" != "none" ]; then
            printf 'CRON=%s\nLOCKDOWN=%s\n' "$1" "$SL_LOCKDOWN" > "$CHILD_RESULT"
        fi
        return 0
    fi
    case "$1" in
        install) install_cron ;;
        remove) remove_cron ;;
        keep) ok "Tasca de cron: sense canvis" ;;
    esac
}

# Carpeta de còpies de seguretat. Si és de root (versions anteriors de l'script executades com a
# root), l'usuari web no hi pot escriure: es reanomena (les còpies antigues s'hi conserven) i se'n
# crea una de nova. Si no es pot, s'explica com resoldre-ho.
ensure_backup_dir() {
    local base="$RC_ROOT/si_outlook_fluent-backups" old who
    if [ "$DRY_RUN" -eq 1 ] || [ -n "${BACKUP_READY:-}" ]; then
        return 0
    fi
    if [ -L "$base" ]; then
        die "$base és un enllaç simbòlic: treu-lo (les còpies de seguretat han de quedar dins de Roundcube)."
    fi
    if [ -e "$base" ] && ! { [ -d "$base" ] && [ -w "$base" ] && [ -x "$base" ]; }; then
        who="$(stat -c '%U' "$base" 2> /dev/null || echo '?')"
        old="$base-$who-$STAMP"
        if mv "$base" "$old" 2> /dev/null; then
            warn "si_outlook_fluent-backups era de $who (d'una versió anterior de l'script executada com a root) i $(id -un) no hi pot escriure:"
            warn "s'ha reanomenat a ${old##*/} (les còpies antigues hi són) i se'n crea una de nova."
        else
            die "$(id -un) no pot escriure a $base (és de $who). Arregla-ho amb: sudo chown -R $(id -un): '$base'  i torna a executar l'script."
        fi
    fi
    mkdir -p "$BACKUP_DIR" || die "No es pot crear $BACKUP_DIR"
    BACKUP_READY=1
}

remove_cron() {
    if [ -f "$SL_CRON" ] && grep -qF "$RC_ROOT/plugins/$SL_PLUGIN/" "$SL_CRON"; then
        run rm -f "$SL_CRON"
        ok "Tasca de cron eliminada ($SL_CRON)"
    fi
}

# --- root: treballar com a l'usuari que controla la carpeta ---------------------------
# (abans de qualsevol escriptura dins de $RC_ROOT; fins aquí l'script només ha llegit)
if [ "$IS_ROOT" -eq 1 ] && [ -z "$CHILD_RESULT" ]; then
    CONTROLLER="$(rc_controller)"
    case "$CONTROLLER" in
        MULTI:*) die "Les carpetes de Roundcube són de diversos usuaris (${CONTROLLER#MULTI:}): no se sap amb quin treballar sense fer-ho com a root. Deixa-les d'un sol usuari o executa l'script com a l'usuari que toqui (sudo -u USUARI bash install.sh)." ;;
        NOWEB) die "Hi ha carpetes de Roundcube de root que el grup o altres usuaris poden modificar, i no se sap quin és l'usuari del servidor web (temp/ i logs/ són de root). Corregeix els permisos o executa l'script com a l'usuari web." ;;
        "") ;; # tot és de root i ningú més ho pot modificar: root pot treballar-hi directament
        *) drop_privileges "$CONTROLLER" ;;
    esac
fi

# --- desinstal·lació ---------------------------------------------------------------
if [ "$UNINSTALL" -eq 1 ]; then
    info "Desinstal·lant si_outlook_fluent"
    confirm "Es traurà la configuració afegida i s'esborraran skins/$SKIN, plugins/$PLUGIN i, si hi són, plugins/$SL_PLUGIN i plugins/$CAL_PLUGIN (amb còpia). Continuar?"
    write_config 0
    if grep -qF "$LEGACY_BEGIN" "$CONFIG"; then write_config 0 legacy; fi
    if grep -qF "$SL_BEGIN" "$CONFIG"; then write_config 0 sl; fi
    if grep -qF "$CAL_BEGIN" "$CONFIG"; then write_config 0 cal; fi
    cron_request remove
    for dir in "skins/$SKIN" "skins/$LEGACY_SKIN" "plugins/$PLUGIN" "plugins/$LEGACY_PLUGIN" "plugins/$SL_PLUGIN" "plugins/$CAL_PLUGIN"; do
        if [ -d "$RC_ROOT/$dir" ] || [ -L "$RC_ROOT/$dir" ]; then
            ensure_backup_dir
            run mkdir -p "$BACKUP_DIR/$(dirname "$dir")"
            run mv "$RC_ROOT/$dir" "$BACKUP_DIR/$dir"
            ok "$dir → si_outlook_fluent-backups/$STAMP/$dir"
        fi
    done
    info "Fet. Els usuaris tornen al tema per defecte de la configuració (elastic si no n'hi ha cap altre)."
    warn "Si algun usuari tenia '$SKIN' desat com a tema propi, Roundcube li mostrarà el tema per defecte."
    warn "si_send_later: la taula 'si_send_later' i la carpeta Programats dels usuaris no s'esborren."
    warn "si_calendar: les taules si_calendar_* (memòria cau) no s'esborren; els calendaris són al servidor CalDAV."
    exit 0
fi

[ -d "$RC_ROOT/skins/elastic" ] && [ -f "$RC_ROOT/skins/elastic/styles/styles.min.css" ] \
    || die "Falta el tema Elastic (skins/elastic): $SKIN en depèn."
ok "Tema Elastic present"

# --- 2. obtenir els fitxers ---------------------------------------------------------
fetch_source

[ -f "$SRC/skins/$SKIN/meta.json" ] || die "No es troba skins/$SKIN a $SRC"
[ -f "$SRC/plugins/$PLUGIN/$PLUGIN.php" ] || die "No es troba plugins/$PLUGIN a $SRC"

# Validació ràpida del PHP del plugin abans de copiar-lo
"$PHP_BIN" -l "$SRC/plugins/$PLUGIN/$PLUGIN.php" > /dev/null 2>&1 || die "El fitxer del plugin té errors de sintaxi PHP."

# Enviament programat: si ja hi és s'actualitza; si no, es pregunta (sense terminal o amb --yes: no)
if [ -z "$SEND_LATER" ]; then
    if [ -d "$RC_ROOT/plugins/$SL_PLUGIN" ]; then
        SEND_LATER=1
    elif [ "$CHECK_ONLY" -eq 0 ] && [ "$ASSUME_YES" -eq 0 ] && [ "$DRY_RUN" -eq 0 ] \
        && ask "Vols instal·lar també l'enviament programat (si_send_later: carpeta Programats i cron cada minut)?"; then
        SEND_LATER=1
    else
        SEND_LATER=0
    fi
fi
if [ "$SEND_LATER" -eq 1 ]; then
    [ -f "$SRC/plugins/$SL_PLUGIN/$SL_PLUGIN.php" ] || die "No es troba plugins/$SL_PLUGIN a $SRC"
    for f in "$SRC/plugins/$SL_PLUGIN/$SL_PLUGIN.php" "$SRC/plugins/$SL_PLUGIN/lib/si_send_later_queue.php" "$SRC/plugins/$SL_PLUGIN/bin/send_due.php"; do
        "$PHP_BIN" -l "$f" > /dev/null 2>&1 || die "$f té errors de sintaxi PHP."
    done
fi
SL_NEW=0
if [ "$SEND_LATER" -eq 1 ] && ! grep -qF "$SL_BEGIN" "$CONFIG"; then SL_NEW=1; fi

# Calendari: si ja hi és s'actualitza; si no, es pregunta (sense terminal o amb --yes: no)
if [ -z "$CALENDAR" ]; then
    if [ -d "$RC_ROOT/plugins/$CAL_PLUGIN" ]; then
        CALENDAR=1
    elif [ "$CHECK_ONLY" -eq 0 ] && [ "$ASSUME_YES" -eq 0 ] && [ "$DRY_RUN" -eq 0 ] \
        && ask "Vols instal·lar també el calendari (si_calendar: calendaris CalDAV, p. ex. de Synology)?"; then
        CALENDAR=1
    else
        CALENDAR=0
    fi
fi
if [ "$CALENDAR" -eq 1 ]; then
    [ -f "$SRC/plugins/$CAL_PLUGIN/$CAL_PLUGIN.php" ] || die "No es troba plugins/$CAL_PLUGIN a $SRC"
    for f in "$SRC/plugins/$CAL_PLUGIN/$CAL_PLUGIN.php" "$SRC/plugins/$CAL_PLUGIN"/lib/*.php; do
        "$PHP_BIN" -l "$f" > /dev/null 2>&1 || die "$f té errors de sintaxi PHP."
    done
    [ -f "$SRC/plugins/$CAL_PLUGIN/vendor/autoload.php" ] || die "Falta plugins/$CAL_PLUGIN/vendor (biblioteca sabre/vobject) a $SRC"
fi
CAL_NEW=0
if [ "$CALENDAR" -eq 1 ] && ! grep -qF "$CAL_BEGIN" "$CONFIG"; then CAL_NEW=1; fi

# Adreça del servidor CalDAV: només https, nom de servidor (i port) i camí sense caràcters estranys
# (va dins d'una cadena PHP entre cometes simples)
valid_cal_url() {
    printf '%s' "$1" | grep -qE '^https://[A-Za-z0-9.-]+(:[0-9]{1,5})?(/[A-Za-z0-9._~%/-]*)?$'
}
if [ -n "$CAL_URL" ] && ! valid_cal_url "$CAL_URL"; then
    die "--calendar-url: l'adreça ha de començar per https:// i tenir només el servidor (i el port) i un camí simple."
fi

# --- instal·lació nova o actualització? --------------------------------------------
read_version() { if [ -f "$1" ]; then tr -d ' \t\r\n' < "$1"; else echo ""; fi; }

# Font de la versió: VERSION a l'arrel del repositori (els paquets antics la tenien dins del tema)
NEW_VERSION="$(read_version "$SRC/VERSION")"
[ -n "$NEW_VERSION" ] || NEW_VERSION="$(read_version "$SRC/skins/$SKIN/VERSION")"
[ -n "$NEW_VERSION" ] || NEW_VERSION="desconeguda"
INSTALLED_VERSION="$(read_version "$RC_ROOT/skins/$SKIN/VERSION")"
HAS_BLOCK=0
if grep -qF "$MARK_BEGIN" "$CONFIG"; then HAS_BLOCK=1; fi

# Instal·lació amb noms antics (tema outlook_fluent fins a la 1.3.0, plugin i opcions
# outlook_fluent_* fins a la 1.4.0)?
LEGACY=0
if [ -d "$RC_ROOT/skins/$LEGACY_SKIN" ] || [ -d "$RC_ROOT/plugins/$LEGACY_PLUGIN" ] || grep -qF "$LEGACY_BEGIN" "$CONFIG" \
    || grep -qE "['\"]${LEGACY_SKIN}_" "$CONFIG" \
    || grep -qE "^[[:space:]]*\\\$config\[['\"]skin['\"]\][[:space:]]*=[[:space:]]*['\"]$LEGACY_SKIN['\"]" "$CONFIG" \
    || grep -qE "['\"]$LEGACY_SKIN:" "$CONFIG"; then
    LEGACY=1
    if grep -qF "$LEGACY_BEGIN" "$CONFIG"; then HAS_BLOCK=1; fi
    [ -n "$INSTALLED_VERSION" ] || INSTALLED_VERSION="$(read_version "$RC_ROOT/skins/$LEGACY_SKIN/VERSION")"
fi

if [ -d "$RC_ROOT/skins/$SKIN" ] || [ -d "$RC_ROOT/plugins/$PLUGIN" ] || [ "$HAS_BLOCK" -eq 1 ] || [ "$LEGACY" -eq 1 ]; then
    INSTALLED=1
    [ -n "$INSTALLED_VERSION" ] || INSTALLED_VERSION="anterior a 1.1.0"
else
    INSTALLED=0
    INSTALLED_VERSION="no instal·lat"
fi

# Compara versions x.y.z (cert si $1 < $2)
version_lt() {
    [ "$1" != "$2" ] && [ "$(printf '%s\n%s\n' "$1" "$2" | sort -V | head -n1)" = "$1" ]
}

UP_TO_DATE=0
if [ "$INSTALLED" -eq 1 ] && [ "$INSTALLED_VERSION" = "$NEW_VERSION" ] && [ "$LEGACY" -eq 0 ]; then
    UP_TO_DATE=1
fi

if [ "$CHECK_ONLY" -eq 1 ]; then
    printf '    Versió instal·lada:   %s\n' "$INSTALLED_VERSION"
    printf '    Versió disponible:    %s (%s)\n' "$NEW_VERSION" "${SOURCE:-$BRANCH}"
    if [ "$INSTALLED" -eq 0 ]; then
        info "No està instal·lat. Executa l'script sense --check per instal·lar-lo."
    elif [ "$UP_TO_DATE" -eq 1 ]; then
        info "Ja tens la darrera versió."
    else
        info "Hi ha una versió nova: executa l'script sense --check per actualitzar."
    fi
    if [ "$LEGACY" -eq 1 ]; then
        info "Instal·lació amb els noms antics ($LEGACY_SKIN, $LEGACY_PLUGIN): en actualitzar es migraran a $SKIN i $PLUGIN."
    fi
    exit 0
fi

if [ "$WANT_UPDATE" -eq 1 ] && [ "$INSTALLED" -eq 0 ]; then
    die "--update: $SKIN no està instal·lat en aquest Roundcube (executa l'script sense --update)."
fi

if [ "$INSTALLED" -eq 1 ] && [ "$RECONFIGURE" -eq 0 ]; then
    MODE="update"
else
    MODE="install"
fi

# Tasca de cron nostra d'una versió anterior (sense ffi.enable=0, o amb el bloqueig antic sense
# sendmail_path): encara que els fitxers ja siguin de la darrera versió (p. ex. actualitzats com a usuari
# web), cal tornar-hi per posar-la al dia
SL_CRON_OUTDATED=0
if [ "$SEND_LATER" -eq 1 ] && [ -f "$SL_CRON" ] && grep -qF "$RC_ROOT/plugins/$SL_PLUGIN/" "$SL_CRON"; then
    if ! grep -qF 'ffi.enable=0' "$SL_CRON" \
        || { grep -qF 'disable_functions' "$SL_CRON" && ! grep -qF 'sendmail_path=/bin/false' "$SL_CRON"; }; then
        SL_CRON_OUTDATED=1
    fi
fi

if [ "$MODE" = "update" ] && [ "$UP_TO_DATE" -eq 1 ] && [ "$FORCE_UPDATE" -eq 0 ] && [ "$SL_NEW" -eq 0 ] && [ "$CAL_NEW" -eq 0 ] \
    && [ "$SL_CRON_OUTDATED" -eq 1 ]; then
    info "Ja tens la versió $INSTALLED_VERSION, però la tasca de cron és d'una versió anterior: es posa al dia."
elif [ "$MODE" = "update" ] && [ "$UP_TO_DATE" -eq 1 ] && [ "$FORCE_UPDATE" -eq 0 ] && [ "$SL_NEW" -eq 0 ] && [ "$CAL_NEW" -eq 0 ]; then
    ok "Ja tens la darrera versió ($INSTALLED_VERSION). Res a fer."
    printf '    (Per reinstal·lar-la igualment: --force. Per canviar la configuració: --reconfigure)\n'
    exit 0
fi

if [ "$MODE" = "update" ] && [ "$INSTALLED_VERSION" != "anterior a 1.1.0" ] && [ "$NEW_VERSION" != "desconeguda" ] \
    && version_lt "$NEW_VERSION" "$INSTALLED_VERSION"; then
    warn "La versió disponible ($NEW_VERSION) és ANTERIOR a la instal·lada ($INSTALLED_VERSION)."
    [ "$FORCE_UPDATE" -eq 1 ] || die "No es torna a una versió anterior sense --force."
fi

echo
info "Resum"
printf '    Roundcube:            %s (%s)\n' "$RC_ROOT" "$RC_VERSION"
printf '    Propietari fitxers:   %s\n' "$OWNER"
printf '    Versió instal·lada:   %s\n' "$INSTALLED_VERSION"
printf '    Versió nova:          %s\n' "$NEW_VERSION"
if [ "$MODE" = "update" ]; then
    printf '    Operació:             ACTUALITZACIÓ (es conserva la configuració)\n'
else
    printf '    Operació:             %s\n' "$([ "$INSTALLED" -eq 1 ] && echo "REINSTAL·LACIÓ amb configuració nova" || echo "INSTAL·LACIÓ")"
    printf '    Tema per defecte:     %s\n' "$([ "$DEFAULT_SKIN" -eq 1 ] && echo "$SKIN" || echo "sense canvis")"
    printf '    Imposar a tothom:     %s\n' "$([ "$FORCE_SKIN" -eq 1 ] && echo "sí (dont_override)" || echo "no")"
fi
if [ "$LEGACY" -eq 1 ]; then
    printf '    Migració:             %s → %s (tema, plugin, config/config.inc.php i preferències dels usuaris)\n' "$LEGACY_SKIN" "$SKIN"
fi
printf '    Enviament programat:  %s\n' "$([ "$SEND_LATER" -eq 1 ] && { [ "$SL_NEW" -eq 1 ] && echo "s'instal·la (si_send_later + cron)" || echo "s'actualitza (si_send_later)"; } || echo "no")"
printf '    Calendari:            %s\n' "$([ "$CALENDAR" -eq 1 ] && { [ "$CAL_NEW" -eq 1 ] && echo "s'instal·la (si_calendar)" || echo "s'actualitza (si_calendar)"; } || echo "no")"
echo
if [ "$MODE" = "update" ]; then
    confirm "Actualitzar $SKIN a la versió $NEW_VERSION?"
else
    confirm "Instal·lar $SKIN?"
fi

# --- 3/4. copiar tema i plugin ------------------------------------------------------
install_dir() {
    # $1 = ruta relativa (skins/si_outlook_fluent o plugins/si_outlook_fluent_prefs)
    local rel="$1" dst="$RC_ROOT/$1" keep_cfg=""
    if [ -L "$dst" ]; then
        die "$rel és un enllaç simbòlic. Roundcube 1.7 no serveix fitxers estàtics a través d'enllaços que surten de la instal·lació: treu-lo i torna a executar l'script."
    fi
    if [ -d "$dst" ]; then
        # Conserva la configuració local del plugin
        if [ -f "$dst/config.inc.php" ]; then
            keep_cfg="$(mktemp)"
            cp -p "$dst/config.inc.php" "$keep_cfg"
        fi
        ensure_backup_dir
        run mkdir -p "$BACKUP_DIR/$(dirname "$rel")"
        run mv "$dst" "$BACKUP_DIR/$rel"
        ok "Versió anterior desada a si_outlook_fluent-backups/$STAMP/$rel"
    fi
    run cp -R "$SRC/$rel" "$dst"
    if [ -n "$keep_cfg" ]; then
        run cp -p "$keep_cfg" "$dst/config.inc.php"
        rm -f "$keep_cfg"
        ok "Conservat el config.inc.php existent de $rel"
    fi
    if [ "$IS_ROOT" -eq 1 ] && [ "$DRY_RUN" -eq 0 ]; then
        # Només quan root treballa directament (tot és de root): -h, sense seguir enllaços
        chown -R -h "$OWNER" "$dst" 2> /dev/null || warn "No s'ha pogut canviar el propietari de $rel a $OWNER"
    fi
    ok "Copiat $rel"
}

# --- migració del nom antic del tema (outlook_fluent* → si_outlook_fluent*) ----------------
migrate_legacy() {
    info "Migrant els noms antics ($LEGACY_SKIN*) a $SKIN*"
    local backup="$BACKUP_DIR/config.inc.php" tmp php n

    # 1. config/config.inc.php: marques del bloc, tema per defecte i claus de skin_logo
    if [ "$DRY_RUN" -eq 1 ]; then
        printf '    [dry-run] config.inc.php: %s → %s (bloc, $config['"'"'skin'"'"'] i skin_logo)\n' "$LEGACY_SKIN" "$SKIN"
    else
        ensure_backup_dir
        if [ ! -f "$backup" ]; then cp -p "$CONFIG" "$backup"; ok "Còpia de seguretat: $backup"; fi
        tmp="$(mktemp)"
        OLD_B="$LEGACY_BEGIN" OLD_E="$LEGACY_END" NEW_B="$MARK_BEGIN" NEW_E="$MARK_END" OLD="$LEGACY_SKIN" NEW="$SKIN" SQ="'" awk '
            index($0, ENVIRON["OLD_B"]) == 1 { print ENVIRON["NEW_B"]; next }
            index($0, ENVIRON["OLD_E"]) == 1 { print ENVIRON["NEW_E"]; next }
            {
                line = $0
                sq = ENVIRON["SQ"]; q = "[\"" sq "]"
                if (line ~ "^[[:space:]]*\\$config\\[" q "skin" q "\\][[:space:]]*=[[:space:]]*" q ENVIRON["OLD"] q)
                    sub(ENVIRON["OLD"], ENVIRON["NEW"], line)
                gsub(sq ENVIRON["OLD"] ":", sq ENVIRON["NEW"] ":", line)
                gsub("\"" ENVIRON["OLD"] ":", "\"" ENVIRON["NEW"] ":", line)
                gsub(sq ENVIRON["OLD"] "_", sq ENVIRON["NEW"] "_", line)
                gsub("\"" ENVIRON["OLD"] "_", "\"" ENVIRON["NEW"] "_", line)
                print line
            }' "$CONFIG" > "$tmp"
        cat "$tmp" > "$CONFIG"
        rm -f "$tmp"
        if ! "$PHP_BIN" -l "$CONFIG" > /dev/null 2>&1; then
            cp -p "$backup" "$CONFIG"
            die "La configuració migrada té errors de sintaxi PHP. S'ha restaurat la còpia de seguretat."
        fi
        ok "config/config.inc.php: $LEGACY_SKIN → $SKIN (tema, plugin, opcions i dont_override; validat amb php -l)"
    fi

    # 2. La carpeta antiga del tema surt de skins/ (si no, el selector mostraria dos temes)
    if [ -d "$RC_ROOT/skins/$LEGACY_SKIN" ]; then
        ensure_backup_dir
        run mkdir -p "$BACKUP_DIR/skins"
        run mv "$RC_ROOT/skins/$LEGACY_SKIN" "$BACKUP_DIR/skins/$LEGACY_SKIN"
        ok "skins/$LEGACY_SKIN → si_outlook_fluent-backups/$STAMP/skins/$LEGACY_SKIN"
    fi

    # 3. El plugin antic: surt de plugins/ i la seva configuració local passa al nou (amb les claus noves)
    if [ -d "$RC_ROOT/plugins/$LEGACY_PLUGIN" ]; then
        if [ -f "$RC_ROOT/plugins/$LEGACY_PLUGIN/config.inc.php" ] && [ "$DRY_RUN" -eq 0 ]; then
            LEGACY_PLUGIN_CFG="$(mktemp)"
            sed -e "s/\(['\"]\)${LEGACY_SKIN}_/\1${SKIN}_/g" "$RC_ROOT/plugins/$LEGACY_PLUGIN/config.inc.php" > "$LEGACY_PLUGIN_CFG"
        fi
        ensure_backup_dir
        run mkdir -p "$BACKUP_DIR/plugins"
        run mv "$RC_ROOT/plugins/$LEGACY_PLUGIN" "$BACKUP_DIR/plugins/$LEGACY_PLUGIN"
        ok "plugins/$LEGACY_PLUGIN → si_outlook_fluent-backups/$STAMP/plugins/$LEGACY_PLUGIN"
    fi

    # 4. Preferències dels usuaris: tema desat i preferències outlook_fluent_* → si_outlook_fluent_*
    if [ "$DRY_RUN" -eq 1 ]; then
        printf '    [dry-run] preferències dels usuaris: %s* → %s*\n' "$LEGACY_SKIN" "$SKIN"
        return 0
    fi
    php="$(mktemp --suffix=.php)"
    cat > "$php" << 'PHPEOF'
<?php
define('INSTALL_PATH', rtrim($argv[1], '/') . '/');
require INSTALL_PATH . 'program/include/clisetup.php';
$db = rcube::get_instance()->get_dbh();
$t = $db->table_name('users', true);
$res = $db->query("SELECT user_id, preferences FROM {$t} WHERE preferences LIKE ?", '%' . $argv[2] . '%');
$n = 0;
while ($res && ($row = $db->fetch_assoc($res))) {
    $p = @unserialize((string) $row['preferences']);
    if (!is_array($p)) {
        continue;
    }
    $changed = false;
    if (($p['skin'] ?? null) === $argv[2]) {
        $p['skin'] = $argv[3];
        $changed = true;
    }
    foreach (array_keys($p) as $k) {
        if (strpos($k, $argv[2] . '_') === 0) {
            $new = $argv[3] . substr($k, strlen($argv[2]));
            if (!array_key_exists($new, $p)) {
                $p[$new] = $p[$k];
            }
            unset($p[$k]);
            $changed = true;
        }
    }
    if ($changed) {
        $db->query("UPDATE {$t} SET preferences = ? WHERE user_id = ?", serialize($p), $row['user_id']);
        $n++;
    }
}
echo $db->is_error() ? 'error' : $n;
PHPEOF
    chmod 644 "$php"
    n="$(rc_php "$PHP_BIN" "$php" "$RC_ROOT" "$LEGACY_SKIN" "$SKIN" 2> /dev/null || echo error)"
    rm -f "$php"
    case "$n" in
        ''|*[!0-9]*) warn "No s'han pogut actualitzar les preferències dels usuaris (el plugin continua llegint els noms antics)." ;;
        *) ok "Preferències dels usuaris migrades: $n" ;;
    esac
}

if [ "$LEGACY" -eq 1 ]; then
    migrate_legacy
fi

info "Copiant el tema i el plugin"
install_dir "skins/$SKIN"
install_dir "plugins/$PLUGIN"
if [ -n "${LEGACY_PLUGIN_CFG:-}" ]; then
    if [ ! -f "$RC_ROOT/plugins/$PLUGIN/config.inc.php" ]; then
        cp "$LEGACY_PLUGIN_CFG" "$RC_ROOT/plugins/$PLUGIN/config.inc.php"
        own "$OWNER" "$RC_ROOT/plugins/$PLUGIN/config.inc.php" || true
        ok "Configuració de $LEGACY_PLUGIN traspassada a plugins/$PLUGIN/config.inc.php"
    fi
    rm -f "$LEGACY_PLUGIN_CFG"
fi
if [ "$SEND_LATER" -eq 1 ]; then
    install_dir "plugins/$SL_PLUGIN"
fi
if [ "$CALENDAR" -eq 1 ]; then
    install_dir "plugins/$CAL_PLUGIN"
fi

# Registra la versió instal·lada dins del tema (per a futures actualitzacions) i la posa als
# @import dels CSS (?v=...) perquè els navegadors no facin servir mòduls d'una versió anterior
# (el servidor els deixa a la memòria cau 7 dies i Roundcube només refresca styles.css).
if [ "$NEW_VERSION" != "desconeguda" ]; then
    for css in "$RC_ROOT/skins/$SKIN/styles/styles.css" "$RC_ROOT/skins/$SKIN/styles/embed.css"; do
        if [ -f "$css" ]; then
            run sed -i -E "s#@import url\(\"([^\"?]+\.css)(\?v=[^\"]*)?\"\)#@import url(\"\1?v=$NEW_VERSION\")#g" "$css"
        fi
    done
    if [ "$DRY_RUN" -eq 1 ]; then
        printf '    [dry-run] escriu %s a skins/%s/VERSION\n' "$NEW_VERSION" "$SKIN"
    else
        printf '%s\n' "$NEW_VERSION" > "$RC_ROOT/skins/$SKIN/VERSION"
        own "$OWNER" "$RC_ROOT/skins/$SKIN/VERSION" || true
    fi
fi

if [ ! -f "$RC_ROOT/plugins/$PLUGIN/config.inc.php" ] && [ -f "$RC_ROOT/plugins/$PLUGIN/config.inc.php.dist" ]; then
    run cp -p "$RC_ROOT/plugins/$PLUGIN/config.inc.php.dist" "$RC_ROOT/plugins/$PLUGIN/config.inc.php"
    ok "Creat plugins/$PLUGIN/config.inc.php (valors per defecte: taronja, 3 columnes, còmoda, automàtic)"
fi

# --- enviament programat: configuració, taula i cron -----------------------------------
if [ "$SEND_LATER" -eq 1 ]; then
    SL_CFG="$RC_ROOT/plugins/$SL_PLUGIN/config.inc.php"
    if [ ! -f "$SL_CFG" ]; then
        # Instal·lació nova: si el servidor de correu local respon a localhost:25, s'envia per SMTP
        # i la tasca de cron no pot executar programes del sistema. Si no, sendmail (valor per defecte).
        if smtp25_ok; then
            SL_LOCKDOWN=1
            if [ "$DRY_RUN" -eq 1 ]; then
                printf "    [dry-run] crea %s amb si_send_later_transport = 'smtp' (localhost:25 respon)\n" "plugins/$SL_PLUGIN/config.inc.php"
            else
                # Ha de definir $config (encara que sigui buit): si no, Roundcube anota un error a cada petició
                {
                    printf '<?php\n\n// Opcions locals de si_send_later (vegeu config.inc.php.dist)\n$config = [];\n\n'
                    printf '// install.sh: localhost:25 responia en instal·lar. Amb SMTP, la tasca de cron no necessita\n'
                    printf '// executar cap programa del sistema (porta -d disable_functions). Vegeu el README.\n'
                    printf "\$config['si_send_later_transport'] = 'smtp';\n"
                } > "$SL_CFG"
                own "$OWNER" "$SL_CFG" || true
            fi
            ok "Creat plugins/$SL_PLUGIN/config.inc.php: enviament per SMTP a localhost:25, sense autenticació"
        else
            if [ "$DRY_RUN" -eq 1 ]; then
                printf '    [dry-run] crea %s (sendmail: localhost:25 no respon)\n' "plugins/$SL_PLUGIN/config.inc.php"
            else
                printf '<?php\n\n// Opcions locals de si_send_later (vegeu config.inc.php.dist)\n$config = [];\n' > "$SL_CFG"
                own "$OWNER" "$SL_CFG" || true
            fi
            ok "Creat plugins/$SL_PLUGIN/config.inc.php (enviament amb sendmail, sense autenticació)"
            warn "localhost:25 no respon: s'enviarà amb sendmail i la tasca de cron ha de poder executar-lo,"
            warn "així que NO porta el bloqueig de programes del sistema. Si actives el servidor SMTP local, posa"
            warn "\$config['si_send_later_transport'] = 'smtp'; a plugins/$SL_PLUGIN/config.inc.php i torna a executar"
            warn "l'script per afegir el bloqueig a la tasca (vegeu plugins/$SL_PLUGIN/README.md)."
        fi
    else
        # Actualització: es conserva el config.inc.php de l'usuari. El bloqueig s'afegeix si el transport
        # és 'smtp' i no es treu mai d'una tasca nostra que ja el porti.
        SL_TRANSPORT="$(sl_configured_transport "$SL_CFG")"
        if [ "$SL_TRANSPORT" = "smtp" ]; then
            SL_LOCKDOWN=1
        fi
        if [ "$SL_TRANSPORT" = "?" ]; then
            SL_CRON_ACTION=keep
            warn "No s'ha pogut llegir el transport de plugins/$SL_PLUGIN/config.inc.php sense executar-lo com a root"
            warn "(cal l'usuari del servidor web, runuser i setsid): la tasca de cron es conserva tal com està."
        fi
        if [ -f "$SL_CRON" ] && grep -qF "$RC_ROOT/plugins/$SL_PLUGIN/" "$SL_CRON" && grep -qF 'disable_functions' "$SL_CRON"; then
            if [ "$SL_LOCKDOWN" -eq 0 ]; then
                warn "La tasca de cron ja bloqueja els programes del sistema, però el transport és '$SL_TRANSPORT':"
                warn "es manté el bloqueig. Amb 'sendmail' no s'enviarà res; posa \$config['si_send_later_transport'] = 'smtp';"
            fi
            SL_LOCKDOWN=1
        fi
    fi
    if [ ! -f "$SL_CFG" ]; then
        : # dry-run d'una instal·lació nova
    elif [ -f "$SL_CFG" ] && ! grep -q '\$config' "$SL_CFG" && grep -q '?>' "$SL_CFG"; then
        warn "plugins/$SL_PLUGIN/config.inc.php no defineix \$config: afegeix-hi \$config = []; abans de ?>."
    elif [ -f "$SL_CFG" ] && ! grep -q '\$config' "$SL_CFG"; then
        # Fitxer creat per versions anteriors de l'script sense $config: es repara
        if [ "$DRY_RUN" -eq 1 ]; then
            printf '    [dry-run] afegeix $config = []; a %s\n' "$SL_CFG"
        else
            printf '$config = [];\n' >> "$SL_CFG"
            if "$PHP_BIN" -l "$SL_CFG" > /dev/null 2>&1; then
                ok "Reparat plugins/$SL_PLUGIN/config.inc.php (no definia \$config i Roundcube ho anotava com a error)"
            else
                warn "plugins/$SL_PLUGIN/config.inc.php té errors de sintaxi PHP: revisa'l a mà."
            fi
        fi
    fi
    if [ "$DRY_RUN" -eq 1 ]; then
        printf '    [dry-run] crea la taula si_send_later (bin/send_due.php --init)\n'
    elif rc_php "$PHP_BIN" "$RC_ROOT/plugins/$SL_PLUGIN/bin/send_due.php" --init > /dev/null 2>&1; then
        ok "Taula si_send_later preparada a la base de dades"
    else
        warn "No s'ha pogut crear la taula si_send_later: es tornarà a provar en el primer enviament (vegeu plugins/$SL_PLUGIN/README.md)."
    fi
    fix_root_leftovers
    cron_request "${SL_CRON_ACTION:-install}"
    if [ "$SL_NEW" -eq 1 ]; then
        write_config 1 sl
    fi
fi

# --- calendari: configuració ----------------------------------------------------------------
if [ "$CALENDAR" -eq 1 ]; then
    CAL_CFG="$RC_ROOT/plugins/$CAL_PLUGIN/config.inc.php"
    if [ -f "$CAL_CFG" ]; then
        [ -z "$CAL_URL" ] || warn "--calendar-url: plugins/$CAL_PLUGIN/config.inc.php ja existeix i es conserva (canvia-hi si_calendar_default_url a mà)."
    else
        # Instal·lació nova: es demana el servidor CalDAV per defecte [D-033]
        if [ -z "$CAL_URL" ] && [ "$ASSUME_YES" -eq 0 ] && [ "$DRY_RUN" -eq 0 ]; then
            while tty_input "Adreça del servidor CalDAV per defecte (https://..., n'hi ha prou amb el nom; deixa-ho buit per posar-la més tard):"; do
                if [ -z "$TTY_ANSWER" ] || valid_cal_url "$TTY_ANSWER"; then
                    CAL_URL="$TTY_ANSWER"
                    break
                fi
                warn "Ha de començar per https:// i tenir només el servidor (i el port) i un camí simple."
            done
        fi
        if [ "$DRY_RUN" -eq 1 ]; then
            printf '    [dry-run] crea %s (servidor: %s)\n' "plugins/$CAL_PLUGIN/config.inc.php" "${CAL_URL:-sense}"
        else
            {
                printf '<?php\n\n// Opcions locals de si_calendar (vegeu config.inc.php.dist)\n$config = [];\n\n'
                printf '// Servidor CalDAV per defecte (els usuaris el poden canviar només a servidors permesos:\n'
                printf '// aquest i els de si_calendar_allowed_hosts)\n'
                printf "\$config['si_calendar_default_url'] = '%s';\n" "$CAL_URL"
            } > "$CAL_CFG"
            own "$OWNER" "$CAL_CFG" || true
            if ! "$PHP_BIN" -l "$CAL_CFG" > /dev/null 2>&1; then
                printf '<?php\n\n$config = [];\n' > "$CAL_CFG"
                warn "No s'ha pogut escriure l'adreça a plugins/$CAL_PLUGIN/config.inc.php: posa-la a mà."
            fi
        fi
        if [ -n "$CAL_URL" ]; then
            ok "Creat plugins/$CAL_PLUGIN/config.inc.php (servidor CalDAV: $CAL_URL)"
        else
            ok "Creat plugins/$CAL_PLUGIN/config.inc.php"
            warn "Sense servidor CalDAV per defecte: posa'l a \$config['si_calendar_default_url'] de plugins/$CAL_PLUGIN/config.inc.php."
        fi
    fi
    if ! "$PHP_BIN" -r 'exit(extension_loaded("curl") && extension_loaded("dom") && extension_loaded("mbstring") ? 0 : 1);' 2> /dev/null; then
        warn "si_calendar necessita les extensions de PHP curl, dom i mbstring (al PHP de la línia d'ordres en falta alguna; comprova el del servidor web)."
    fi
    if [ "$CAL_NEW" -eq 1 ]; then
        write_config 1 cal
    fi
fi

# --- 5/6. configuració ----------------------------------------------------------------
if [ "$MODE" = "update" ]; then
    if [ "$HAS_BLOCK" -eq 1 ]; then
        ok "config/config.inc.php: sense canvis (es manté la configuració de la instal·lació)"
    else
        ok "config/config.inc.php: sense canvis (instal·lació manual detectada; no s'hi afegeix res)"
    fi
    echo
    info "Actualització completada: $INSTALLED_VERSION → $NEW_VERSION"
    printf '\n  Següents passos:\n'
    printf '    1. Recarrega el webmail (Ctrl+F5) i comprova que tot es veu bé.\n'
    printf '    2. Revisa el registre d'"'"'errors:  tail -n 50 %s/logs/errors.log\n' "$RC_ROOT"
    printf '    3. Versió anterior desada a:     %s\n\n' "$BACKUP_DIR"
    exit 0
fi

info "Activant el plugin i el tema a config/config.inc.php"
write_config 1

# --- avisos finals -----------------------------------------------------------------------
echo
info "Instal·lació completada (versió $NEW_VERSION)"
if grep -q "identity_switch" "$CONFIG" 2> /dev/null; then
    warn "identity_switch: omple el camp 'delimitador IMAP' de cada identitat (si és buit, Roundcube dona error)."
fi
if [ "$DEFAULT_SKIN" -eq 1 ] && [ "$FORCE_SKIN" -eq 0 ]; then
    warn "Els usuaris que ja tenien un tema triat el conserven. Per imposar-lo a tothom: --force-skin"
fi
cat << EOF

  Següents passos:
    1. Obre el webmail en una finestra privada i inicia sessió.
    2. Revisa el registre d'errors:  tail -n 50 $RC_ROOT/logs/errors.log
    3. Per desfer-ho:               bash install.sh --uninstall
       Còpies de seguretat:         $BACKUP_DIR

EOF
