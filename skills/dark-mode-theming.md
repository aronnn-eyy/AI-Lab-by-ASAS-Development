---
id: dark-mode-theming
name: Light and dark theme
description: A theme switch that remembers the choice and keeps contrast
stages: frontend
auto: true
priority: 4
triggers: dark mode, light mode, theme, dark theme, night mode, toggle theme
version: 1.0
group: Design
icon: moon-stars
---
Define every color as a CSS variable on :root and override the same variables under [data-theme="dark"]. Start from the system choice with prefers-color-scheme, let a toggle button override it, and remember the choice in localStorage (wrapped in try/catch).
Set the theme attribute in a tiny inline script in the head so the page never flashes the wrong theme. Keep text contrast at 4.5:1 or better in both themes, use softer shadows and slightly lifted surfaces in dark mode, and add color-scheme to the root so form controls match.
