#!/usr/bin/env bash
# make fonts: downloads the OFL fonts used by the render service from the google/fonts repository.
# Idempotent: skips files that already exist. Licenses are saved next to the fonts.
set -euo pipefail
cd "$(dirname "$0")/../services/render"
mkdir -p fonts
base="https://raw.githubusercontent.com/google/fonts/main/ofl"

fetch() { # fetch <repo path> <local name>
  if [ -s "fonts/$2" ]; then echo "exists  fonts/$2"; return; fi
  curl -fsSL --retry 3 -o "fonts/$2.part" "$base/$1"
  mv "fonts/$2.part" "fonts/$2"
  echo "fetched fonts/$2"
}

fetch "inter/Inter%5Bopsz,wght%5D.ttf" "InterVariable.ttf"
fetch "inter/OFL.txt" "Inter-OFL.txt"
fetch "vazirmatn/Vazirmatn%5Bwght%5D.ttf" "VazirmatnVariable.ttf"
fetch "vazirmatn/OFL.txt" "Vazirmatn-OFL.txt"
fetch "notonaskharabic/NotoNaskhArabic%5Bwght%5D.ttf" "NotoNaskhArabicVariable.ttf"
fetch "notonaskharabic/OFL.txt" "NotoNaskhArabic-OFL.txt"
fetch "notosansarabic/NotoSansArabic%5Bwdth,wght%5D.ttf" "NotoSansArabicVariable.ttf"
fetch "notosansarabic/OFL.txt" "NotoSansArabic-OFL.txt"
