#!/usr/bin/env python3
"""Build .po and .mo files from siternet-website-migration.pot and translations.json."""
import json
import os
import subprocess
import sys

try:
    import polib
except ImportError:
    sys.exit("Install polib: pip3 install polib")

BASE = os.path.dirname(os.path.abspath(__file__))
POT = os.path.join(BASE, "siternet-website-migration.pot")
JSON = os.path.join(BASE, "translations.json")
DOMAIN = "siternet-website-migration"

LOCALE_NAMES = {
    "fa_IR": "Persian",
    "ar": "Arabic",
    "fr_FR": "French",
    "de_DE": "German",
    "de_AT": "German (Austria)",
    "it_IT": "Italian",
    "es_ES": "Spanish",
    "ru_RU": "Russian",
    "zh_CN": "Chinese (Simplified)",
    "ja": "Japanese",
    "nb_NO": "Norwegian Bokmål",
}


def normalize_msgid(msgid):
    if not msgid:
        return ""
    return msgid.replace("\u2019", "'").replace("\u2018", "'")


def lookup_translation(translations, msgid):
    if msgid in translations:
        return translations[msgid]
    normalized = normalize_msgid(msgid)
    if normalized in translations:
        return translations[normalized]
    return None


def build_po(pot, locale, translations, lang_name):
    po = polib.POFile()
    po.merge(pot)

    for entry in po:
        if not entry.msgid:
            continue
        translated = lookup_translation(translations, entry.msgid)
        if translated is not None:
            entry.msgstr = translated

    po.metadata.update(
        {
            "Project-Id-Version": "Siternet Website Migration 1.0.5",
            "Language": locale,
            "Language-Team": lang_name,
            "Plural-Forms": "nplurals=2; plural=(n != 1);",
            "Content-Type": "text/plain; charset=UTF-8",
            "Content-Transfer-Encoding": "8bit",
        }
    )

    if locale in ("fa_IR", "ar", "he_IL"):
        po.metadata["Plural-Forms"] = "nplurals=2; plural=(n != 1);"

    if locale == "ja":
        po.metadata["Plural-Forms"] = "nplurals=1; plural=0;"

    if locale == "zh_CN":
        po.metadata["Plural-Forms"] = "nplurals=1; plural=0;"

    if locale == "ru_RU":
        po.metadata["Plural-Forms"] = (
            "nplurals=3; plural=(n%10==1 && n%100!=11 ? 0 : n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20) ? 1 : 2);"
        )

    po_path = os.path.join(BASE, f"{DOMAIN}-{locale}.po")
    mo_path = os.path.join(BASE, f"{DOMAIN}-{locale}.mo")
    po.save(po_path)
    po.save_as_mofile(mo_path)
    return po_path, mo_path


def main():
    with open(JSON, encoding="utf-8") as fh:
        all_translations = json.load(fh)

    pot = polib.pofile(POT)
    built = []

    for locale, lang_name in LOCALE_NAMES.items():
        if locale not in all_translations:
            print(f"Skip missing locale: {locale}")
            continue
        po_path, mo_path = build_po(pot, locale, all_translations[locale], lang_name)
        built.append((locale, po_path, mo_path))
        print(f"Built {locale}")

    print(f"Done: {len(built)} locales")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
