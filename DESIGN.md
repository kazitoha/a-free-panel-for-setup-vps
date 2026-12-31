---
name: VPS Panel
description: Calm, dense aaPanel-inspired server control panel with a Signal Green accent and flat bordered surfaces.
colors:
  primary: "#20a53a"
  primary-dark: "#1a8a2f"
  primary-text: "#17832c"
  primary-soft: "#edf8ef"
  neutral-bg: "#f2f4f7"
  neutral-surface: "#ffffff"
  neutral-surface-soft: "#f8f9fb"
  neutral-border: "#e5e8ee"
  neutral-border-strong: "#d7dce4"
  neutral-text: "#1f2d3d"
  neutral-text-soft: "#445064"
  neutral-muted: "#5f6b7d"
  success: "#16a34a"
  warning: "#f59e0b"
  danger: "#dc2626"
  info: "#1d4ed8"
typography:
  body:
    fontFamily: "Instrument Sans, ui-sans-serif, system-ui, sans-serif"
    fontSize: "13px"
    fontWeight: 400
    lineHeight: 1.5
  title:
    fontFamily: "Instrument Sans, ui-sans-serif, system-ui, sans-serif"
    fontSize: "14px"
    fontWeight: 600
    lineHeight: 1.4
  stat:
    fontFamily: "Instrument Sans, ui-sans-serif, system-ui, sans-serif"
    fontSize: "24px"
    fontWeight: 600
    lineHeight: 1.25
    letterSpacing: "-0.02em"
  label:
    fontFamily: "Instrument Sans, ui-sans-serif, system-ui, sans-serif"
    fontSize: "12px"
    fontWeight: 500
    lineHeight: 1.5
  micro:
    fontFamily: "Instrument Sans, ui-sans-serif, system-ui, sans-serif"
    fontSize: "11px"
    fontWeight: 500
    lineHeight: 1.5
  mono:
    fontFamily: "ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, 'Liberation Mono', monospace"
    fontSize: "12px"
    fontWeight: 400
    lineHeight: 1.55
rounded:
  sm: "4px"
  md: "6px"
  lg: "8px"
  pill: "999px"
spacing:
  xs: "4px"
  sm: "8px"
  md: "12px"
  lg: "16px"
  xl: "24px"
components:
  button-primary:
    backgroundColor: "{colors.primary}"
    textColor: "#ffffff"
    rounded: "{rounded.sm}"
    padding: "7px 14px"
    typography: "{typography.body}"
  button-primary-hover:
    backgroundColor: "{colors.primary-dark}"
    textColor: "#ffffff"
  button-secondary:
    backgroundColor: "{colors.neutral-surface}"
    textColor: "{colors.neutral-text-soft}"
    rounded: "{rounded.sm}"
    padding: "7px 14px"
  button-danger:
    backgroundColor: "{colors.neutral-surface}"
    textColor: "#b91c1c"
    rounded: "{rounded.sm}"
    padding: "7px 14px"
  card:
    backgroundColor: "{colors.neutral-surface}"
    textColor: "{colors.neutral-text}"
    rounded: "{rounded.md}"
    padding: "16px"
  input:
    backgroundColor: "{colors.neutral-surface}"
    textColor: "{colors.neutral-text}"
    rounded: "{rounded.sm}"
    padding: "7px 10px"
  tab-active:
    backgroundColor: "transparent"
    textColor: "{colors.primary-text}"
    padding: "8px 14px"
  badge-success:
    backgroundColor: "{colors.primary-soft}"
    textColor: "{colors.primary-text}"
    rounded: "{rounded.sm}"
    padding: "2px 8px"
---

# Design System: VPS Panel

## Overview

**Creative North Star: "The Quiet Control Room"**

VPS Panel is an Operate-mode admin surface for people running a server, not for browsing a website. The visual language is deliberately calm and utilitarian: flat white surfaces on a cool gray canvas, compact 13px text, thin neutral borders, and a single Signal Green accent reserved for primary actions, active navigation, and success states.

It borrows the information density and predictability of aaPanel while removing noise: every page opens with a title/description header, secondary content lives in horizontal tabs, and actions sit in a consistent toolbar. The interface should feel like a reliable instrument panel — dense enough to scan server state quickly, quiet enough that alerts and failures stand out.

**Key Characteristics:**
- Flat, bordered surfaces with near-invisible structural shadows.
- Signal Green (`#20a53a`) as the sole brand accent; semantic red/amber/blue only for status.
- Compact 13px body, 14px titles, 12px labels, 24px stat values.
- aaPanel-style left sidebar, topbar, page header, tabs, cards, tables, and toolbars.
- Both light (default) and dark themes are defined through the same CSS variables.

## Colors

Signal Green against neutral slate surfaces, with semantic status colors used sparingly.

### Primary
- **Signal Green** (`#20a53a`): primary buttons, active tab underline, active sidebar item, focus rings, brand mark.
- **Signal Green Deep** (`#1a8a2f`): primary button hover.
- **Signal Green Text** (`#17832c`): links, active tab text, success labels on light surfaces.
- **Signal Green Wash** (`#edf8ef`): selected nav row, success badge tint, hover-soft states.

### Neutral
- **Canvas Mist** (`#f2f4f7`): app background.
- **Surface White** (`#ffffff`): cards, sidebar, topbar, inputs, table body.
- **Surface Soft** (`#f8f9fb`): card headers, table heads, read-only fields.
- **Border Neutral** (`#e5e8ee`) and **Border Strong** (`#d7dce4`): 1px card/table/form borders.
- **Ink** (`#1f2d3d`), **Ink Soft** (`#445064`), **Muted Slate** (`#5f6b7d`): headings, body copy, helper text. Muted/placeholder text stays at ≥4.5:1 contrast on panel surfaces.

### Semantic
- **Success** (`#16a34a`), **Warning** (`#f59e0b`), **Danger** (`#dc2626`), **Info** (`#1d4ed8`): badges, notices, status text; never decorative.

### Named Rules
**The One Signal Rule.** Green means primary action, active state, or success — never decoration. Everything else stays neutral.

**The Status Pairs Rule.** Status colors always appear as a foreground/background pair from the panel token set (`--panel-*-text` on `--panel-*-bg`), never raw saturated fills.

**The Muted Contrast Rule.** Muted and placeholder text use the documented muted tokens and stay at ≥4.5:1 contrast on every panel surface; never lighten them into decorative gray.

## Typography

**Display / Body / Label-Mono Fonts:** Instrument Sans (Filament default) for UI copy; system monospace stack for code, hostnames, IPs, paths and log lines.

Text stays compact because the interface is operational, not editorial. Weight, color and surface hierarchy carry more meaning than large sizes.

### Hierarchy
- **Page title** (600, 14px, 1.4): inner page header title (`panel-title`) and card titles.
- **Stat value** (600, 24px, 1.25, -0.02em tracking): dashboard/health KPI numbers.
- **Body** (400, 13px, 1.5–1.55): table cells, descriptions, form values.
- **Label** (500, 12–13px): form labels, table headers, tab labels.
- **Micro** (500–600, 11px): badges, compact counters and uppercase section labels.
- **Mono** (400, 12px, 1.55): `.panel-mono`, code blocks, logs, terminal-like values.

## Layout

- Left sidebar is fixed at `14.5rem` with collapsible groups; topbar is `3.5rem` tall.
- Main content runs full width (`Width::Full`) with page padding from Filament; simple pages (login) use `Width::Small`.
- Pages stack sections with `16px` gap (`12px` under 640px); two-column grids split at `1280px`, stat grids at `640px` (2 cols) and `1280px` (4 cols).
- Page anatomy: page header (`panel-page-intro`) → action toolbar → horizontal tabs (`panel-tabs`) → cards/tables for the active tab.
- Tables scroll horizontally on narrow screens; tabs become a horizontal scroll strip under 640px.
- Form grids step from 1 column to 2 columns at `640px` and 4 columns at `1024px`.

## Elevation & Depth

Flat by default. Depth comes from 1px borders and surface-tone shifts, with shadows reserved for floating layers (modals, dropdowns, popovers, login card).

**Shadow Vocabulary:**
- `--panel-shadow` (`0 1px 2px rgba(16, 24, 40, 0.04)`): cards — structural only.
- `--panel-shadow-hover` (`0 3px 10px rgba(16, 24, 40, 0.06)`): card hover where interactive.
- `--panel-shadow-pop` (`0 12px 28px -12px rgba(16, 24, 40, 0.22), 0 2px 6px rgba(16, 24, 40, 0.06)`): modals, dropdowns, popovers.
- `--panel-shadow-login` (`0 18px 40px -18px rgba(16, 24, 40, 0.22), 0 2px 6px rgba(16, 24, 40, 0.04)`): login card.

**The Flat Surface Rule.** Never stack a shadowed card inside another shadowed card; use a header strip (`panel-card-header`) and dividers instead.

## Shapes

- Cards, panels and modals: `6px` radius (`--panel-radius`), `8px` for login/dialog shells.
- Inputs, buttons, badges, notices: `4px` radius (`--panel-radius-sm`).
- Pills/count bubbles and scrollbars: `999px`.
- Sidebar active rows use a full green-tinted background with a 1px Signal Green border rather than rounded pills or one-sided bars.
- Borders are always 1px; hover raises border contrast, not thickness.

## Components

**Buttons.** Compact `7px 14px` padding, 13px/500 text, 4px radius, 1px border. Primary uses Signal Green with white text and a subtle green shadow; secondary uses white surface with strong border; danger uses white surface with red text/border and red-tinted hover. Small variant is `4px 9px` at 12px.

**Cards.** `panel-card` is a white 1px-bordered surface with a optional `panel-card-header` strip (soft surface background, bottom border). Padding is `16px` (`14px` mobile). Sections inside use `panel-stack` with `16px` gap.

**Tabs.** Horizontal text tabs with `8px 14px` padding, muted label color, and a 2px Signal Green underline on the active tab. Tabs sit directly above the active tab content; the URL keeps the active tab (`?tab=`).

**Forms & inputs.** 34px min-height, 1px strong border, 4px radius; focus is a Signal Green border plus 2px green focus ring. Field labels are 13px/500; helper text is 12px muted; errors are 12px red below the field.

**Tables.** Full-width 13px tables with a soft header strip, 12px/600 header labels, 9px 14px header padding, 10px 14px cell padding, divider rows and a subtle row hover. Empty states are centered muted text.

**Badges & notices.** 11px badges with 2px 8px padding and semantic tint pairs. Notices are 13px bordered blocks with a 600-weight title and warning/danger/info/success variants.

**Sidebar & topbar.** White sidebar with grouped navigation, 10.5px uppercase-ish group labels, collapsible groups, green-tinted active row with inset green bar. Topbar is 56px white with a bottom border, 34px icon buttons and a 230px global search.

## Do's and Don'ts

### Do:
- **Do** keep the Signal Green accent (`#20a53a`) for primary actions, active nav/tabs and success only.
- **Do** start every custom page with a `panel-page-intro` header and keep secondary sections behind `panel-tabs`.
- **Do** use 1px borders and surface-tone shifts for separation before reaching for shadows.
- **Do** use the 4px/6px radius scale and the 4/8/12/16/24px spacing rhythm.
- **Do** keep body copy at 13px, titles at 14px and monospace at 12px for hostnames, paths, IPs and logs.
- **Do** support dark mode through the existing CSS variables rather than hard-coded colors.

### Don't:
- **Don't** add gradients, hero illustrations, glassmorphism or decorative card nesting — this is an Operate-mode console, not a landing page.
- **Don't** use green for non-primary decoration or statuses that are not success/active.
- **Don't** replace the compact table/tab/toolbar density with large marketing-style cards.
- **Don't** introduce new corner radii, shadows or semantic color pairs outside the `--panel-*` token set.
- **Don't** hide failures or next steps; use the existing notice/badge patterns with clear copy.
