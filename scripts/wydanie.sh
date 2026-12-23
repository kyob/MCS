#!/usr/bin/env bash
# Nowe wydanie MCS: numer RRRR.MM.N, tag i GitHub Release z listą scalonych PR.
# Uruchamiaj lokalnie w klonie repo. Wymaga: git, gh (zalogowany).
#
#   scripts/wydanie.sh         podgląd, nic nie tworzy
#   scripts/wydanie.sh --yes   tworzy tag i wydanie
set -euo pipefail

REPO="kyob/MCS"
cd "$(dirname "$0")/.."

case "${1:-}" in
  "") YES=0 ;;
  --yes) YES=1 ;;
  *) sed -n '2,7p' "$0"; exit 2 ;;
esac

git fetch --quiet --tags origin main
SHA="$(git rev-parse origin/main)"
OSTATNI="$(git tag --list --merged "$SHA" --sort=-v:refname | grep -E '^[0-9]{4}\.[0-9]{1,2}\.[0-9]+$' | head -n1 || true)"

if [[ -n "$OSTATNI" && "$(git rev-parse "$OSTATNI^{commit}")" == "$SHA" ]]; then
  echo "Brak zmian od wydania $OSTATNI." >&2
  exit 1
fi

CI="$(gh api "repos/$REPO/commits/$SHA/check-runs" --jq '[.check_runs[] | select(.app.slug == "github-actions") | .conclusion] | if length == 0 then "brak" elif all(. == "success") then "success" else "blad" end')"
if [[ "$CI" != "success" ]]; then
  echo "CI na main (${SHA:0:7}) nie jest zielone: $CI." >&2
  exit 1
fi

MIESIAC="$(date +%Y.%-m)"
N="$(git tag --list "$MIESIAC.*" | sed "s/^$MIESIAC\.//" | grep -E '^[0-9]+$' | sort -n | tail -n1 || true)"
TAG="$MIESIAC.$(( ${N:-0} + 1 ))"

NOTATKI="$(mktemp)"
trap 'rm -f "$NOTATKI"' EXIT

if [[ -n "$OSTATNI" ]]; then
  if [[ -n "$(git diff --name-only --diff-filter=A "$OSTATNI" "$SHA" -- app/Database/Migrations)" ]]; then
    MIGRACJA="tak (\`php spark migrate\`)"
  else
    MIGRACJA="nie"
  fi
  printf '**Migracja bazy:** %s\n\n' "$MIGRACJA" > "$NOTATKI"
  gh api "repos/$REPO/releases/generate-notes" -f tag_name="$TAG" -f target_commitish="$SHA" \
    -f previous_tag_name="$OSTATNI" --jq .body >> "$NOTATKI"
else
  # Pierwsze wydanie: opis z CHANGELOG.md.
  git show "$SHA:CHANGELOG.md" | sed '1,/^## /d' > "$NOTATKI"
fi

echo "Wydanie:   $TAG (poprzednie: ${OSTATNI:-brak})"
echo "Commit:    $SHA"
echo "---"
cat "$NOTATKI"
echo "---"

if [[ "$YES" -ne 1 ]]; then
  echo "PODGLĄD: nic nie utworzono. Uruchom z --yes."
  exit 0
fi

gh release create "$TAG" -R "$REPO" --target "$SHA" --title "MCS $TAG" --notes-file "$NOTATKI"
git fetch --quiet --tags origin
