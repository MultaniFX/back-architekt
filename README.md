# Brotarchitekt

> **Umgezogen:** Das WordPress-Plugin wird ab Dezember 2026 im Blog-Repo [MultaniFX/volkermampft](https://github.com/MultaniFX/volkermampft) unter `wp-content/plugins/brotarchitekt` gepflegt (mit Historie übernommen). Der Ordner `brotarchitekt/` hier wird nicht mehr aktualisiert. App, Briefing und Screens bleiben in diesem Repo.

**Der Brot-Architekt** – WordPress-Plugin: Geführter Wizard für individuelle Brotrezepte mit grammgenauen Mengen und Zeitplan.

## Inhalt

- **`brotarchitekt/`** – WordPress-Plugin (Shortcode `[brotarchitekt]`, 4-Schritte-Wizard, Rezept-Engine, REST API)
- **`briefing/`** – Anforderungen und Regelwerk (Design-Briefing, Entwicklungslogik, Rezept-Regelwerk)
- **`screens/`** – Screenshots der geplanten Oberfläche

## Plugin-Installation

1. Ordner `brotarchitekt` nach `wp-content/plugins/` kopieren.
2. Plugin unter **Plugins** aktivieren.
3. Auf einer Seite den Shortcode `[brotarchitekt]` einfügen.

Details siehe [brotarchitekt/README.md](brotarchitekt/README.md).

## Technik

- PHP 8.3+, WordPress 5.8+
- Vanilla JS (Wizard), REST API für Rezeptberechnung
- Responsives CSS (Erdtöne, Karten-Layout)
