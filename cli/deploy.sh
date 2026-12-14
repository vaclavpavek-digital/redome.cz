#!/usr/bin/env bash
# ============================================================================
# Redome.cz – atomic deploy přes FTPS (zero-downtime swap)
# ============================================================================
#
# Postup:
#   1)  nahraj dist/  →  <FTP_PATH>/<branch>-next    (vedle live verze)
#   1b) zrcadli runtime state kontaktního formuláře:
#       <FTP_PATH>/<branch>/api/var/rl/  →  <branch>-next/api/var/rl/
#       (per-IP rate-limit čítače a sin-bin – ať útočník nemůže resetovat
#       stav prostým čekáním na deploy)
#   2)  přejmenuj <FTP_PATH>/<branch>      →  <branch>-prev   (záloha)
#   3)  přejmenuj <FTP_PATH>/<branch>-next →  <branch>        (nový live)
#   4)  smaž      <FTP_PATH>/<branch>-prev                    (úklid)
#
#   Při jakékoli chybě po kroku 2 se provede rollback (prev → live).
#
# Volání lokálně:
#   make deploy                       # použije aktuální git větev
#   BRANCH=nahled cli/deploy.sh       # explicit override
#
# Volání v GitHub Actions:
#   - job nastaví FTP_HOST/USER/PASSWORD/PATH ze secrets
#   - BRANCH dostane z GITHUB_REF_NAME automaticky
#
# Závislosti:
#   - lftp 4.x (apt-get install -y lftp / brew install lftp)
#   - dist/ s předbuildovaným statickým výstupem (`make build`)
# ============================================================================

# `-E` zajistí, že ERR trap platí i uvnitř funkcí a subshellů (např.
# `lftp_run`). Bez něj by selhání během `lftp_run` v krocích 2-4 vyskočilo
# ze skriptu bez rollbacku a nechalo live přejmenovaný na `-prev`.
set -eEuo pipefail

# ----- Konfigurace -----------------------------------------------------------

# Lokální .env (lftp ho potřebuje; v CI proměnné přicházejí z workflow env).
# shellcheck source=/dev/null
if [[ -f .env && -z "${CI:-}" ]]; then
  set -a
  source .env
  set +a
fi

if ! command -v lftp >/dev/null 2>&1; then
  echo "❌ Nenalezeno 'lftp'. Nainstaluj: apt-get install -y lftp (CI) nebo brew install lftp (macOS)." >&2
  exit 1
fi

: "${FTP_HOST:?FTP_HOST není nastaveno (.env nebo GitHub Secret)}"
: "${FTP_USER:?FTP_USER není nastaveno}"
: "${FTP_PASSWORD:?FTP_PASSWORD není nastaveno}"
: "${FTP_PATH:?FTP_PATH není nastaveno (base path, např. /www/subdom)}"

# Branch – override přes BRANCH env, jinak GitHub Actions ref, jinak git.
BRANCH="${BRANCH:-${GITHUB_REF_NAME:-$(git rev-parse --abbrev-ref HEAD 2>/dev/null || echo '')}}"
if [[ -z "$BRANCH" ]]; then
  echo "❌ Nelze zjistit větev (nastav BRANCH=… nebo pusť uvnitř git repa)" >&2
  exit 1
fi

# Sdílená slugify funkce (lib/_slugify.sh).
# shellcheck source=./lib/_slugify.sh
source "$(dirname "$0")/lib/_slugify.sh"

SLUG="$(slugify "$BRANCH")"
if [[ -z "$SLUG" ]]; then
  echo "❌ Slug z větve '$BRANCH' je prázdný – přejmenuj větev." >&2
  exit 1
fi

LOCAL_DIR="${LOCAL_DIR:-dist}"
if [[ ! -d "$LOCAL_DIR" ]]; then
  echo "❌ Adresář '$LOCAL_DIR' neexistuje – nejdřív 'make build'." >&2
  exit 1
fi

# Cesty na FTP (slug, ne raw branch – víc-úrovňové názvy větví by jinak
# vytvořily nechtěnou adresářovou strukturu).
REMOTE_BASE="${FTP_PATH%/}"
REMOTE_LIVE="${REMOTE_BASE}/${SLUG}"
REMOTE_NEXT="${REMOTE_LIVE}-next"
REMOTE_PREV="${REMOTE_LIVE}-prev"

# ----- lftp wrapper ----------------------------------------------------------

# Spustí libovolný lftp skript proti FTPS (explicit, port 21).
# `set net:max-retries 2` – při výpadku jen pár pokusů, ať to dlouho neviselo.
lftp_run() {
  lftp -c "
    set ssl:verify-certificate yes
    set ftp:ssl-force true
    set ftp:ssl-protect-data true
    set net:max-retries 2
    set net:reconnect-interval-base 5
    set cmd:fail-exit true
    open -u \"$FTP_USER\",\"$FTP_PASSWORD\" \"ftp://$FTP_HOST\"
    $*
  "
}

# ----- Rollback --------------------------------------------------------------

ROLLBACK_NEEDED=0

rollback() {
  local exit_code=$?
  if [[ $ROLLBACK_NEEDED -eq 1 ]]; then
    echo "⚠️  Chyba uprostřed swapu – vracím '$REMOTE_PREV' zpět na '$REMOTE_LIVE'…" >&2
    lftp_run "
      mv '$REMOTE_PREV' '$REMOTE_LIVE'
    " || echo "❌ Rollback selhal – zkontroluj stav na FTP ručně." >&2
  fi
  exit "$exit_code"
}

# Trap na ERR (set -e/-E ho dodrží i uvnitř funkcí) + SIGTERM/SIGINT (manuální
# cancel z GitHub UI, runner shutdown). Bez SIGTERM by GitHub cancel uprostřed
# swapu nezabalil rollback a live by zůstala přejmenovaná na -prev.
trap rollback ERR SIGTERM SIGINT

# ----- Anti-stale guard (jen v CI) ------------------------------------------

# Chrání proti race condition: starší CI run skončí build+upload, ale do aktivace
# swapu stihne nový push obsadit cílovou větev. Deploy starého commitu by přepsal
# novější verzi. Pokud `EXPECTED_SHA` nesouhlasí s aktuálním HEAD remote větve
# (podle GitHub API), odmítneme nasazení BEZ triggeru rollbacku (ještě jsme nic
# nepřejmenovali).
if [[ -n "${EXPECTED_SHA:-}" && -n "${GH_TOKEN:-}" && -n "${GITHUB_REPOSITORY:-}" ]]; then
  CURRENT_SHA=$(curl -fsS -H "Authorization: Bearer $GH_TOKEN" \
    "https://api.github.com/repos/$GITHUB_REPOSITORY/branches/$BRANCH" \
    | python3 -c "import json,sys;print(json.load(sys.stdin)['commit']['sha'])" \
    2>/dev/null || echo "")
  if [[ -n "$CURRENT_SHA" && "$CURRENT_SHA" != "$EXPECTED_SHA" ]]; then
    echo "⏭️  Větev '$BRANCH' už ukazuje na novější commit:" >&2
    echo "    HEAD    = $CURRENT_SHA" >&2
    echo "    build   = $EXPECTED_SHA" >&2
    echo "    Přeskakuji deploy – novější CI přijde a nasadí správně." >&2
    exit 0
  fi
fi

# ----- Vlastní deploy --------------------------------------------------------

echo "▶ Branch:       $BRANCH"
if [[ "$SLUG" != "$BRANCH" ]]; then
  echo "▶ Slug:         $SLUG"
fi
echo "▶ Lokál:        $LOCAL_DIR/"
echo "▶ FTP cíl:      ftps://$FTP_HOST$REMOTE_LIVE"
echo

# 1) Upload do <branch>-next (live verze běží bez přerušení vedle)
echo "1/4  Nahrávám $LOCAL_DIR/ → $REMOTE_NEXT …"
lftp_run "
  mkdir -p '$REMOTE_NEXT'
  mirror --reverse --delete --parallel=4 --verbose=1 '$LOCAL_DIR/' '$REMOTE_NEXT'
"

# 1b) Přenést runtime state kontaktního formuláře z aktuální live.
# `api/var/rl/` drží per-IP rate-limit čítače a `blocked_until` sin-bin
# timestamps. Bez tohoto kroku by atomic swap stav resetoval a útočník by
# si mohl „čekat na deploy" pro reset. Server-side `mirror` je rychlý
# (malé JSONy, typicky jednotky souborů). `|| true` – první deploy větve
# nemá live, mirror neexistujícího zdroje selže, což je očekávané.
echo "1b   Přenáším api/var/rl/ z live …"
lftp_run "
  mirror --parallel=4 '$REMOTE_LIVE/api/var/rl' '$REMOTE_NEXT/api/var/rl'
" 2>/dev/null || echo "      (bez state – první deploy nebo adresář chybí, OK)"

# 2) <branch> → <branch>-prev (záloha staré verze)
echo "2/4  Záloha: $REMOTE_LIVE → $REMOTE_PREV"
lftp_run "
  rm -r '$REMOTE_PREV'
" 2>/dev/null || true   # předchozí prev (pokud existuje) smažeme
lftp_run "
  mv '$REMOTE_LIVE' '$REMOTE_PREV'
" 2>/dev/null || true   # první deploy: live ještě neexistuje, OK

# Od teď je swap rozjetý – jakákoli chyba spustí rollback.
ROLLBACK_NEEDED=1

# 3) <branch>-next → <branch> (nová verze online)
echo "3/4  Aktivace: $REMOTE_NEXT → $REMOTE_LIVE"
lftp_run "
  mv '$REMOTE_NEXT' '$REMOTE_LIVE'
"

# Swap proběhl OK – rollback už není potřeba.
ROLLBACK_NEEDED=0

# 4) Úklid staré verze
echo "4/4  Mažu $REMOTE_PREV"
lftp_run "
  rm -r '$REMOTE_PREV'
" 2>/dev/null || echo "ℹ️  $REMOTE_PREV nebyl nalezen (první deploy), pokračuji."

echo
echo "✓ Hotovo – '$BRANCH' je živý na https://$SLUG.redome.cz"
